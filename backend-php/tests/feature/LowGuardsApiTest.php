<?php

use App\Exceptions\HttpError;
use Config\Payu;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for the low issues found by destructive testing:
 *  - search treated % and _ as wildcards;
 *  - removing a bank account broke its transfers;
 *  - the signature upload accepted anything after "data:image/png;base64,";
 *  - line breaks in required names, GSTINs with a wrong check digit, document dates in year 0001 / 9999;
 *  - passwords over 72 bytes (bcrypt ignores the rest), phone numbers written 0091… / 091…;
 *  - failed logins counted per typed name (username and email: 20 guesses);
 *  - easy passwords ("Password1!", the username plus "1!") and usernames like "..." or "admin";
 *  - demo payments were on by default outside production;
 *  - expense / income heads took an opening balance that no report uses;
 *  - after a duplicate number, later saves of the same request rolled back silently;
 *  - a document number sent as a JSON number was refused.
 *
 * @internal
 */
final class LowGuardsApiTest extends LedgerlyDatabaseTestCase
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
        return ['name' => 'Gst Traders', 'stateCode' => '03', 'address' => null, 'gstin' => null, 'phone' => null,
            'email' => null, 'openingBalance' => 0, ...$overrides];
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

    // ---------- search is literal ----------

    public function testSearchTreatsPercentAndUnderscoreAsText(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 'INV-1']))->assertStatus(201);
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 'A_100%']))->assertStatus(201);

        $numbers = static fn (array $list): array => array_column($list['invoices'] ?? $list, 'invoiceNumber');
        $this->assertSame(['A_100%'], $numbers($this->json($this->api('get', 'api/invoices?search=' . rawurlencode('%')))));
        $this->assertSame(['A_100%'], $numbers($this->json($this->api('get', 'api/invoices?search=' . rawurlencode('_')))));
        $this->assertSame(['INV-1'], $numbers($this->json($this->api('get', 'api/invoices?search=INV'))));
    }

    // ---------- bank accounts with transfers stay ----------

    public function testBankAccountWithTransfersCannotBeRemoved(): void
    {
        $hdfc = $this->addBankAccount('HDFC');
        $sbi  = $this->addBankAccount('SBI');
        $this->api('post', 'api/cash-transfers', [
            'transferNumber' => '1', 'transferDate' => '2026-12-10', 'fromMode' => 'cash', 'fromBankAccountId' => null,
            'toMode' => 'bank', 'toBankAccountId' => $hdfc, 'amount' => 2000, 'reference' => null,
        ])->assertStatus(201);
        $account = static fn (int $id, string $bank): array => ['id' => $id, 'bankName' => $bank, 'accountNo' => null, 'ifsc' => null, 'openingBalance' => 0];

        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company(['bankAccounts' => [$account($sbi, 'SBI')]])),
            ['bankAccounts' => "A bank account with receipts, payments, bank sales / purchases or transfers can't be removed. Move or delete those entries first."]);
        $this->assertSame(2, $this->testDb->table('company_bank_accounts')->countAllResults());

        // An account without transfers can still go.
        $this->api('put', 'api/company', $this->company(['bankAccounts' => [$account($hdfc, 'HDFC')]]))->assertStatus(200);
        $this->assertSame(1, $this->testDb->table('company_bank_accounts')->countAllResults());
    }

    // ---------- the signature must really be an image ----------

    public function testSignatureMustBeARealImage(): void
    {
        $error = ['signature' => 'Upload a PNG, JPG or WebP image.'];
        foreach (['data:image/png;base64,AAAAAAAAAAAAAAAA', 'data:image/png;base64,' . base64_encode('<script>alert(1)</script>'),
            'data:image/jpeg;base64,' . base64_encode("\x89PNG\r\n\x1a\n0000000000")] as $fake) {
            $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company/signature', ['signature' => $fake]), $error);
        }

        $png = base64_encode("\x89PNG\r\n\x1a\n" . str_repeat("\0", 24));
        $this->api('put', 'api/company/signature', ['signature' => "data:image/png;base64,{$png}"])->assertStatus(200);
    }

    // ---------- names, GSTINs and dates ----------

    public function testRequiredNamesCannotContainLineBreaks(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/clients', $this->party(['name' => "Line\nBreak"])),
            ['name' => "Party name can't contain line breaks or hidden characters."]);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => "INV\x01"])),
            ['invoiceNumber' => "Invoice number can't contain line breaks or hidden characters."]);
    }

    public function testGstinCheckDigitIsVerified(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/clients', $this->party(['gstin' => '03ABCDE1234F1Z5'])),
            ['gstin' => "This GSTIN's last character doesn't match. Please check it."]);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company(['gstin' => '03ABCDE1234F1Z5'])),
            ['gstin' => "This GSTIN's last character doesn't match. Please check it."]);

        $this->api('post', 'api/clients', $this->party(['gstin' => '03ABCDE1234F1ZA']))->assertStatus(201);
        $this->api('post', 'api/clients', $this->party(['name' => 'Mumbai Co', 'stateCode' => '27', 'gstin' => '27AAPFU0939F1ZV']))->assertStatus(201);
    }

    public function testDocumentDatesStayWithin1900And2099(): void
    {
        foreach (['0001-01-01', '1899-12-31', '2100-01-01', '9999-12-31'] as $date) {
            $this->assertSame(400, $this->statusOf(fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceDate' => $date]))), $date);
        }
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceDate' => '1900-01-01']))->assertStatus(201);
    }

    // ---------- numbers sent as JSON numbers ----------

    public function testDocumentNumberSentAsANumberIsSaved(): void
    {
        $saved = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 12345])));
        $this->assertSame('12345', $saved['invoiceNumber']);
    }

    // ---------- a failed save doesn't spoil the next one ----------

    public function testSaveAfterADuplicateNumberIsKept(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party))->assertStatus(201);
        $this->assertApiError(409, 'This invoice number is already used.', fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party)),
            ['invoiceNumber' => 'This invoice number is already used.']);

        // Same connection, as in one request.
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 'INV-2']))->assertStatus(201);
        $this->assertSame(2, $this->testDb->table('invoices')->countAllResults());
    }

    // ---------- heads have no opening balance ----------

    public function testHeadsStoreNoOpeningBalance(): void
    {
        $head = $this->json($this->api('post', 'api/clients', $this->party(['name' => 'Rent', 'partyType' => 'expense', 'stateCode' => null, 'openingBalance' => 500])));
        $this->assertEquals(0, $head['openingBalance']);
    }

    // ---------- demo payments only when asked for ----------

    public function testDemoPaymentsAreOffUnlessSet(): void
    {
        $saved = [$_ENV['PAYMENT_DEMO'] ?? null, $_SERVER['PAYMENT_DEMO'] ?? null, getenv('PAYMENT_DEMO')];
        try {
            $_ENV['PAYMENT_DEMO'] = $_SERVER['PAYMENT_DEMO'] = '';
            putenv('PAYMENT_DEMO=');
            $this->assertFalse((new Payu())->demo);

            $_ENV['PAYMENT_DEMO'] = $_SERVER['PAYMENT_DEMO'] = 'true';
            putenv('PAYMENT_DEMO=true');
            $this->assertTrue((new Payu())->demo);
        } finally {
            foreach (['_ENV', '_SERVER'] as $i => $global) {
                if ($saved[$i] === null) {
                    unset($GLOBALS[$global]['PAYMENT_DEMO']);
                } else {
                    $GLOBALS[$global]['PAYMENT_DEMO'] = $saved[$i];
                }
            }
            putenv($saved[2] === false ? 'PAYMENT_DEMO' : "PAYMENT_DEMO={$saved[2]}");
        }
    }

    // ---------- passwords, usernames, phones and logins ----------

    public function testPasswordOver72BytesIsRefused(): void
    {
        // 40 characters but 76 bytes: bcrypt would ignore the end.
        $password = str_repeat('é', 36) . 'Zq1!';
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me/password', ['currentPassword' => 'Str0ng!Passw0rd', 'newPassword' => $password]),
            ['newPassword' => 'Password is too long (letters like é count as 2 of the 72 characters).']);
    }

    public function testEasyPasswordsAreRefused(): void
    {
        $details = ['username' => 'new_owner', 'email' => 'newowner@example.com', 'phone' => '9123456780'];
        foreach (['Password1!' => 'This password is too easy to guess. Try a few unrelated words.',
            'Welcome@123' => 'This password is too easy to guess. Try a few unrelated words.',
            'New_owner1!' => "Password can't contain your username or email.",
            'xNewOwner#9' => "Password can't contain your username or email."] as $password => $message) {
            $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup/code', $this->signupDetails([...$details, 'password' => $password]), false),
                ['password' => $message]);
        }
    }

    public function testChangedPasswordCannotContainTheUsername(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me/password', ['currentPassword' => 'Str0ng!Passw0rd', 'newPassword' => 'Test_Owner#2026']),
            ['newPassword' => "Password can't contain your username or email."]);
    }

    public function testReservedOrSymbolOnlyUsernamesAreRefused(): void
    {
        $details = ['email' => 'new@example.com', 'phone' => '9123456780'];
        $this->assertApiError(409, 'That username is already taken.', fn () => $this->api('post', 'api/auth/signup/code', $this->signupDetails([...$details, 'username' => 'admin']), false),
            ['username' => 'That username is already taken.']);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup/code', $this->signupDetails([...$details, 'username' => '...']), false),
            ['username' => 'Use 3–30 letters, numbers, dots or underscores, with at least one letter or number.']);

        $this->assertApiError(409, 'That username is already taken.',
            fn () => $this->api('put', 'api/auth/me', ['name' => 'Test Owner', 'username' => 'support', 'email' => 'owner@example.com', 'phone' => '9876543210']));
    }

    public function testPhoneWithAnInternationalPrefixIsStillTaken(): void
    {
        foreach (['00919876543210', '0919876543210', '+0919876543210'] as $phone) {
            $this->assertSame(409, $this->statusOf(fn () => $this->api('post', 'api/auth/signup/code',
                $this->signupDetails(['username' => 'twin_user', 'email' => 'twin@example.com', 'phone' => $phone]), false)), $phone);
        }
    }

    public function testUsernameAndEmailShareOneLoginLimit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(401, $this->statusOf(fn () => $this->api('post', 'api/auth/login', ['login' => 'test_owner', 'password' => "Wrong{$i}!pass"], false)));
            $this->assertSame(401, $this->statusOf(fn () => $this->api('post', 'api/auth/login', ['login' => 'owner@example.com', 'password' => "Wrong{$i}!pass"], false)));
        }

        $this->assertSame(429, $this->statusOf(fn () => $this->api('post', 'api/auth/login', ['login' => 'test_owner', 'password' => 'Str0ng!Passw0rd'], false)));
    }
}
