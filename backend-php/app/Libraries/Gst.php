<?php

namespace App\Libraries;

use App\Exceptions\HttpError;

/**
 * GST rules shared by invoices and reports. Port of backend/src/lib/gst.js; the frontend mirrors these
 * in core/gst/ for live previews, but the server's numbers are the ones that get saved.
 */
class Gst
{
    /**
     * GST state codes ('25' and '28' are retired and intentionally missing).
     */
    public const STATE_CODES = [
        '01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12', '13', '14', '15', '16', '17', '18',
        '19', '20', '21', '22', '23', '24', '26', '27', '29', '30', '31', '32', '33', '34', '35', '36', '37', '38',
        '97', '99',
    ];

    public const GSTIN_PATTERN = '/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /**
     * Whether a GSTIN's last character is its check digit (the official mod-36 checksum over the first 14),
     * so a typo is caught. Mirrored in frontend core/gst/gst-states.ts.
     */
    public static function gstinChecksumValid(string $gstin): bool
    {
        $chars = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $sum   = 0;
        for ($i = 0; $i < 14; $i++) {
            $product = strpos($chars, $gstin[$i]) * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($product, 36) + $product % 36;
        }

        return $gstin[14] === $chars[(36 - $sum % 36) % 36];
    }

    /**
     * Units of measure for items and invoice lines (GST UQC codes). Mirrored in frontend core/data/units.ts.
     */
    public const UNITS = [
        'PCS', 'NOS', 'SET', 'PRS', 'DOZ', 'BOX', 'PAC', 'BAG', 'BTL', 'CTN', 'ROL',
        'GMS', 'KGS', 'QTL', 'TON', 'MLT', 'LTR', 'CMS', 'MTR', 'SQF', 'SQM', 'UNT', 'OTH',
    ];

    /**
     * The largest amount a DECIMAL(14,2) money column holds. MySQL (non-strict) would silently cut anything
     * bigger to this value, so a bill whose amounts don't fit is refused instead (assertAmountsFit()).
     */
    public const MAX_AMOUNT = 999999999999.99;

    /**
     * Refuses (400) a bill whose worked-out lines or totals don't fit the money columns: quantity × rate can be
     * far larger than either limit allows on its own.
     *
     * @param list<array<string, mixed>> $lines  lines from calculateLines()
     * @param array<array-key, float>    $totals the bill's totals
     */
    public static function assertAmountsFit(array $lines, array $totals): void
    {
        $amounts = [...array_values($totals)];
        foreach ($lines as $line) {
            foreach (['discountAmount', 'taxableAmount', 'cgst', 'sgst', 'igst', 'totalTax', 'lineTotal'] as $key) {
                $amounts[] = $line[$key] ?? 0.0;
            }
        }
        if (max($amounts) > self::MAX_AMOUNT) {
            $message = 'Amounts on this bill are too large (the limit is ₹99,999 crore).';

            throw new HttpError(400, $message, ['lines' => $message]);
        }
    }

    /**
     * Rounds to paise, an exact half going up (39,547.645 → 39,547.65). The value is first written with 6 decimals,
     * which removes binary noise (…644999999). Line amounts don't depend on it (see calculateLine()): above about
     * ₹100 crore a float can't hold all the decimals of quantity × rate, so those are worked out in whole numbers.
     * Same as round2() in frontend core/gst/gst.ts, so the preview matches what is saved.
     */
    public static function round2(float $value): float
    {
        return floor((float) (number_format($value, 6, '.', '') . 'e2') + 0.5) / 100;
    }

    /**
     * Line discount in rupees: discountType 'percent' (of quantity × rate) or 'amount' (rupees off the line),
     * never more than the line's amount. Lines without a discount (purchases, older invoices) get 0.
     *
     * @param array<string, mixed> $line
     */
    public static function lineDiscount(array $line, float $gross): float
    {
        $value = (float) ($line['discountValue'] ?? 0);
        if ($value <= 0 || $gross <= 0) {
            return 0.0;
        }
        $discount = ($line['discountType'] ?? 'percent') === 'amount' ? self::round2($value) : self::round2($gross * $value / 100);

        return min($discount, $gross);
    }

    /**
     * Tax for one line, on its amount after discount (quantity × rate − discount). Intra-state GST is split into
     * CGST + SGST; SGST takes the remainder so the two halves always add up to the line's tax exactly. Under
     * reverse charge no GST is added: the taxable amount is the final amount.
     *
     * @param array{quantity: float, unitPrice: float, gstRate: float, discountType?: string, discountValue?: float} $line
     *
     * @return array{discountAmount: float, taxableAmount: float, cgst: float, sgst: float, igst: float, totalTax: float, lineTotal: float}
     */
    public static function calculateLine(array $line, bool $isInterState, bool $reverseCharge = false): array
    {
        $exact = self::calculateLineInPaise($line, $isInterState, $reverseCharge);
        if ($exact !== null) {
            return $exact;
        }
        $gross          = self::round2($line['quantity'] * $line['unitPrice']);
        $discountAmount = self::lineDiscount($line, $gross);
        $taxableAmount  = self::round2($gross - $discountAmount);
        $totalTax      = $reverseCharge ? 0.0 : self::round2(($taxableAmount * $line['gstRate']) / 100);
        $cgst          = $isInterState ? 0.0 : self::round2($totalTax / 2);
        $sgst          = $isInterState ? 0.0 : self::round2($totalTax - $cgst);
        $igst          = $isInterState ? $totalTax : 0.0;

        return [
            'discountAmount' => $discountAmount,
            'taxableAmount' => $taxableAmount,
            'cgst'          => $cgst,
            'sgst'          => $sgst,
            'igst'          => $igst,
            'totalTax'      => $totalTax,
            'lineTotal'     => self::round2($taxableAmount + $totalTax),
        ];
    }

    /**
     * calculateLine() in whole numbers: quantity in thousandths, rates and percentages in hundredths, amounts in
     * paise, each step rounded half up like round2(). Exact at any allowed size (floats lose the last decimals of
     * quantity × rate above about ₹100 crore). Null for values it can't hold exactly (negative, more decimals than
     * allowed, or far beyond the largest allowed bill), which then go through the float maths and its checks.
     *
     * @param array<string, mixed> $line
     *
     * @return array{discountAmount: float, taxableAmount: float, cgst: float, sgst: float, igst: float, totalTax: float, lineTotal: float}|null
     */
    private static function calculateLineInPaise(array $line, bool $isInterState, bool $reverseCharge): ?array
    {
        $scaled = static function (mixed $value, int $scale): ?int {
            $n = (float) $value * $scale;
            $i = round($n);

            return $n >= 0 && $n < 1e15 && abs($n - $i) < 1e-6 * max(1.0, abs($n)) ? (int) $i : null;
        };
        $quantity = $scaled($line['quantity'], 1000);
        $price    = $scaled($line['unitPrice'], 100);
        $rate     = $scaled($line['gstRate'], 100);
        $value    = $scaled($line['discountValue'] ?? 0, 100);
        if ($quantity === null || $price === null || $rate === null || $value === null
            || ($price > 0 && $quantity > intdiv(PHP_INT_MAX - 500, $price))) {
            return null;
        }
        $gross = intdiv($quantity * $price + 500, 1000);
        if ($gross > 1e16) {
            return null;
        }
        $discount = 0;
        if ($value > 0 && $gross > 0) {
            $discount = min($gross, ($line['discountType'] ?? 'percent') === 'amount' ? $value : intdiv($gross * $value + 5000, 10000));
        }
        $taxable = $gross - $discount;
        $tax     = $reverseCharge ? 0 : intdiv($taxable * $rate + 5000, 10000);
        $cgst    = $isInterState ? 0 : intdiv($tax + 1, 2);
        $sgst    = $isInterState ? 0 : $tax - $cgst;

        return [
            'discountAmount' => (float) $discount / 100,
            'taxableAmount'  => (float) $taxable / 100,
            'cgst'           => (float) $cgst / 100,
            'sgst'           => (float) $sgst / 100,
            'igst'           => $isInterState ? (float) $tax / 100 : 0.0,
            'totalTax'       => (float) $tax / 100,
            'lineTotal'      => (float) ($taxable + $tax) / 100,
        ];
    }

    /**
     * GST is calculated whenever our business has a GSTIN, whether or not the party (customer on a sale,
     * vendor on a purchase) has one. Without our GSTIN the document carries no GST at all (rate 0, no CGST/SGST/IGST).
     */
    public static function applies(?string $ourGstin): bool
    {
        return trim((string) $ourGstin) !== '';
    }

    /**
     * Lines with GST worked out; with $gstApplies false every line's GST rate is set to 0 (see applies()).
     *
     * @param list<array<string, mixed>> $lines
     *
     * @return list<array<string, mixed>>
     */
    public static function calculateLines(array $lines, bool $isInterState, bool $reverseCharge = false, bool $gstApplies = true): array
    {
        // calculateLine gives CGST the odd paisa of a line's tax; every other such line gives it to SGST instead,
        // so the CGST and SGST totals of a bill never drift apart by more than a paisa.
        $odd = 0;

        return array_map(static function (array $line) use ($isInterState, $reverseCharge, $gstApplies, &$odd): array {
            if (! $gstApplies) {
                $line['gstRate'] = 0.0;
            }
            $amounts = self::calculateLine($line, $isInterState, $reverseCharge);
            if ($amounts['cgst'] !== $amounts['sgst'] && $odd++ % 2 === 1) {
                [$amounts['cgst'], $amounts['sgst']] = [$amounts['sgst'], $amounts['cgst']];
            }

            return [...$line, ...$amounts];
        }, $lines);
    }

    /**
     * @param list<array<string, mixed>> $lines
     *
     * @return array{isInterState: bool, lines: list<array<string, mixed>>, totals: array<string, float>}
     */
    public static function calculateInvoice(array $lines, string $sellerStateCode, string $placeOfSupplyCode, bool $reverseCharge = false, bool $gstApplies = true): array
    {
        $isInterState = $placeOfSupplyCode !== $sellerStateCode;
        $calculated   = self::calculateLines($lines, $isInterState, $reverseCharge, $gstApplies);
        $sum          = static fn (string $key): float => self::round2(array_reduce($calculated, static fn (float $total, array $line): float => $total + $line[$key], 0.0));

        $totals = [
            'totalDiscount' => $sum('discountAmount'),
            'subTotal'  => $sum('taxableAmount'),
            'totalCgst' => $sum('cgst'),
            'totalSgst' => $sum('sgst'),
            'totalIgst' => $sum('igst'),
            'totalTax'  => $sum('totalTax'),
        ];
        $totals['grandTotal'] = self::round2($totals['subTotal'] + $totals['totalTax']);

        return ['isInterState' => $isInterState, 'lines' => $calculated, 'totals' => $totals];
    }
}
