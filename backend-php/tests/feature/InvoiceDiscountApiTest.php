<?php

use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Per-line discount on invoices (% or ₹), with GST on the amount after discount.
 *
 * @internal
 */
final class InvoiceDiscountApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private int $party;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
        // GST applies only with our GSTIN; the party is in our state (03) → CGST + SGST.
        $this->testDb->table('companies')->update(['gstin' => '03ABCDE1234F1Z5']);
        $this->party = $this->createParty();
    }

    private function discounted(float $qty, float $rate, float $gst, string $type, float $value): array
    {
        return [...$this->line($rate), 'quantity' => $qty, 'gstRate' => $gst, 'discountType' => $type, 'discountValue' => $value];
    }

    public function testDiscountsAreSavedAndTaxedAfterDiscount(): void
    {
        $res = $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [
            $this->discounted(2, 500, 18, 'percent', 10),
            $this->discounted(1, 200, 0, 'amount', 20),
        ]]));
        $res->assertStatus(201);
        $invoice = $this->json($res);

        $this->assertEquals(['totalDiscount' => 120, 'subTotal' => 1080, 'totalCgst' => 81, 'totalSgst' => 81, 'totalIgst' => 0, 'totalTax' => 162, 'grandTotal' => 1242],
            $invoice['totals']);
        $this->assertEquals(['percent', 10, 100, 900, 1062], [
            $invoice['lines'][0]['discountType'], $invoice['lines'][0]['discountValue'], $invoice['lines'][0]['discountAmount'],
            $invoice['lines'][0]['taxableAmount'], $invoice['lines'][0]['lineTotal'],
        ]);
        $this->assertEquals(['amount', 20, 20, 180], [
            $invoice['lines'][1]['discountType'], $invoice['lines'][1]['discountValue'], $invoice['lines'][1]['discountAmount'], $invoice['lines'][1]['lineTotal'],
        ]);
        // The party owes the discounted total.
        $this->assertEqualsWithDelta(1242, $this->json($this->api('get', "api/clients/{$this->party}"))['closingBalance'], 0.001);
    }

    public function testInvoicesWithoutDiscountFieldsStillWork(): void
    {
        $res = $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [[...$this->line(100), 'gstRate' => 18]]]));
        $res->assertStatus(201);
        $invoice = $this->json($res);

        $this->assertEquals(['percent', 0, 0, 118], [
            $invoice['lines'][0]['discountType'], $invoice['lines'][0]['discountValue'], $invoice['lines'][0]['discountAmount'], $invoice['totals']['grandTotal'],
        ]);
        $this->assertEquals(0, $invoice['totals']['totalDiscount']);
    }

    public function testBadDiscountsAreRefusedPerLine(): void
    {
        $this->assertApiError(400, 'Please fix the highlighted fields.', fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [
            $this->discounted(1, 100, 0, 'percent', 101),
            $this->discounted(2, 100, 0, 'amount', 200.01),
            $this->discounted(1, 100, 0, 'amount', -1),
            $this->discounted(1, 100, 0, 'flat', 5),
        ]])), [
            'lines.0.discountValue' => 'Discount % must be 100 or less.',
            'lines.1.discountValue' => "Discount can't be more than the line amount.",
            'lines.2.discountValue' => "Discount can't be negative.",
            'lines.3.discountType'  => 'Choose % or ₹ for the discount.',
        ]);
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());
    }

    public function testFullDiscountIsAllowed(): void
    {
        $res = $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['lines' => [
            $this->discounted(1, 100, 18, 'amount', 100), $this->line(50),
        ]]));
        $res->assertStatus(201);
        $this->assertEquals(50, $this->json($res)['totals']['grandTotal']);
    }

    public function testPurchasesIgnoreDiscountFields(): void
    {
        $res = $this->api('post', 'api/purchases', [
            'clientId' => $this->party, 'purchaseNumber' => 'B-1', 'purchaseDate' => '2026-12-05', 'note' => null,
            'lines' => [$this->discounted(1, 100, 0, 'percent', 50)],
        ]);
        $res->assertStatus(201);
        $this->assertEquals(100, $this->json($res)['totals']['grandTotal']);
    }
}
