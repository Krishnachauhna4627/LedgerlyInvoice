<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Models\ItemModel;

/**
 * /api/items — port of modules/items/items.js.
 */
class Items extends BaseController
{
    private const CLEANERS = [
        'name'      => ['trim'],
        'hsnSac'    => ['no_spaces_dashes', 'empty_to_null'],
        'unit'      => ['empty_to_null'],
        'unitPrice' => ['number'],
        'gstRate'   => ['number'],
        'openingStock' => ['number', 'default:0'],
    ];

    private ItemModel $items;

    public function __construct()
    {
        $this->items = model(ItemModel::class);
    }

    public function index()
    {
        return $this->json($this->items->listFor($this->companyId()));
    }

    /**
     * Stock ledger: opening stock, then purchases (in) and sales on issued invoices (out), by date,
     * with a running balance. Drafts are left out, like the customer ledger.
     */
    public function ledger(string $id)
    {
        $item = $this->items->findOwned($this->companyId(), $this->id($id));

        return $this->json($this->items->stockLedger($item));
    }

    public function create()
    {
        $id = $this->items->insert([...ItemModel::toRow($this->validated('item', self::CLEANERS)), 'company_id' => $this->companyId()]);

        return $this->json(ItemModel::toDto($this->items->findOwned($this->companyId(), (int) $id)), 201);
    }

    public function update(string $id)
    {
        $row      = $this->items->findOwned($this->companyId(), $this->id($id));
        $cleaners = self::CLEANERS;
        // Leaving out the opening stock keeps it (it used to reset it to 0).
        $cleaners['openingStock'][1] = 'default:' . json_encode((float) $row['opening_stock']);
        $data = ItemModel::toRow($this->validated('item', $cleaners));
        // Stock is kept in one unit and never converted: once sold or bought, the unit stays.
        $inUse = $this->items->unitInUse((int) $row['id']);
        if ($inUse !== null && $data['unit'] !== $inUse) {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['unit' => "This product is sold / bought in {$inUse}, so its unit stays {$inUse}."]);
        }
        $this->items->update($row['id'], $data);

        return $this->json(ItemModel::toDto($this->items->findOwned($this->companyId(), (int) $row['id'])));
    }

    public function delete(string $id)
    {
        $row = $this->items->findOwned($this->companyId(), $this->id($id));
        // Its sales and purchases would drop out of its stock ledger (the lines keep their text, but lose the link).
        $db = db_connect();
        if ($db->table('invoice_items')->where('item_id', $row['id'])->countAllResults() > 0) {
            throw new HttpError(409, 'This product/service is on sale invoices. Delete those invoices first.');
        }
        if ($db->table('purchase_items')->where('item_id', $row['id'])->countAllResults() > 0) {
            throw new HttpError(409, 'This product/service is on purchases. Delete those purchases first.');
        }
        $this->items->delete($row['id']);

        return $this->noContent();
    }
}
