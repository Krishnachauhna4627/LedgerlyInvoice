<?php

use App\Exceptions\HttpError;
use App\Libraries\Mailer;
use App\Libraries\SubscriptionService;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for the third round of destructive testing:
 *  - heads with entries turned back into parties; bank entries moving books when an account is replaced;
 *  - product units changed after use, unitless products mixing units;
 *  - month-end renewals drifting; line amounts rounding wrong above ₹100 crore; receipts smaller than bills;
 *  - "paid" without a receipt saved silently; wrong ₹0 message; bank drafts issued without an account;
 *  - code emails without a per-address cap; look-alike reserved usernames; "Log in as" tokens that couldn't be
 *    ended; logout messages; +91 0… phone numbers; omitted fields cleared; the dashboard trend.
 * (Saves at the same moment are checked by hand: they need two database connections.)
 *
 * @internal
 */
final class Round3GuardsApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private const INVALID = 'Please fix the highlighted fields.';

    private int $party;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
        $this->party = $this->createParty();
    }

    private function statusOf(callable $call): int
    {
        try {
            $call();
        } catch (HttpError $e) {
            return $e->status;
        }

        return 200;
    }

    /**
     * @return array<string, mixed>
     */
    private function company(array $overrides = []): array
    {
        return ['name' => 'Test Co', 'address' => null, 'stateCode' => '03', 'gstin' => null, 'phone' => null, 'email' => null,
            'terms' => null, 'cashOpeningBalance' => 0, 'bankAccounts' => [], ...$overrides];
    }

    private static function account(?int $id, string $bank): array
    {
        return ['id' => $id, 'bankName' => $bank, 'accountNo' => null, 'ifsc' => null, 'openingBalance' => 0];
    }

    private function bankId(string $bank): int
    {
        return (int) $this->testDb->table('company_bank_accounts')->where('bank_name', $bank)->get()->getRow()->id;
    }

    private function signUpOther(string $name = 'other'): string
    {
        $details = $this->signupDetails(['username' => "{$name}_user", 'email' => "{$name}@example.com", 'phone' => '9123456780', 'company' => 'Other Co']);

        return $this->json($this->api('post', 'api/auth/signup', [...$details, 'code' => $this->requestSignupCode($details)], false))['token'];
    }

    private function userId(string $username): int
    {
        return (int) $this->testDb->table('users')->where('username', $username)->get()->getRow()->id;
    }

    private function loginAsOther(): string
    {
        $this->testDb->table('users')->where('username', 'test_owner')->update(['is_admin' => 1]);

        return $this->json($this->api('post', 'api/admin/users/' . $this->userId('other_user') . '/login-as'))['token'];
    }

    // ---------- heads and bank accounts ----------

    public function testHeadWithEntriesCannotBecomeAParty(): void
    {
        $rent = $this->json($this->api('post', 'api/clients', ['name' => 'Rent', 'partyType' => 'expense', 'stateCode' => null,
            'address' => null, 'gstin' => null, 'phone' => null, 'email' => null, 'openingBalance' => 0]))['id'];
        $this->api('post', 'api/payments', ['clientId' => $rent, 'paymentNumber' => 'PAY-1', 'paymentDate' => '2026-12-05',
            'mode' => 'cash', 'bankAccountId' => null, 'amount' => 50000, 'reference' => null])->assertStatus(201);

        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', "api/clients/{$rent}", ['name' => 'Rent', 'partyType' => 'party',
            'stateCode' => '03', 'address' => null, 'gstin' => null, 'phone' => null, 'email' => null, 'openingBalance' => 0]),
            ['partyType' => "This head has payments, so it can't be a party. Delete or move them first."]);
    }

    public function testReplacingAnAccountCannotMoveEntriesSavedWithoutOne(): void
    {
        // Saved before the company had any account, then the first account takes it.
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['mode' => 'bank', 'amount' => 700]))->assertStatus(201);
        $this->api('put', 'api/company', $this->company(['bankAccounts' => [self::account(null, 'HDFC')]]))->assertStatus(200);
        $this->assertSame($this->bankId('HDFC'), (int) $this->testDb->table('receipts')->get()->getRow()->bank_account_id);

        // Replacing that account would move the receipt into the new one's book: refused.
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company(['bankAccounts' => [self::account(null, 'SBI')]])),
            ['bankAccounts' => "A bank account with receipts, payments, bank sales / purchases or transfers can't be removed. Move or delete those entries first."]);
    }

    public function testLeavingOutCashAndBankFieldsKeepsThem(): void
    {
        $this->api('put', 'api/company', $this->company(['cashOpeningBalance' => 900, 'bankAccounts' => [self::account(null, 'HDFC')]]))->assertStatus(200);
        $body = $this->company();
        unset($body['cashOpeningBalance'], $body['bankAccounts']);
        $saved = $this->json($this->api('put', 'api/company', $body));

        $this->assertEquals(900, $saved['cashOpeningBalance']);
        $this->assertCount(1, $saved['bankAccounts']);
    }

    public function testBankDraftNeedsAnAccountWhenIssued(): void
    {
        // Drafted before the company had accounts: the first accounts saved take it (the primary one).
        $draft = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['status' => 'draft', 'paymentMode' => 'bank'])))['id'];
        $this->api('put', 'api/company', $this->company(['bankAccounts' => [self::account(null, 'HDFC'), self::account(null, 'SBI')]]))->assertStatus(200);
        $this->api('patch', "api/invoices/{$draft}/status", ['status' => 'unpaid'])->assertStatus(200);
        $this->assertSame($this->bankId('HDFC'), (int) $this->testDb->table('receipts')->where('invoice_id', $draft)->get()->getRow()->bank_account_id);

        // One that still has none (e.g. from an older version) is refused instead of landing in no account.
        $this->api('patch', "api/invoices/{$draft}/status", ['status' => 'draft'])->assertStatus(200);
        $this->testDb->table('invoices')->where('id', $draft)->update(['payment_bank_account_id' => null]);
        $this->assertApiError(409, 'Choose the bank account for this bank sale first: edit the invoice and pick one.',
            fn () => $this->api('patch', "api/invoices/{$draft}/status", ['status' => 'unpaid']));
    }

    // ---------- product units ----------

    public function testUnitStaysOnceUsedAndUnitlessProductsKeepTheFirst(): void
    {
        $rice = $this->json($this->api('post', 'api/items', ['name' => 'Rice', 'hsnSac' => null, 'unit' => null, 'unitPrice' => 50, 'gstRate' => 0, 'openingStock' => 100]))['id'];
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [[...$this->line(50), 'itemId' => $rice, 'unit' => 'KGS']]]))->assertStatus(201);

        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, [
            'invoiceNumber' => 'INV-2', 'lines' => [[...$this->line(50), 'itemId' => $rice, 'unit' => 'BAG']],
        ])), ['lines.0.unit' => "This product's stock is kept in KGS: use KGS."]);

        $item = ['name' => 'Rice', 'hsnSac' => null, 'unitPrice' => 50, 'gstRate' => 0, 'openingStock' => 100];
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', "api/items/{$rice}", [...$item, 'unit' => 'BAG']),
            ['unit' => 'This product is sold / bought in KGS, so its unit stays KGS.']);
        $this->api('put', "api/items/{$rice}", [...$item, 'unit' => 'KGS'])->assertStatus(200);
    }

    public function testLeavingOutOpeningStockKeepsIt(): void
    {
        $id = $this->json($this->api('post', 'api/items', ['name' => 'Rice', 'hsnSac' => null, 'unit' => 'KGS', 'unitPrice' => 50, 'gstRate' => 0, 'openingStock' => 100]))['id'];
        $saved = $this->json($this->api('put', "api/items/{$id}", ['name' => 'Rice', 'hsnSac' => null, 'unit' => 'KGS', 'unitPrice' => 55, 'gstRate' => 0]));

        $this->assertEquals(100, $saved['openingStock']);
    }

    // ---------- money ----------

    public function testLineAmountsAreExactAboveAHundredCrore(): void
    {
        $saved = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, [
            'lines' => [[...$this->line(457554.47), 'quantity' => 78452.5]],
        ])));

        $this->assertEquals(35896292057.68, $saved['totals']['grandTotal'] ?? $saved['grandTotal']);
    }

    public function testReceiptsGoAsHighAsBills(): void
    {
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['amount' => 15000000000]))->assertStatus(201);
    }

    public function testPaidWithoutAReceiptIsRefusedOnSave(): void
    {
        $this->assertApiError(409, 'No receipt covers this invoice yet. Save it as unpaid, then record a receipt to mark it paid.',
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['status' => 'paid'])));
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());

        $id = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party)))['id'];
        $this->assertSame(409, $this->statusOf(fn () => $this->api('put', "api/invoices/{$id}", $this->invoiceBody($this->party, ['status' => 'paid']))));
        $this->assertSame('unpaid', $this->testDb->table('invoices')->where('id', $id)->get()->getRow()->status);
    }

    public function testZeroInvoiceUnpaidMessage(): void
    {
        $id = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, [
            'lines' => [[...$this->line(100), 'discountType' => 'percent', 'discountValue' => 100]],
        ])))['id'];

        $this->assertApiError(409, 'This invoice totals ₹0, so it is always paid.', fn () => $this->api('patch', "api/invoices/{$id}/status", ['status' => 'unpaid']));
    }

    public function testMonthEndRenewalsKeepToTheMonthEnd(): void
    {
        $addMonths = new ReflectionMethod(SubscriptionService::class, 'addMonths');
        $utc       = new DateTimeZone('UTC');
        $feb       = $addMonths->invoke(null, new DateTimeImmutable('2027-01-31 10:00:00', $utc), 1);
        $this->assertSame('2027-02-28', $feb->format('Y-m-d'));
        $this->assertSame('2027-03-31', $addMonths->invoke(null, $feb, 1)->format('Y-m-d'));
        $this->assertSame('2027-04-30', $addMonths->invoke(null, new DateTimeImmutable('2027-03-31', $utc), 1)->format('Y-m-d'));
        $this->assertSame('2027-02-15', $addMonths->invoke(null, new DateTimeImmutable('2027-01-15', $utc), 1)->format('Y-m-d'));
    }

    public function testDashboardTrendMatchesEachMonthsBalances(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceDate' => '2026-10-10', 'lines' => [$this->line(1000)]]))->assertStatus(201);
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptDate' => '2026-11-10', 'amount' => 1500]))->assertStatus(201);

        $trend = array_column($this->json($this->api('get', 'api/reports/dashboard?period=custom&from=2026-10-01&to=2026-12-31'))['trend'], null, 'month');
        $this->assertEquals(1000, $trend['2026-10']['receivable']);
        $this->assertEquals(0, $trend['2026-10']['payable']);
        $this->assertEquals(0, $trend['2026-11']['receivable']);
        $this->assertEquals(500, $trend['2026-11']['payable'], 'the advance');
    }

    // ---------- accounts and sessions ----------

    public function testCodeEmailsPerAddressAreCapped(): void
    {
        $details = $this->signupDetails(['username' => 'fresh_user', 'email' => 'fresh@example.com', 'phone' => '9123456780']);
        for ($i = 0; $i < 5; $i++) {
            $this->api('post', 'api/auth/signup/code', $details, false)->assertStatus(200);
            $this->testDb->table('signup_codes')->update(['sent_at' => '2000-01-01 00:00:00']);
        }
        $this->assertApiError(429, 'Too many codes were sent to this email. Please try again in 12 minutes.',
            fn () => $this->api('post', 'api/auth/signup/code', $details, false));
    }

    public function testNumberForLetterReservedUsernamesAreRefused(): void
    {
        foreach (['adm1n', 'g0gna', 'supp0rt', 'admln', 'r00t', 'b1lling'] as $username) {
            $this->assertSame(409, $this->statusOf(fn () => $this->api('put', 'api/auth/me',
                ['name' => 'Test Owner', 'username' => $username, 'email' => 'owner@example.com', 'phone' => '9876543210'])), $username);
        }
    }

    public function testLoggingOutOfLoginAsEndsOnlyThatToken(): void
    {
        $userToken = $this->signUpOther();
        $adminToken = $this->token;
        $this->token = $this->loginAsOther();
        $this->api('post', 'api/auth/logout')->assertStatus(204);
        $this->assertSame(401, $this->statusOf(fn () => $this->api('get', 'api/auth/me')));

        $this->token = $userToken;
        $this->api('get', 'api/auth/me')->assertStatus(200);
        $this->token = $adminToken;
        $this->api('get', 'api/auth/me')->assertStatus(200);
    }

    public function testAdminLogoutEndsTheirLoginAsTokens(): void
    {
        $this->signUpOther();
        $adminToken = $this->token;
        $loginAs    = $this->loginAsOther();
        $this->api('post', 'api/auth/logout')->assertStatus(204);

        $this->token = $loginAs;
        $this->assertSame(401, $this->statusOf(fn () => $this->api('get', 'api/auth/me')));
        $this->token = $adminToken;
        $this->assertApiError(401, 'You logged out. Please log in again.', fn () => $this->api('get', 'api/auth/me'));
    }

    public function testLoginAsDoesNotEndAnOlderAccountsOwnSession(): void
    {
        $userToken = $this->signUpOther();
        $this->testDb->table('users')->where('username', 'other_user')->update(['session_id' => null]);
        $this->loginAsOther();

        $this->token = $userToken;
        $this->api('get', 'api/auth/me')->assertStatus(200);
    }

    public function testPhoneVariantsCountAsTheSameNumber(): void
    {
        foreach (['+9109876543210', '9109876543210'] as $phone) {
            $this->assertApiError(409, 'An account with that phone number already exists.', fn () => $this->api('post', 'api/auth/signup/code',
                $this->signupDetails(['username' => 'fresh_user', 'email' => 'fresh@example.com', 'phone' => $phone]), false));
        }
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup/code',
            $this->signupDetails(['username' => 'fresh_user', 'email' => 'fresh@example.com', 'phone' => '0000000000']), false),
            ['phone' => 'Enter a valid phone number (10–15 digits).']);
    }

    public function testCodeForAnAddedEmailSaysWhatItIsFor(): void
    {
        $this->testDb->table('users')->where('username', 'test_owner')->update(['email' => null]);
        $this->api('post', 'api/auth/me/email-code', ['email' => 'new@example.com'])->assertStatus(200);

        $this->assertSame('new@example.com', end(Mailer::$outbox)['to']);
        $this->assertStringContainsString('add this email', end(Mailer::$outbox)['text']);
    }
}
