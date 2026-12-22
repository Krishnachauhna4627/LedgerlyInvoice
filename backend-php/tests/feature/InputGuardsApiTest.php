<?php

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for problems found by destructive testing:
 *  - impossible dates (2026-02-30) were saved as 0000-00-00;
 *  - a party with sale invoices could be deleted, leaving the invoices without a party;
 *  - a non-number in a number field, or a body that isn't a JSON object, gave 500 on PHP 8.5 (NaN → string);
 *  - amounts too large for their DECIMAL columns were silently cut (MySQL non-strict) and saved with 201;
 *  - impossible dates in ?from / ?to filters, and a dashboard period from year 0001, gave 500;
 *  - a NUL byte in a new password gave 500 (bcrypt refuses it).
 *
 * A 500 here shows up as an ErrorException instead of the expected HttpError, failing assertApiError().
 *
 * @internal
 */
final class InputGuardsApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private int $party;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
        $this->party = $this->createParty();
    }

    private const INVALID = 'Please fix the highlighted fields.';

    // ---------- impossible dates ----------

    /**
     * @return iterable<string, array{string}>
     */
    public static function impossibleDates(): iterable
    {
        yield '30 February' => ['2026-02-30'];
        yield '29 February, not a leap year' => ['2026-02-29'];
        yield 'month 13' => ['2026-13-01'];
        yield 'all zeros' => ['0000-00-00'];
    }

    #[DataProvider('impossibleDates')]
    public function testReceiptWithAnImpossibleDateIsRefused(string $date): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptDate' => $date])),
            ['receiptDate' => 'Receipt date must be a valid date.']);
        $this->assertSame(0, $this->testDb->table('receipts')->countAllResults());
    }

    #[DataProvider('impossibleDates')]
    public function testInvoiceWithAnImpossibleDateIsRefused(string $date): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceDate' => $date])),
            ['invoiceDate' => 'Invoice date must be a valid date.']);
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['dueDate' => $date])),
            ['dueDate' => 'Due date must be a valid date.']);
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());
    }

    public function testPurchaseAndPaymentWithAnImpossibleDateAreRefused(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/purchases', [
            'clientId' => $this->party, 'purchaseNumber' => 'PUR-1', 'purchaseDate' => '2026-02-30', 'note' => null,
            'lines' => [$this->line(100)],
        ]), ['purchaseDate' => 'Purchase date must be a valid date.']);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/payments', [
            'clientId' => $this->party, 'paymentNumber' => 'PAY-1', 'paymentDate' => '2026-04-31', 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => 100, 'reference' => null,
        ]), ['paymentDate' => 'Payment date must be a valid date.']);
    }

    public function testLeapDayIsAccepted(): void
    {
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptDate' => '2028-02-29']))->assertStatus(201);
        $this->assertSame('2028-02-29', $this->testDb->table('receipts')->get()->getRowArray()['receipt_date']);
    }

    // ---------- deleting a party ----------

    public function testPartyWithInvoicesCannotBeDeleted(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party))->assertStatus(201);

        $this->assertApiError(409, 'This party has invoices. Delete their invoices first.',
            fn () => $this->api('delete', "api/clients/{$this->party}"));

        $invoice = $this->testDb->table('invoices')->get()->getRowArray();
        $this->assertSame($this->party, (int) $invoice['client_id'], 'the invoice keeps its party');
        $this->assertEqualsWithDelta(100, $this->json($this->api('get', "api/clients/{$this->party}"))['closingBalance'], 0.001);
    }

    public function testPartyWithOnlyADraftInvoiceCannotBeDeleted(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['status' => 'draft']))->assertStatus(201);

        $this->assertApiError(409, 'This party has invoices. Delete their invoices first.',
            fn () => $this->api('delete', "api/clients/{$this->party}"));
    }

    public function testPartyCanBeDeletedOnceItsInvoicesAreGone(): void
    {
        $id = $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party)))['id'];
        $this->api('delete', "api/invoices/{$id}")->assertStatus(204);

        $this->api('delete', "api/clients/{$this->party}")->assertStatus(204);
        $this->assertSame(0, $this->testDb->table('clients')->countAllResults());
    }

    public function testPartyWithReceiptsIsStillProtected(): void
    {
        $this->api('post', 'api/receipts', $this->receiptBody($this->party))->assertStatus(201);

        $this->assertApiError(409, 'This party has receipts. Delete their receipts first.',
            fn () => $this->api('delete', "api/clients/{$this->party}"));
    }

    // ---------- non-numbers and bodies that aren't JSON objects: 400, never 500 ----------

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notNumbers(): iterable
    {
        yield 'text' => ['abc'];
        yield 'list' => [[1]];
        yield 'object' => [['value' => 1]];
        yield 'text "NaN"' => ['NaN'];
    }

    #[DataProvider('notNumbers')]
    public function testReceiptAmountThatIsNotANumberIsAFieldError(mixed $amount): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['amount' => $amount])),
            ['amount' => 'Amount must be a number.']);
    }

    public function testMissingAmountIsAFieldError(): void
    {
        $body = $this->receiptBody($this->party);
        unset($body['amount']);

        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/receipts', $body),
            ['amount' => 'Amount must be a number.']);
    }

    public function testInvoiceRateThatIsNotANumberIsAFieldError(): void
    {
        $line = ['unitPrice' => 'abc'] + $this->line(100);

        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$line]])),
            ['lines.0.unitPrice' => 'Rate must be a number.']);
    }

    public function testItemPriceThatIsNotANumberIsAFieldError(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/items', [
            'name' => 'Widget', 'hsnSac' => null, 'unit' => null, 'unitPrice' => 'abc', 'gstRate' => 0, 'openingStock' => 0,
        ]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notJsonObjects(): iterable
    {
        yield 'empty body' => [''];
        yield 'JSON list' => ['[1,2,3]'];
        yield 'JSON text' => ['"hello"'];
        yield 'JSON number' => ['42'];
        yield 'JSON null' => ['null'];
    }

    #[DataProvider('notJsonObjects')]
    public function testBodyThatIsNotAJsonObjectIsAFieldError(string $raw): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->apiRaw('post', 'api/receipts', $raw),
            ['amount' => 'Amount must be a number.']);
        $this->assertSame(0, $this->testDb->table('receipts')->countAllResults());
    }

    public function testMalformedJsonIsStillA400(): void
    {
        $this->assertApiError(400, 'Request body must be valid JSON.', fn () => $this->apiRaw('post', 'api/receipts', '{"amount": 10,'));
    }

    public function testValidReceiptStillSaves(): void
    {
        $res = $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['amount' => '250.50']));

        $res->assertStatus(201);
        $this->assertEqualsWithDelta(250.5, $this->json($res)['amount'], 0.001);
    }

    // ---------- amounts too large for their columns: 400, never silently cut ----------

    private const TOO_LARGE = 'Amounts on this bill are too large (the limit is ₹99,999 crore).';

    public function testInvoiceWhoseTotalDoesNotFitIsRefused(): void
    {
        // Both values are within their own limits; ₹10^13 + 18% GST is not.
        $line = ['quantity' => 1000000, 'unitPrice' => 10000000, 'gstRate' => 18] + $this->line(1);

        $this->assertApiError(400, self::TOO_LARGE,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$line]])),
            ['lines' => self::TOO_LARGE]);
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());
    }

    public function testInvoiceWhoseLinesAddUpToTooMuchIsRefused(): void
    {
        // Each line fits; 200 of them don't.
        $line = ['quantity' => 1000, 'unitPrice' => 9999999999] + $this->line(1);

        $this->assertApiError(400, self::TOO_LARGE,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => array_fill(0, 200, $line)])));
    }

    public function testPurchaseWhoseTotalDoesNotFitIsRefused(): void
    {
        $line = ['quantity' => 1000, 'unitPrice' => 9999999999, 'gstRate' => 28] + $this->line(1);

        $this->assertApiError(400, self::TOO_LARGE, fn () => $this->api('post', 'api/purchases', [
            'clientId' => $this->party, 'purchaseNumber' => 'PUR-1', 'purchaseDate' => '2026-12-01', 'note' => null,
            'paymentMode' => 'cash', 'lines' => [$line],
        ]), ['lines' => self::TOO_LARGE]);
        $this->assertSame(0, $this->testDb->table('purchases')->countAllResults());
        $this->assertSame(0, $this->testDb->table('vendor_payments')->countAllResults(), 'no cash payment either');
    }

    public function testLargestBillThatFitsIsSavedExactly(): void
    {
        $line = ['quantity' => 99999.999, 'unitPrice' => 9999999.99] + $this->line(1);
        $res  = $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$line]]));

        $res->assertStatus(201);
        $this->assertEqualsWithDelta(999999989000, $this->json($res)['grandTotal'], 0.001);
        $this->assertSame('99999.999', $this->testDb->table('invoice_items')->get()->getRowArray()['quantity']);
    }

    public function testQuantityTooLargeForItsColumnIsAFieldError(): void
    {
        $line = ['quantity' => 1000000000, 'unitPrice' => 0.01] + $this->line(1);

        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$line]])),
            ['lines.0.quantity' => 'Quantity is too large.']);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/items', [
            'name' => 'Widget', 'hsnSac' => null, 'unit' => null, 'unitPrice' => 1, 'gstRate' => 0, 'openingStock' => 1000000000,
        ]), ['openingStock' => 'Opening stock is too large.']);
    }

    // ---------- impossible dates in ?from / ?to: same answer as any bad value, never 500 ----------

    /**
     * @return iterable<string, array{string}>
     */
    public static function reportUrlsWithImpossibleDates(): iterable
    {
        yield 'sales' => ['api/reports/sales?from=2026-13-45'];
        yield 'purchases' => ['api/reports/purchases?from=2026-02-30'];
        yield 'heads' => ['api/reports/heads?from=2026-02-31'];
        yield 'sales export' => ['api/reports/sales/export?to=2026-02-30'];
        yield 'dashboard custom' => ['api/reports/dashboard?period=custom&from=2026-01-01&to=2026-02-30'];
    }

    #[DataProvider('reportUrlsWithImpossibleDates')]
    public function testReportWithAnImpossibleDateIsNotFound(string $url): void
    {
        $this->assertApiError(404, 'Not found.', fn () => $this->api('get', $url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function listUrlsWithImpossibleDates(): iterable
    {
        yield 'invoices' => ['api/invoices?from=2026-02-30'];
        yield 'receipts' => ['api/receipts?to=2026-04-31'];
        yield 'purchases' => ['api/purchases?from=2026-02-31'];
        yield 'payments' => ['api/payments?to=2026-13-01'];
        yield 'cash transfers' => ['api/cash-transfers?from=2026-00-00'];
    }

    #[DataProvider('listUrlsWithImpossibleDates')]
    public function testListWithAnImpossibleDateIgnoresTheFilter(string $url): void
    {
        $this->api('get', $url)->assertStatus(200);
    }

    public function testLedgerWithAnImpossibleDateShowsTheWholeLedger(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party))->assertStatus(201);
        $res = $this->api('get', "api/clients/{$this->party}/ledger?from=2026-02-30&to=2026-12-31");

        $res->assertStatus(200);
        $this->assertEqualsWithDelta(100, $this->json($res)['totals']['closingBalance'], 0.001);
    }

    public function testDashboardCustomPeriodFromYearOneWorks(): void
    {
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party))->assertStatus(201);

        foreach ([['0001-01-01', '9999-12-31'], ['0001-01-01', '2026-12-31'], ['0500-06-15', '2026-12-31']] as [$from, $to]) {
            $res = $this->api('get', "api/reports/dashboard?period=custom&from={$from}&to={$to}");
            $res->assertStatus(200);
            $this->assertEqualsWithDelta(100, $this->json($res)['sales']['amount'], 0.001, "{$from} – {$to}");
        }
    }

    public function testDashboardPreviousPeriodStopsAtTheEarliestDate(): void
    {
        $this->assertSame(
            ['from' => '0001-01-01', 'to' => '9999-12-31', 'prevFrom' => '1000-01-02', 'prevTo' => '1000-01-01', 'months' => 24],
            \App\Controllers\Api\Reports::dashboardPeriod('custom', '2026-12-22', '0001-01-01', '9999-12-31'),
            'no room before "from": an empty previous period',
        );
        $period = \App\Controllers\Api\Reports::dashboardPeriod('custom', '2026-12-22', '1500-01-01', '2026-12-31');
        $this->assertSame(['1000-01-01', '1499-12-31'], [$period['prevFrom'], $period['prevTo']], 'cut at the earliest date');
        $period = \App\Controllers\Api\Reports::dashboardPeriod('custom', '2026-12-22', '2026-12-01', '2026-12-10');
        $this->assertSame(['2026-11-21', '2026-11-30'], [$period['prevFrom'], $period['prevTo']], 'normal ranges unchanged');
    }

    // ---------- a NUL byte in a new password: 400, never 500 ----------

    private const NUL_PASSWORD = "Str0ng!\u{0}Passw0rd";
    private const NO_CONTROL   = 'Password must not contain control characters.';

    public function testSignupPasswordWithANulByteIsAFieldError(): void
    {
        $details = $this->signupDetails(['username' => 'nul_user', 'email' => 'nul@example.com', 'phone' => '9123456789', 'password' => self::NUL_PASSWORD]);

        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup/code', $details, false),
            ['password' => self::NO_CONTROL]);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/auth/signup', [...$details, 'code' => '123456'], false),
            ['password' => self::NO_CONTROL]);
    }

    public function testChangedPasswordWithANulByteIsAFieldError(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/auth/me/password', [
            'currentPassword' => 'Str0ng!Passw0rd', 'newPassword' => self::NUL_PASSWORD,
        ]), ['newPassword' => self::NO_CONTROL]);
    }

    public function testResetPasswordWithANulByteIsAFieldErrorAndKeepsTheLink(): void
    {
        // The API sends the link after answering (at shutdown), so ask the service directly.
        (new \App\Libraries\AuthService())->sendPasswordResetLink('owner@example.com');
        preg_match('/[0-9a-f]{64}/', end(\App\Libraries\Mailer::$outbox)['text'], $m);

        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/auth/reset-password', ['token' => $m[0], 'password' => self::NUL_PASSWORD], false),
            ['password' => self::NO_CONTROL]);
        $this->api('post', 'api/auth/reset-password', ['token' => $m[0], 'password' => 'N3w!Passw0rd'], false)->assertStatus(204);
    }
}
