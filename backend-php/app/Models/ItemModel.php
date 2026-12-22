<?php

namespace App\Models;

use App\Exceptions\HttpError;
use CodeIgniter\Model;

/**
 * Saved products / services used to fill invoice lines.
 */
class ItemModel extends Model
{
    protected $table         = 'items';
    protected $returnType    = 'array';
    protected $allowedFields = ['company_id', 'name', 'hsn_sac', 'unit', 'unit_price', 'gst_rate', 'opening_stock'];

    /**
     * Only ever returns an item that belongs to the given company.
     *
     * @return array<string, mixed>
     */
    /**
     * Lines of a sale / purchase that use a saved product are in that product's unit: stock is kept in it and never
     * converted (2 BAG of a product kept in KGS would take 2 KGS off). A line without a unit takes the product's.
     * A product saved without a unit is kept in the first unit it was sold or bought in (see unitInUse()).
     *
     * @param list<array<string, mixed>> $lines
     * @param array{0: string, 1: string, 2: int}|null $document the document being edited (lines table, its key
     *                                                          column, id): its old lines don't count
     *
     * @return list<array<string, mixed>>
     */
    public function withItemUnits(int $companyId, array $lines, ?array $document = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $l): ?int => isset($l['itemId']) ? (int) $l['itemId'] : null, $lines))));
        if ($ids === []) {
            return $lines;
        }
        $units = array_column($this->db->table('items')->select('id, unit')->where('company_id', $companyId)->whereIn('id', $ids)->get()->getResultArray(), 'unit', 'id');
        foreach ($units as $id => $unit) {
            $units[$id] = $unit ?? $this->unitInUse((int) $id, $document);
        }
        $errors = [];
        foreach ($lines as $i => $line) {
            if (! isset($line['itemId']) || ! array_key_exists((int) $line['itemId'], $units)) {
                continue;
            }
            $unit = $units[(int) $line['itemId']];
            if ($unit === null) {
                // Not used with a unit yet: the first line's unit becomes it, for the rest of this document too.
                $units[(int) $line['itemId']] = $line['unit'] ?? null;

                continue;
            }
            if (($line['unit'] ?? null) === null) {
                $lines[$i]['unit'] = $unit;
            } elseif ($line['unit'] !== $unit) {
                $errors["lines.{$i}.unit"] = "This product's stock is kept in {$unit}: use {$unit}.";
            }
        }
        if ($errors !== []) {
            throw new HttpError(400, 'Please fix the highlighted fields.', $errors);
        }

        return $lines;
    }

    /**
     * The unit a product's sales / purchases are in (the oldest line that has one), or null.
     *
     * @param array{0: string, 1: string, 2: int}|null $except lines of this document don't count
     */
    public function unitInUse(int $itemId, ?array $except = null): ?string
    {
        foreach (['invoice_items' => 'invoice_id', 'purchase_items' => 'purchase_id'] as $table => $key) {
            $query = $this->db->table($table)->select('unit')->where('item_id', $itemId)->where('unit IS NOT NULL', null, false);
            if ($except !== null && $except[0] === $table) {
                $query->where("{$key} !=", $except[2]);
            }
            $unit = $query->orderBy('id')->limit(1)->get()->getRow()?->unit;
            if ($unit !== null) {
                return $unit;
            }
        }

        return null;
    }

    public function findOwned(int $companyId, int $id): array
    {
        $row = $this->where('company_id', $companyId)->find($id);
        if (! $row) {
            throw new HttpError(404, 'Product/service not found.');
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFor(int $companyId): array
    {
        // Same rules as stockLedger(): purchases add stock, sales on issued (non-draft) invoices take it away.
        $rows = $this->select('items.*')
            ->select('COALESCE((SELECT SUM(l.quantity) FROM purchase_items l JOIN purchases p ON p.id = l.purchase_id
                WHERE l.item_id = items.id AND p.company_id = items.company_id), 0) AS stock_in', false)
            ->select("COALESCE((SELECT SUM(l.quantity) FROM invoice_items l JOIN invoices i ON i.id = l.invoice_id
                WHERE l.item_id = items.id AND i.company_id = items.company_id AND i.status <> 'draft'), 0) AS stock_out", false)
            ->where('company_id', $companyId)->orderBy('name')->findAll();

        return array_map(static function (array $row): array {
            $in  = round((float) $row['stock_in'], 3);
            $out = round((float) $row['stock_out'], 3);

            return [
                ...self::toDto($row),
                'stockIn'      => $in,
                'stockOut'     => $out,
                'closingStock' => round((float) $row['opening_stock'] + $in - $out, 3),
            ];
        }, $rows);
    }

    /**
     * @param array<string, mixed> $item an items row
     *
     * @return array<string, mixed>
     */
    public function stockLedger(array $item): array
    {
        $companyId = (int) $item['company_id'];
        $purchases = $this->db->table('purchase_items l')
            ->select('p.id, p.purchase_number AS number, p.purchase_date AS date, p.vendor_name AS party, p.created_at, l.id AS line_id, l.quantity, l.unit, l.unit_price')
            ->join('purchases p', 'p.id = l.purchase_id')
            ->where('l.item_id', $item['id'])
            ->where('p.company_id', $companyId)
            ->get()->getResultArray();
        $sales = $this->db->table('invoice_items l')
            ->select('i.id, i.invoice_number AS number, i.invoice_date AS date, i.client_name AS party, i.created_at, l.id AS line_id, l.quantity, l.unit, l.unit_price')
            ->join('invoices i', 'i.id = l.invoice_id')
            ->where('l.item_id', $item['id'])
            ->where('i.company_id', $companyId)
            ->where('i.status !=', 'draft')
            ->get()->getResultArray();

        $entry = static fn (string $type): \Closure => static fn (array $r): array => [
            'type'      => $type,
            'id'        => (int) $r['id'],
            'lineId'    => (int) $r['line_id'],
            'date'      => $r['date'],
            // When the purchase/invoice was saved (the date above has no time).
            'createdAt' => iso_timestamp($r['created_at']),
            'number'    => $r['number'],
            'party'     => $r['party'],
            'unit'      => $r['unit'],
            'rate'      => (float) $r['unit_price'],
            'quantityIn'  => $type === 'purchase' ? (float) $r['quantity'] : 0.0,
            'quantityOut' => $type === 'sale' ? (float) $r['quantity'] : 0.0,
        ];
        $entries = [...array_map($entry('purchase'), $purchases), ...array_map($entry('sale'), $sales)];
        // By date; on the same day purchases come before sales, then in the order they were entered.
        usort($entries, static fn (array $a, array $b): int => strcmp($a['date'], $b['date'])
            ?: (($a['type'] === 'purchase' ? 0 : 1) - ($b['type'] === 'purchase' ? 0 : 1))
            ?: $a['lineId'] - $b['lineId']);

        $round   = static fn (float $n): float => round($n, 3);
        $opening = (float) $item['opening_stock'];
        $balance = $opening;
        foreach ($entries as &$e) {
            $balance      = $round($balance + $e['quantityIn'] - $e['quantityOut']);
            $e['balance'] = $balance;
            unset($e['lineId']);
        }
        unset($e);

        return [
            'item'         => self::toDto($item),
            'openingStock' => $opening,
            'entries'      => $entries,
            'totals'       => [
                'purchased'    => $round(array_sum(array_column($entries, 'quantityIn'))),
                'sold'         => $round(array_sum(array_column($entries, 'quantityOut'))),
                'closingStock' => $balance,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function toDto(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'name'      => $row['name'],
            'hsnSac'    => $row['hsn_sac'],
            'unit'      => $row['unit'],
            'unitPrice' => (float) $row['unit_price'],
            'gstRate'   => (float) $row['gst_rate'],
            'openingStock' => (float) $row['opening_stock'],
        ];
    }

    /**
     * Validated API fields → columns.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public static function toRow(array $body): array
    {
        return [
            'name'       => $body['name'],
            'hsn_sac'    => $body['hsnSac'],
            'unit'       => $body['unit'],
            'unit_price' => $body['unitPrice'],
            'gst_rate'   => $body['gstRate'],
            'opening_stock' => $body['openingStock'],
        ];
    }
}
