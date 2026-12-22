<?php

use App\Exceptions\HttpError;
use App\Libraries\AuthService;
use App\Libraries\Mailer;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for the second round of destructive testing:
 *  - "Forgot password" with a look-alike email (owner@exámple.com) mailed the victim's reset link to that address;
 *  - "Log in as" could add an email and reset the password; its token outlived the admin's rights;
 *  - logging out didn't end the session on the server;
 *  - letter-swap passwords (P@ssw0rd1), look-alike reserved usernames, invisible / reversed names, the sign-up
 *    email repeating the typed name;
 *  - [] / false / control characters in optional texts, decimals as document numbers;
 *  - CGST / SGST drift, half paise rounding down, ₹0 invoices stuck unpaid;
 *  - the dashboard ignoring opening balances and netting, bank entries moving between books;
 *  - company state / IFSC / party opening balance / party type / HSN / unit checks;
 *  - the cash & bank books on the Free plan; trend months for early custom periods.
 *
 * @internal
 */
final class Round2GuardsApiTest extends LedgerlyDatabaseTestCase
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
            'terms' => null, 'bankAccounts' => [], ...$overrides];
    }

    /**
     * @return array<string, mixed>
     */
    private function party(array $overrides = []): array
    {
        return ['name' => 'Second Traders', 'stateCode' => '03', 'address' => null, 'gstin' => null, 'phone' => null,
            'email' => null, 'openingBalance' => 0, ...$overrides];
    }

    private function signUpOther(string $name = 'other', ?string $email = null): string
    {
        $details = $this->signupDetails(['username' => "{$name}_user", 'email' => $email ?? "{$name}@example.com", 'phone' => '9123456780', 'company' => 'Other Co']);
        $res     = $this->api('post', 'api/auth/signup', [...$details, 'code' => $this->requestSignupCode($details)], false);

        return $this->json($res)['token'];
    }

    private function userId(string $username): int
    {
        return (int) $this->testDb->table('users')->where('username', $username)->get()->getRow()->id;
    }

    // ---------- look-alike emails ----------

    public function testResetLinkGoesToTheStoredEmailNeverTheTypedOne(): void
    {
        (new AuthService())->sendPasswordResetLink('owner@exámple.com');
        $this->assertSame('owner@example.com', end(Mailer::$outbox)['to']);
    }

    public function testLookAlikeEmailsAreRefused(): void
    {
        foreach (['owner@exámple.com', "owner@exa\u{200B}mple.com"] as $email) {
            $this->assertSame(400, $this->statusOf(fn () => $this->api('post', 'api/auth/forgot-password', ['email' => $email], false)), $email);
            $this->assertSame(400, $this->statusOf(fn () => $this->api('post', 'api/auth/signup/code',
                $this->signupDetails(['username' => 'look_alike', 'email' => $email, 'phone' => '9123456780']), false)), $email);
        }
    }

    public function testResetEmailsArePerAccountWhateverTheSpelling(): void
    {
        $before = count(Mailer::$outbox);
        (new AuthService())->sendPasswordResetLink('owner@example.com');
        (new AuthService())->sendPasswordResetLink('OWNER@example.com');
        (new AuthService())->sendPasswordResetLink('owner@éxample.com');
        $this->assertCount($before + 1, Mailer::$outbox);
    }

    public function testSignupCodeEmailDoesNotRepeatTheName(): void
    {
        $this->requestSignupCode($this->signupDetails(['name' => 'Your GST refund is on hold', 'username' => 'scam_name', 'email' => 'scam@example.com', 'phone' => '9123456780']));
        $this->assertStringNotContainsString('refund', end(Mailer::$outbox)['text']);
    }

    // ---------- sessions ----------

    public function testLogoutEndsTheSessionOnTheServer(): void
    {
        $this->api('post', 'api/auth/logout')->assertStatus(204);
        $this->assertSame(401, $this->statusOf(fn () => $this->api('get', 'api/auth/me')));
    }

    public function testLoginAsCannotAddAnEmail(): void
    {
        $this->testDb->table('users')->where('username', 'test_owner')->update(['is_admin' => 1]);
        $this->signUpOther();
        $this->testDb->table('users')->where('username', 'other_user')->update(['email' => null]);
        $this->token = $this->json($this->api('post', 'api/admin/users/' . $this->userId('other_user') . '/login-as'))['token'];

        $this->assertApiError(403, "You can't add an email while logged in as this user.", fn () => $this->api('put', 'api/auth/me',
            ['name' => 'Test Owner', 'username' => 'other_user', 'email' => 'admin-owned@example.com', 'phone' => '9123456780']));
    }

    public function testLoginAsEndsWhenTheAdminLosesTheirRights(): void
    {
        $this->testDb->table('users')->where('username', 'test_owner')->update(['is_admin' => 1]);
        $this->signUpOther();
        $this->token = $this->json($this->api('post', 'api/admin/users/' . $this->userId('other_user') . '/login-as'))['token'];
        $this->api('get', 'api/auth/me')->assertStatus(200);

        $this->testDb->table('users')->where('username', 'test_owner')->update(['is_admin' => 0]);
        $this->assertSame(401, $this->statusOf(fn () => $this->api('get', 'api/auth/me')));
    }

    public function testClientIpIgnoresAddressesTheVisitorWrote(): void
    {
        $saved = [$_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null, $_ENV['TRUSTED_PROXY'] ?? null];
        try {
            $_ENV['TRUSTED_PROXY'] = $_SERVER['TRUSTED_PROXY'] = '10.0.0.0/8';
            $_SERVER['REMOTE_ADDR'] = '10.1.2.3';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 198.51.100.7';
            $this->assertSame('198.51.100.7', client_ip());

            unset($_ENV['TRUSTED_PROXY'], $_SERVER['TRUSTED_PROXY']);
            $this->assertSame('10.1.2.3', client_ip(), 'no trusted proxy: the header is ignored');
        } finally {
            [$_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']] = [$saved[0], $saved[1]];
            unset($_ENV['TRUSTED_PROXY'], $_SERVER['TRUSTED_PROXY']);
        }
    }

    // ---------- passwords, usernames, names ----------

    public function testLetterSwapPasswordsAndLookAlikeReservedUsernamesAreRefused(): void
    {
        foreach (['P@ssw0rd1', 'Adm1n@123', 'Welc0me@1'] as $password) {
            $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup/code',
                $this->signupDetails(['username' => 'fresh_user', 'email' => 'fresh@example.com', 'phone' => '9123456780', 'password' => $password]), false),
                ['password' => 'This password is too easy to guess. Try a few unrelated words.']);
        }
        foreach (['admin_', 'gogna_support', 'admin.team'] as $username) {
            $this->assertSame(409, $this->statusOf(fn () => $this->api('post', 'api/auth/signup/code',
                $this->signupDetails(['username' => $username, 'email' => 'fresh@example.com', 'phone' => '9123456780']), false)), $username);
        }
    }

    public function testInvisibleOrReversedNamesAreRefused(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/clients', $this->party(['name' => "\u{200B}\u{3000}"])),
            ['name' => 'Party name is required.']);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/clients', $this->party(['name' => "Evil\u{202E}gpj.exe"])),
            ['name' => "Party name can't contain line breaks or hidden characters."]);
        $this->assertSame(400, $this->statusOf(fn () => $this->api('post', 'api/clients', $this->party(['address' => "Shop\u{0000} 5"]))));
    }

    // ---------- odd values in text fields ----------

    public function testOptionalTextsTakeOnlyText(): void
    {
        foreach ([[], false, "PB\u{0000} 10"] as $value) {
            $this->assertSame(400, $this->statusOf(fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['transportDetails' => $value]))));
        }
        $this->assertSame(400, $this->statusOf(fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['reference' => []]))));
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());
    }

    public function testDecimalDocumentNumberSaysItMustBeText(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 12.5])),
            ['invoiceNumber' => 'Invoice number must be text.']);
    }

    // ---------- tax maths ----------

    public function testCgstAndSgstStayWithinAPaisa(): void
    {
        $this->testDb->table('companies')->update(['gstin' => '03ABCDE1234F1ZA']);
        $lines = array_fill(0, 10, [...$this->line(10.05), 'gstRate' => 18]);
        $saved = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => $lines])));

        $this->assertEquals(18.1, $saved['totals']['totalTax'] ?? $saved['totalTax']);
        $this->assertEquals(9.05, $saved['totals']['totalCgst'] ?? $saved['totalCgst']);
        $this->assertEquals(9.05, $saved['totals']['totalSgst'] ?? $saved['totalSgst']);
    }

    public function testExactHalfPaisaRoundsUpOnLargeAmounts(): void
    {
        $this->testDb->table('companies')->update(['gstin' => '03ABCDE1234F1ZA']);
        $saved = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, [
            'lines' => [[...$this->line(79095.29), 'quantity' => 50, 'gstRate' => 1]],
        ])));

        $this->assertEquals(39547.65, $saved['totals']['totalTax'] ?? $saved['totalTax']);
    }

    public function testZeroInvoiceIsPaidEvenWithOlderDues(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party))->assertStatus(201);
        $free = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, [
            'invoiceNumber' => 'INV-2', 'lines' => [[...$this->line(100), 'discountType' => 'percent', 'discountValue' => 100]],
        ])));

        $this->assertSame('paid', $this->json($this->api('get', "api/invoices/{$free['id']}"))['status']);
    }

    // ---------- dashboard balances follow the ledgers ----------

    public function testDashboardBalancesAreNetPerPartyWithOpeningBalances(): void
    {
        $this->api('post', 'api/clients', $this->party(['name' => 'Owed Before', 'openingBalance' => -5000]))->assertStatus(201);
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$this->line(1000)]]))->assertStatus(201);
        $this->api('post', 'api/purchases', [
            'clientId' => $this->party, 'purchaseNumber' => 'B-1', 'purchaseDate' => '2026-12-05', 'note' => null, 'lines' => [$this->line(600)],
        ])->assertStatus(201);

        $dashboard = $this->json($this->api('get', 'api/reports/dashboard?period=custom&from=2026-12-01&to=2026-12-31'));
        $this->assertEquals(400, $dashboard['receivable']['amount'], 'sold 1000, bought 600: Dr 400 like Ledgers');
        $this->assertSame(1, $dashboard['receivable']['count']);
        $this->assertEquals(5000, $dashboard['payable']['amount'], 'the Cr opening balance is payable');
        $this->assertSame(1, $dashboard['payable']['count']);
    }

    public function testTrendMonthsOfAnEarlyCustomPeriodKeepTheirYear(): void
    {
        $trend = $this->json($this->api('get', 'api/reports/dashboard?period=custom&from=0050-01-01&to=0050-03-31'))['trend'];
        $this->assertSame('0050-03', end($trend)['month']);
    }

    // ---------- bank accounts and their entries ----------

    public function testBankEntriesNeedAnAccountAndKeepIt(): void
    {
        // A bank receipt before any account: allowed, without one.
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['mode' => 'bank']))->assertStatus(201);
        $account = static fn (?int $id, string $bank): array => ['id' => $id, 'bankName' => $bank, 'accountNo' => null, 'ifsc' => null, 'openingBalance' => 0];

        $this->api('put', 'api/company', $this->company(['bankAccounts' => [$account(null, 'HDFC')]]))->assertStatus(200);
        $hdfc = (int) $this->testDb->table('company_bank_accounts')->where('bank_name', 'HDFC')->get()->getRow()->id;

        // Once there are accounts one must be chosen.
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptNumber' => 'RCT-2', 'mode' => 'bank'])),
            ['bankAccountId' => 'Choose the bank account.']);

        // A new primary account doesn't take the old receipt with it: it stays in HDFC's book.
        $this->api('put', 'api/company', $this->company(['bankAccounts' => [$account(null, 'SBI'), $account($hdfc, 'HDFC')]]))->assertStatus(200);
        $this->assertSame($hdfc, (int) $this->testDb->table('receipts')->get()->getRow()->bank_account_id);

        // And an account with entries can't be removed.
        $sbi = (int) $this->testDb->table('company_bank_accounts')->where('bank_name', 'SBI')->get()->getRow()->id;
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company(['bankAccounts' => [$account($sbi, 'SBI')]])),
            ['bankAccounts' => "A bank account with receipts, payments, bank sales / purchases or transfers can't be removed. Move or delete those entries first."]);
    }

    public function testCashAndBankBooksNeedAPaidPlan(): void
    {
        $this->token = $this->signUpOther('free');
        $this->api('get', 'api/reports/cash-bank')->assertStatus(200);
        $this->assertSame(402, $this->statusOf(fn () => $this->api('get', 'api/reports/cash-bank/cash')));
    }

    // ---------- business details, parties, products ----------

    public function testCompanyStateAndIfscAreChecked(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company(['stateCode' => null, 'gstin' => '03ABCDE1234F1ZA'])),
            ['stateCode' => 'Choose your state: invoices need it for GST.']);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company([
            'bankAccounts' => [['id' => null, 'bankName' => 'HDFC', 'accountNo' => null, 'ifsc' => 'NOT AN IFSC', 'openingBalance' => 0]],
        ])), ['bankAccounts.0.ifsc' => 'Enter a valid 11-character IFSC (e.g. HDFC0001234).']);

        // With invoices, the state can't be cleared.
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party))->assertStatus(201);
        $this->assertSame(400, $this->statusOf(fn () => $this->api('put', 'api/company', $this->company(['stateCode' => null]))));
    }

    public function testPartyOpeningBalanceAndTypeChanges(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/clients', $this->party(['openingBalance' => 100.005])),
            ['openingBalance' => 'Opening balance can have at most 2 decimals.']);

        $owed = $this->json($this->api('post', 'api/clients', $this->party(['name' => 'Owed Party', 'openingBalance' => 2500])))['id'];
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', "api/clients/{$owed}", $this->party(['name' => 'Owed Party', 'partyType' => 'expense', 'openingBalance' => 2500])),
            ['partyType' => "This party has an opening balance, so it can't be an expense head. Set it to 0 first."]);

        $this->api('post', 'api/receipts', $this->receiptBody($this->party))->assertStatus(201);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', "api/clients/{$this->party}", $this->party(['name' => 'Both Ways Traders', 'partyType' => 'income'])),
            ['partyType' => "This party has receipts, so it can't be an income head."]);

        // An edit without the type keeps it.
        $rent = $this->json($this->api('post', 'api/clients', $this->party(['name' => 'Rent', 'partyType' => 'expense', 'stateCode' => null])))['id'];
        $this->api('put', "api/clients/{$rent}", ['name' => 'Office rent', 'stateCode' => null, 'address' => null, 'gstin' => null, 'phone' => null, 'email' => null, 'openingBalance' => 0])->assertStatus(200);
        $this->assertSame('expense', $this->testDb->table('clients')->where('id', $rent)->get()->getRow()->party_type);
    }

    public function testHsnSacIsDigits(): void
    {
        $item = ['name' => 'Widget', 'unit' => null, 'unitPrice' => 10, 'gstRate' => 0, 'openingStock' => 0];
        foreach (['<b>x</b>', '12345', '85.17'] as $hsn) {
            $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/items', [...$item, 'hsnSac' => $hsn]), ['hsnSac' => 'HSN/SAC is 4, 6 or 8 digits.']);
        }
        $this->assertSame('998311', $this->json($this->api('post', 'api/items', [...$item, 'hsnSac' => '9983 11']))['hsnSac']);
    }

    public function testLinesUseTheProductsUnit(): void
    {
        $item = $this->json($this->api('post', 'api/items', ['name' => 'Rice', 'hsnSac' => null, 'unit' => 'KGS', 'unitPrice' => 50, 'gstRate' => 0, 'openingStock' => 100]))['id'];

        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, [
            'lines' => [[...$this->line(50), 'itemId' => $item, 'unit' => 'BAG']],
        ])), ['lines.0.unit' => "This product's stock is kept in KGS: use KGS."]);

        $saved = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [[...$this->line(50), 'itemId' => $item]]])));
        $this->assertSame('KGS', $saved['lines'][0]['unit']);
    }
}
