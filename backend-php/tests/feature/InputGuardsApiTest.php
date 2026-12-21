<?php

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for problems found by destructive testing:
 *  - impossible dates (2026-02-30) were saved as 0000-00-00;
 *  - a party with sale invoices could be deleted, leaving the invoices without a party;
 *  - a non-number in a number field, or a body that isn't a JSON object, gave 500 on PHP 8.5 (NaN → string).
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
}
