<?php

use App\Libraries\Gst;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Line discounts: taken off quantity × rate before GST. Mirrored in frontend core/gst/gst.ts.
 *
 * @internal
 */
final class GstDiscountTest extends CIUnitTestCase
{
    private static function line(float $qty, float $rate, float $gst, string $type = 'percent', float $value = 0): array
    {
        return ['quantity' => $qty, 'unitPrice' => $rate, 'gstRate' => $gst, 'discountType' => $type, 'discountValue' => $value];
    }

    public function testPercentDiscountComesOffBeforeGst(): void
    {
        $l = Gst::calculateLine(self::line(2, 500, 18, 'percent', 10), false);

        $this->assertSame([100.0, 900.0, 81.0, 81.0, 162.0, 1062.0], [
            $l['discountAmount'], $l['taxableAmount'], $l['cgst'], $l['sgst'], $l['totalTax'], $l['lineTotal'],
        ]);
    }

    public function testRupeeDiscountComesOffBeforeGst(): void
    {
        $l = Gst::calculateLine(self::line(3, 100, 12, 'amount', 50), true);

        $this->assertSame([50.0, 250.0, 30.0, 280.0], [$l['discountAmount'], $l['taxableAmount'], $l['igst'], $l['lineTotal']]);
    }

    public function testDiscountRoundsAndNeverPassesTheLineAmount(): void
    {
        $this->assertSame(33.33, Gst::calculateLine(self::line(1, 99.99, 0, 'percent', 33.333), false)['discountAmount']);
        $this->assertSame(0.0, Gst::calculateLine(self::line(1, 100, 18, 'amount', 500), false)['taxableAmount']);
        $this->assertSame(0.0, Gst::calculateLine(self::line(1, 100, 18, 'percent', 100), false)['lineTotal']);
    }

    public function testLinesWithoutADiscountAreUnchanged(): void
    {
        $l = Gst::calculateLine(['quantity' => 2, 'unitPrice' => 50, 'gstRate' => 5], false);

        $this->assertSame([0.0, 100.0, 105.0], [$l['discountAmount'], $l['taxableAmount'], $l['lineTotal']]);
    }

    public function testInvoiceTotalsAddUpDiscounts(): void
    {
        $calc = Gst::calculateInvoice([self::line(1, 1000, 18, 'percent', 5), self::line(1, 200, 0, 'amount', 20)], '03', '03');

        $this->assertSame(
            ['totalDiscount' => 70.0, 'subTotal' => 1130.0, 'totalCgst' => 85.5, 'totalSgst' => 85.5, 'totalIgst' => 0.0, 'totalTax' => 171.0, 'grandTotal' => 1301.0],
            $calc['totals'],
        );
    }
}
