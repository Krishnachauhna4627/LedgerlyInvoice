<?php

use App\Libraries\DocumentNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Regression tests for data problems found by destructive testing:
 *  - dashboard payable was worked out per vendor name (renaming a vendor, or two vendors with one name, broke it);
 *  - an invoice could be marked paid / unpaid by hand against what its receipts say;
 *  - decimals beyond what a column keeps were rounded away silently (rate 0.005, receipt 0.001, GST 0.001%);
 *  - next-number suggested taken numbers (full-width digits, 16+ digit numbers), failing every cash sale;
 *  - huge ids, lines sent as an object and arrays in line fields gave 500;
 *  - a product on invoices could be deleted (its stock ledger lost them);
 *  - the business GSTIN wasn't checked against its state.
 *
 * @internal
 */
final class DataGuardsApiTest extends LedgerlyDatabaseTestCase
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

    private function purchase(int $vendor, array $overrides = []): void
    {
        $this->api('post', 'api/purchases', [
            'clientId' => $vendor, 'purchaseNumber' => 'B-' . uniqid(), 'purchaseDate' => '2026-12-05', 'note' => null,
            'lines' => [$this->line(100)], ...$overrides,
        ])->assertStatus(201);
    }

    private function payment(int $vendor, float $amount): void
    {
        $this->api('post', 'api/payments', [
            'clientId' => $vendor, 'paymentNumber' => 'P-' . uniqid(), 'paymentDate' => '2026-12-06', 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => $amount, 'reference' => null,
        ])->assertStatus(201);
    }

    /**
     * @return array{amount: float, count: int} payable at the end of December
     */
    private function payable(): array
    {
        $payable = $this->json($this->api('get', 'api/reports/dashboard?period=custom&from=2026-12-01&to=2026-12-31'))['payable'];

        return ['amount' => $payable['amount'], 'count' => $payable['count']];
    }

    // ---------- payable is per vendor (party), not per name ----------

    public function testPayableFollowsTheVendorWhenRenamed(): void
    {
        $this->purchase($this->party);
        $this->api('put', "api/clients/{$this->party}", [
            'name' => 'Renamed Traders', 'stateCode' => '03', 'address' => null, 'gstin' => null, 'phone' => null, 'email' => null, 'openingBalance' => 0,
        ])->assertStatus(200);
        $this->payment($this->party, 100);

        $this->assertEquals(['amount' => 0, 'count' => 0], $this->payable());
    }

    public function testTwoVendorsWithOneNameKeepTheirOwnBalances(): void
    {
        $other = $this->createParty('both ways traders');
        $this->purchase($this->party);
        $this->payment($other, 100);

        $this->assertEquals(['amount' => 100, 'count' => 1], $this->payable(), 'the advance to the other vendor does not pay this bill');
    }

    // ---------- paid / unpaid follows the receipts ----------

    private function invoice(array $overrides = []): int
    {
        return $this->json($this->api('post', 'api/invoices', $this->invoiceBody($this->party, $overrides)))['id'];
    }

    public function testPaidWithoutAReceiptIsRefused(): void
    {
        $id = $this->invoice();

        $this->assertApiError(409, 'No receipt covers this invoice yet. Record a receipt to mark it paid.',
            fn () => $this->api('patch', "api/invoices/{$id}/status", ['status' => 'paid']));
        $this->assertSame('unpaid', $this->json($this->api('get', "api/invoices/{$id}"))['status']);
    }

    public function testUnpaidOnACoveredInvoiceIsRefused(): void
    {
        $id = $this->invoice();
        $this->api('post', 'api/receipts', $this->receiptBody($this->party))->assertStatus(201);

        $this->assertApiError(409, 'Receipts cover this invoice, so it stays paid. Change or delete the receipt first.',
            fn () => $this->api('patch', "api/invoices/{$id}/status", ['status' => 'unpaid']));
        $this->assertSame('paid', $this->json($this->api('get', "api/invoices/{$id}"))['status']);
    }

    public function testUnpaidOnACashSaleIsRefused(): void
    {
        $id = $this->invoice(['paymentMode' => 'cash']);

        $this->assertApiError(409, 'This is a cash / bank sale, so it stays paid. Edit the invoice and set its payment to Credit to mark it unpaid.',
            fn () => $this->api('patch', "api/invoices/{$id}/status", ['status' => 'unpaid']));
        $this->assertSame(1, $this->testDb->table('receipts')->countAllResults(), 'its receipt is kept');
    }

    public function testDraftCanStillBeIssuedAndPutBack(): void
    {
        $id = $this->invoice(['status' => 'draft']);
        $this->api('post', 'api/receipts', $this->receiptBody($this->party))->assertStatus(201);

        // Issuing settles it against the receipt that is already there.
        $this->assertSame('paid', $this->json($this->api('patch', "api/invoices/{$id}/status", ['status' => 'unpaid']))['status']);
        $this->assertSame('draft', $this->json($this->api('patch', "api/invoices/{$id}/status", ['status' => 'draft']))['status']);
        $this->assertSame('paid', $this->json($this->api('patch', "api/invoices/{$id}/status", ['status' => 'paid']))['status']);
    }

    // ---------- no more decimals than the column keeps ----------

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function tooManyDecimals(): iterable
    {
        yield 'rate' => [['unitPrice' => 0.005], 'lines.0.unitPrice', 'Rate can have at most 2 decimals.'];
        yield 'quantity' => [['quantity' => 0.0001], 'lines.0.quantity', 'Quantity can have at most 3 decimals.'];
        yield 'GST %' => [['gstRate' => 7.333], 'lines.0.gstRate', 'GST % can have at most 2 decimals.'];
        yield 'discount' => [['discountType' => 'amount', 'discountValue' => 1.005], 'lines.0.discountValue', 'Discount can have at most 2 decimals.'];
    }

    #[DataProvider('tooManyDecimals')]
    public function testLineValueWithTooManyDecimalsIsAFieldError(array $change, string $field, string $message): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$change + $this->line(100)]])),
            [$field => $message]);
    }

    public function testAmountBelowOnePaisaIsAFieldError(): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['amount' => 0.001])),
            ['amount' => 'Amount can have at most 2 decimals.']);
    }

    public function testValuesThatFitTheirColumnsAreKept(): void
    {
        // GST is only charged with our own GSTIN.
        $this->testDb->table('companies')->update(['gstin' => '03ABCDE1234F1ZA']);
        $line = ['quantity' => 2.125, 'unitPrice' => 10.25, 'gstRate' => 0.25] + $this->line(1);
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$line]]))->assertStatus(201);

        $row = $this->testDb->table('invoice_items')->get()->getRowArray();
        $this->assertSame(['2.125', '10.25', '0.25'], [$row['quantity'], $row['unit_price'], $row['gst_rate']]);
    }

    // ---------- next-number never suggests a taken number ----------

    public function testNextNumberSkipsAFullWidthDigitTwin(): void
    {
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptNumber' => '1']))->assertStatus(201);
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptNumber' => '２']))->assertStatus(201);

        $this->assertSame('3', $this->json($this->api('get', 'api/receipts/next-number'))['receiptNumber']);
        // A cash sale numbers its receipt the same way, so it saves.
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 'CASH-1', 'paymentMode' => 'cash']))->assertStatus(201);
    }

    public function testNextNumberIsExactForLongNumbers(): void
    {
        $this->invoice(['invoiceNumber' => '9007199254740992']);
        $this->assertSame('9007199254740993', $this->json($this->api('get', 'api/invoices/next-number'))['invoiceNumber']);

        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptNumber' => str_repeat('9', 40)]))->assertStatus(201);
        $next = $this->json($this->api('get', 'api/receipts/next-number'))['receiptNumber'];
        $this->assertLessThanOrEqual(40, strlen($next), 'fits the column');
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 'CASH-2', 'paymentMode' => 'cash']))->assertStatus(201);
        $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['invoiceNumber' => 'CASH-3', 'paymentMode' => 'cash']))->assertStatus(201);
    }

    public function testIncrementWorksOnAnyLength(): void
    {
        $this->assertSame('1', DocumentNumbers::increment('0'));
        $this->assertSame('10', DocumentNumbers::increment('9'));
        $this->assertSame('1000', DocumentNumbers::increment('999'));
        $this->assertSame('12345678901234567890124', DocumentNumbers::increment('12345678901234567890123'));
    }

    // ---------- 400, never 500, for malformed bodies ----------

    public function testHugeIdsAreFieldErrors(): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['clientId' => 1e20])));
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['clientId' => '1e30'])));
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['mode' => 'bank', 'bankAccountId' => '99999999999999999999'])));
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [['itemId' => 1e20] + $this->line(1)]])));
    }

    public function testLinesSentAsAnObjectIsAFieldError(): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => ['a' => $this->line(100)]])),
            ['lines' => 'Add at least one product/service.']);
    }

    public function testArraysInLineFieldsAreFieldErrors(): void
    {
        $line = ['description' => ['x', 'y'], 'narration' => ['n'], 'hsnSac' => ['h']] + $this->line(1);

        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [$line]])),
            ['lines.0.description' => 'Invalid input: expected a single value, received array']);
        $this->assertApiError(400, self::INVALID, fn () => $this->api('post', 'api/purchases', [
            'clientId' => $this->party, 'purchaseNumber' => 'B-1', 'purchaseDate' => '2026-12-05', 'note' => null, 'lines' => [$line],
        ]), ['lines.0.hsnSac' => 'Invalid input: expected a single value, received array']);
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());
    }

    // ---------- a product on invoices or purchases can't be deleted ----------

    private function item(): int
    {
        $res = $this->api('post', 'api/items', ['name' => 'Widget', 'hsnSac' => null, 'unit' => null, 'unitPrice' => 10, 'gstRate' => 0, 'openingStock' => 0]);
        $res->assertStatus(201);

        return $this->json($res)['id'];
    }

    public function testProductOnAnInvoiceCannotBeDeleted(): void
    {
        $item = $this->item();
        $this->invoice(['lines' => [['itemId' => $item] + $this->line(10)]]);

        $this->assertApiError(409, 'This product/service is on sale invoices. Delete those invoices first.',
            fn () => $this->api('delete', "api/items/{$item}"));
    }

    public function testProductOnAPurchaseCannotBeDeleted(): void
    {
        $item = $this->item();
        $this->purchase($this->party, ['lines' => [['itemId' => $item] + $this->line(10)]]);

        $this->assertApiError(409, 'This product/service is on purchases. Delete those purchases first.',
            fn () => $this->api('delete', "api/items/{$item}"));
    }

    public function testUnusedProductCanStillBeDeleted(): void
    {
        $this->api('delete', 'api/items/' . $this->item())->assertStatus(204);
    }

    // ---------- the business GSTIN belongs to its state ----------

    private function company(array $overrides = []): array
    {
        return ['name' => 'Test Co', 'address' => null, 'stateCode' => '03', 'gstin' => null, 'phone' => null, 'email' => null,
            'terms' => null, 'bankAccounts' => [], ...$overrides];
    }

    public function testCompanyGstinFromAnotherStateIsAFieldError(): void
    {
        $this->assertApiError(400, self::INVALID, fn () => $this->api('put', 'api/company', $this->company(['gstin' => '07ABCDE1234F1Z2'])),
            ['gstin' => 'GSTIN must start with the selected state code.']);
        $this->api('put', 'api/company', $this->company(['gstin' => '03ABCDE1234F1ZA']))->assertStatus(200);
    }
}
