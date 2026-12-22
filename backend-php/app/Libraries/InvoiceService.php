<?php

namespace App\Libraries;

use App\Exceptions\HttpError;
use App\Models\BankAccountModel;
use App\Models\ClientModel;
use App\Models\CompanyModel;
use App\Models\InvoiceModel;
use App\Models\ItemModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\RawSql;

/**
 * Port of backend/src/modules/invoices/invoices.service.js.
 */
class InvoiceService
{
    private const SORTS = [
        'date_desc'   => [['invoice_date', 'desc'], ['invoices.id', 'desc']],
        'date_asc'    => [['invoice_date', 'asc'], ['invoices.id', 'asc']],
        'amount_desc' => [['grand_total', 'desc']],
        'amount_asc'  => [['grand_total', 'asc']],
        'number_asc'  => [['invoice_number', 'asc']],
        'number_desc' => [['invoice_number', 'desc']],
        // Overdue, then unpaid, paid and drafts; newest first within each.
        'status' => [['invoice_date', 'desc'], ['invoices.id', 'desc']],
    ];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * @param array{search?: string, from?: string, to?: string, status?: string, sort: string, limit?: int, lines?: bool} $query lines: also add each invoice's lines
     *
     * @return list<array<string, mixed>>
     */
    public function listInvoices(int $companyId, array $query): array
    {
        $builder = $this->db->table('invoices')
            ->select('invoices.*')
            ->select(InvoiceModel::itemCountColumn(), false)
            ->where('company_id', $companyId);

        if (($query['search'] ?? '') !== '') {
            // Searched as typed: % and _ are not wildcards. CodeIgniter adds ESCAPE '!' to the query but leaves the
            // bound value as it is, so escape them (and the escape character) here.
            $esc  = $this->db->likeEscapeChar;
            $term = str_replace([$esc, '%', '_'], [$esc . $esc, $esc . '%', $esc . '_'], $query['search']);
            $builder->groupStart()
                ->like('invoice_number', $term)
                ->orLike('client_name', $term)
                ->orLike('client_gstin', $term)
                ->groupEnd();
        }
        if (isset($query['from'])) {
            $builder->where('invoice_date >=', $query['from']);
        }
        if (isset($query['to'])) {
            $builder->where('invoice_date <=', $query['to']);
        }
        if (isset($query['status'])) {
            InvoiceModel::whereDisplayStatus($builder, $query['status']);
        }
        if ($query['sort'] === 'status') {
            $today = $this->db->escape(today());
            $builder->orderBy("CASE
                WHEN invoices.status = 'unpaid' AND due_date IS NOT NULL AND due_date < {$today} THEN 1
                WHEN invoices.status = 'unpaid' THEN 2
                WHEN invoices.status = 'paid' THEN 3
                ELSE 4
              END", '', false);
        }
        foreach (self::SORTS[$query['sort']] as [$column, $direction]) {
            $builder->orderBy($column, $direction);
        }
        if (isset($query['limit'])) {
            $builder->limit($query['limit']);
        }

        $invoices = array_map(InvoiceModel::toListDto(...), (new LedgerService())->withAmountDue($builder->get()->getResultArray()));

        return ($query['lines'] ?? false) ? $this->withListLines($invoices) : $invoices;
    }

    /**
     * Adds each invoice's lines (what was sold, HSN, quantity, taxable value and GST split) for the invoices list.
     *
     * @param list<array<string, mixed>> $invoices list DTOs
     *
     * @return list<array<string, mixed>>
     */
    private function withListLines(array $invoices): array
    {
        $byInvoice = [];
        if ($invoices !== []) {
            $lines = $this->db->table('invoice_items')
                ->select('invoice_id, description, hsn_sac, quantity, unit, gst_rate, taxable_amount, cgst, sgst, igst, line_total')
                ->whereIn('invoice_id', array_column($invoices, 'id'))
                ->orderBy('invoice_id')->orderBy('position')
                ->get()->getResultArray();
            foreach ($lines as $l) {
                $byInvoice[(int) $l['invoice_id']][] = [
                    'description'   => $l['description'],
                    'hsnSac'        => $l['hsn_sac'],
                    'quantity'      => (float) $l['quantity'],
                    'unit'          => $l['unit'],
                    'gstRate'       => (float) $l['gst_rate'],
                    'taxableAmount' => (float) $l['taxable_amount'],
                    'cgst'          => (float) $l['cgst'],
                    'sgst'          => (float) $l['sgst'],
                    'igst'          => (float) $l['igst'],
                    'lineTotal'     => (float) $l['line_total'],
                ];
            }
        }

        return array_map(static fn (array $inv): array => [...$inv, 'lines' => $byInvoice[$inv['id']] ?? []], $invoices);
    }

    /**
     * @return array<string, mixed>
     */
    public function getInvoice(int $companyId, int $id): array
    {
        $row     = (new LedgerService())->withAmountDue([$this->findInvoiceRow($companyId, $id)])[0];
        $lines   = $this->db->table('invoice_items')->where('invoice_id', $id)->orderBy('position')->get()->getResultArray();
        $company = $this->db->table('companies')->select('signature')->where('id', $companyId)->get()->getRowArray();

        return InvoiceModel::toDetailDto([...$row, 'signature' => $company['signature'] ?? null], $lines);
    }

    /**
     * Admin only: any company's invoice.
     *
     * @return array<string, mixed>
     */
    public function getAnyInvoice(int $id): array
    {
        $row = $this->db->table('invoices')->select('company_id')->where('id', $id)->get()->getRowArray();
        if (! $row) {
            throw new HttpError(404, 'Invoice not found.');
        }

        return $this->getInvoice((int) $row['company_id'], $id);
    }

    public function count(int $companyId): int
    {
        return $this->db->table('invoices')->where('company_id', $companyId)->countAllResults();
    }

    /**
     * Next plain number (1, 2, 3...) for this company. Older "INV-<year>-0001" numbers still count
     * towards the sequence so numbering carries on from them. Worked out in SQL, so it stays fast with many invoices.
     */
    public function nextInvoiceNumber(int $companyId): string
    {
        // utf8mb4_bin: match case-sensitively like /^(?:INV-\d{4}-)?(\d+)$/ (the column collation is case-insensitive).
        return DocumentNumbers::next('invoices', 'invoice_number', $companyId,
            "CAST(SUBSTRING_INDEX(invoice_number, '-', -1) AS DECIMAL(65,0))",
            "invoice_number COLLATE utf8mb4_bin REGEXP '^(INV-[0-9]{4}-)?[0-9]+$'");
    }

    /**
     * @param array<string, mixed> $input validated invoice body
     *
     * @return array<string, mixed>
     */
    public function createInvoice(int $companyId, array $input): array
    {
        [$invoice, $lineRows] = $this->buildInvoice($companyId, $input);

        try {
            $this->db->transException(true)->transStart();
            LedgerService::lockCompany($companyId);
            $this->db->table('invoices')->insert([...$invoice, 'paid_at' => $input['status'] === 'paid' ? new RawSql('CURRENT_TIMESTAMP') : null]);
            $id = (int) $this->db->insertID();
            $this->insertLines($id, $lineRows);
            (new PaidOnSave())->syncInvoiceReceipt($companyId, $id);
            // Receipts decide paid / unpaid (oldest invoices first).
            (new LedgerService())->settleInvoices((int) $invoice['client_id']);
            $this->refuseUnbackedPaid($id, $input['status']);
            $this->db->transComplete();
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        } catch (HttpError $e) {
            $this->db->transRollback();
            $this->db->resetTransStatus();

            throw $e;
        }

        return $this->getInvoice($companyId, $id);
    }

    /**
     * @param array<string, mixed> $input validated invoice body
     *
     * @return array<string, mixed>
     */
    public function updateInvoice(int $companyId, int $id, array $input): array
    {
        $existing             = $this->findInvoiceRow($companyId, $id);
        [$invoice, $lineRows] = $this->buildInvoice($companyId, $input, $id);
        $paidAt               = $input['status'] !== 'paid' ? null : ($existing['paid_at'] ?? new RawSql('CURRENT_TIMESTAMP'));

        try {
            $this->db->transException(true)->transStart();
            LedgerService::lockCompany($companyId);
            $this->db->table('invoices')->where('id', $id)->update([...$invoice, 'paid_at' => $paidAt]);
            $this->db->table('invoice_items')->where('invoice_id', $id)->delete();
            $this->insertLines($id, $lineRows);
            (new PaidOnSave())->syncInvoiceReceipt($companyId, $id);
            $ledger = new LedgerService();
            $ledger->settleInvoices((int) $invoice['client_id']);
            if ((int) $existing['client_id'] !== (int) $invoice['client_id']) {
                $ledger->settleInvoices($existing['client_id'] === null ? null : (int) $existing['client_id']);
            }
            $this->refuseUnbackedPaid($id, $input['status']);
            $this->db->transComplete();
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        } catch (HttpError $e) {
            $this->db->transRollback();
            $this->db->resetTransStatus();

            throw $e;
        }

        return $this->getInvoice($companyId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Draft ↔ issued by hand. Paid / unpaid always follows the receipts (LedgerService::settleInvoices), so a status
     * the money doesn't support is refused (409) instead of being saved: "paid" with nothing received, or "unpaid"
     * on an invoice its receipts cover. Asking for "unpaid" on a draft just issues it, however it then settles.
     */
    public function setInvoiceStatus(int $companyId, int $id, string $status): array
    {
        $existing = $this->findInvoiceRow($companyId, $id);
        $clientId = $existing['client_id'] === null ? null : (int) $existing['client_id'];
        // A bank sale drafted before the company had bank accounts gets its receipt now: it must say which account.
        if ($status !== 'draft' && $existing['payment_mode'] === 'bank' && $existing['payment_bank_account_id'] === null
            && $this->db->table('company_bank_accounts')->where('company_id', $companyId)->countAllResults() > 0) {
            throw new HttpError(409, 'Choose the bank account for this bank sale first: edit the invoice and pick one.');
        }

        try {
            $this->db->transException(true)->transStart();
            LedgerService::lockCompany($companyId);
            $this->db->table('invoices')->where('id', $id)->update([
                'status'  => $status,
                'paid_at' => $status === 'paid' ? ($existing['paid_at'] ?? new RawSql('CURRENT_TIMESTAMP')) : null,
            ]);
            // A cash / bank sale issued from a draft gets its receipt now (and loses it if put back to draft).
            (new PaidOnSave())->syncInvoiceReceipt($companyId, $id);
            (new LedgerService())->settleInvoices($clientId);
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        }

        $settled = $this->db->table('invoices')->select('status')->where('id', $id)->get()->getRow()->status;
        $issuing = $existing['status'] === 'draft' && $status === 'unpaid';
        if ($clientId !== null && $settled !== $status && ! $issuing) {
            $this->db->transRollback();
            $this->db->resetTransStatus();

            throw match (true) {
                $status === 'paid' => new HttpError(409, 'No receipt covers this invoice yet. Record a receipt to mark it paid.'),
                // Nothing to pay: always paid (LedgerService::settleInvoices).
                (float) $existing['grand_total'] <= 0 => new HttpError(409, 'This invoice totals ₹0, so it is always paid.'),
                // Its receipt was made by the sale itself and can't be deleted on its own.
                in_array($existing['payment_mode'], ['cash', 'bank'], true)
                    => new HttpError(409, 'This is a cash / bank sale, so it stays paid. Edit the invoice and set its payment to Credit to mark it unpaid.'),
                default => new HttpError(409, 'Receipts cover this invoice, so it stays paid. Change or delete the receipt first.'),
            };
        }
        $this->db->transComplete();

        return $this->getInvoice($companyId, $id);
    }

    public function deleteInvoice(int $companyId, int $id): void
    {
        $existing = $this->findInvoiceRow($companyId, $id);
        $this->db->transException(true)->transStart();
        LedgerService::lockCompany($companyId);
        $this->db->table('invoices')->where('id', $id)->delete();
        (new LedgerService())->settleInvoices($existing['client_id'] === null ? null : (int) $existing['client_id']);
        $this->db->transComplete();
    }

    /**
     * Paid / unpaid follows the receipts. "paid" sent with an invoice that no receipt covers is refused, the same as
     * PATCH …/status does, instead of being quietly saved as unpaid.
     */
    private function refuseUnbackedPaid(int $id, string $status): void
    {
        if ($status !== 'paid') {
            return;
        }
        if ($this->db->table('invoices')->select('status')->where('id', $id)->get()->getRow()->status !== 'paid') {
            throw new HttpError(409, 'No receipt covers this invoice yet. Save it as unpaid, then record a receipt to mark it paid.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findInvoiceRow(int $companyId, int $id): array
    {
        $row = $this->db->table('invoices')->where(['id' => $id, 'company_id' => $companyId])->get()->getRowArray();
        if (! $row) {
            throw new HttpError(404, 'Invoice not found.');
        }

        return $row;
    }

    /**
     * Builds the full invoice row (snapshots + server-calculated totals) and its line rows.
     *
     * @param array<string, mixed> $input
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function buildInvoice(int $companyId, array $input, ?int $invoiceId = null): array
    {
        $seller = model(CompanyModel::class)->getRow($companyId);
        if (! $seller['state_code']) {
            throw new HttpError(
                400,
                'Please complete your Business Details, including the state, before saving an invoice.',
            );
        }

        try {
            $client = model(ClientModel::class)->findOwned($companyId, (int) $input['clientId']);
        } catch (HttpError) {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['clientId' => 'Choose a saved party.']);
        }
        if (($client['party_type'] ?? 'party') !== 'party') {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['clientId' => 'Choose a customer, not an expense or income head.']);
        }

        // Place of supply is always the party's state; it can't be chosen on the invoice.
        $placeOfSupplyCode = $client['state_code'];
        // No GST unless our business has a GSTIN (Gst::applies()).
        $calc              = Gst::calculateInvoice(
            model(ItemModel::class)->withItemUnits($companyId, $input['lines'], $invoiceId === null ? null : ['invoice_items', 'invoice_id', $invoiceId]),
            $seller['state_code'],
            $placeOfSupplyCode,
            (bool) $input['reverseCharge'],
            Gst::applies($seller['gstin']),
        );
        $totals            = $calc['totals'];
        Gst::assertAmountsFit($calc['lines'], $totals);

        $invoice = [
            'company_id'           => $companyId,
            'client_id'            => $client['id'],
            'invoice_number'       => $input['invoiceNumber'],
            'invoice_date'         => $input['invoiceDate'],
            'due_date'             => $input['dueDate'],
            'status'               => $input['status'],
            'payment_mode'            => $input['paymentMode'],
            'payment_bank_account_id' => $this->paymentBankAccountId($companyId, $input),
            'template'             => $input['template'],
            'reverse_charge'       => $input['reverseCharge'] ? 1 : 0,
            'place_of_supply_code' => $placeOfSupplyCode,
            'transport_details'    => $input['transportDetails'] ?? null,
            'is_inter_state'       => $calc['isInterState'] ? 1 : 0,
            'seller_name'          => $seller['name'],
            'seller_address'       => $seller['address'],
            'seller_state_code'    => $seller['state_code'],
            'seller_gstin'         => $seller['gstin'],
            'seller_phone'         => $seller['phone'],
            'seller_email'         => $seller['email'],
            'seller_bank_name'     => $seller['bank_name'],
            'seller_account_no'    => $seller['account_no'],
            'seller_ifsc'          => $seller['ifsc'],
            'seller_terms'         => $seller['terms'],
            'client_name'          => $client['name'],
            'client_address'       => $client['address'],
            'client_state_code'    => $client['state_code'],
            'client_gstin'         => $client['gstin'],
            'sub_total'            => $totals['subTotal'],
            'total_cgst'           => $totals['totalCgst'],
            'total_sgst'           => $totals['totalSgst'],
            'total_igst'           => $totals['totalIgst'],
            'total_tax'            => $totals['totalTax'],
            'grand_total'          => $totals['grandTotal'],
        ];

        // Only link lines to saved items that belong to this company.
        $itemIds      = array_values(array_unique(array_filter(array_column($calc['lines'], 'itemId'))));
        $ownedItemIds = $itemIds === [] ? [] : array_map('intval', array_column(
            $this->db->table('items')->select('id')->where('company_id', $companyId)->whereIn('id', $itemIds)->get()->getResultArray(),
            'id',
        ));

        $lineRows = [];
        foreach ($calc['lines'] as $index => $l) {
            $lineRows[] = [
                'item_id'        => in_array($l['itemId'], $ownedItemIds, false) ? (int) $l['itemId'] : null,
                'position'       => $index + 1,
                'description'    => $l['description'],
                'narration'      => $l['narration'],
                'hsn_sac'        => $l['hsnSac'],
                'quantity'       => $l['quantity'],
                'unit'           => $l['unit'],
                'unit_price'     => $l['unitPrice'],
                'discount_type'  => $l['discountType'],
                'discount_value' => $l['discountValue'],
                'discount_amount' => $l['discountAmount'],
                'gst_rate'       => $l['gstRate'],
                'taxable_amount' => $l['taxableAmount'],
                'cgst'           => $l['cgst'],
                'sgst'           => $l['sgst'],
                'igst'           => $l['igst'],
                'total_tax'      => $l['totalTax'],
                'line_total'     => $l['lineTotal'],
            ];
        }

        return [$invoice, $lineRows];
    }

    /**
     * The bank account a bank sale was paid into: one of this company's, or null (counts in the primary account).
     *
     * @param array<string, mixed> $input
     */
    private function paymentBankAccountId(int $companyId, array $input): ?int
    {
        return model(BankAccountModel::class)->resolveFor($companyId, $input['paymentMode'], $input['paymentBankAccountId'], 'paymentBankAccountId');
    }

    /**
     * @param list<array<string, mixed>> $lineRows
     */
    private function insertLines(int $invoiceId, array $lineRows): void
    {
        $this->db->table('invoice_items')->insertBatch(array_map(
            static fn (array $l): array => [...$l, 'invoice_id' => $invoiceId],
            $lineRows,
        ));
    }

    private static function duplicateNumberError(DatabaseException $e): \Throwable
    {
        if ($e->getCode() !== 1062) {
            return $e;
        }
        // Only the invoice's own unique key is about the number the user typed; another one (the receipt a cash /
        // bank sale creates) must not be blamed on it.
        if (str_contains($e->getMessage(), 'invoice_number')) {
            return new HttpError(409, 'This invoice number is already used.', [
                'invoiceNumber' => 'This invoice number is already used.',
            ]);
        }

        return new HttpError(409, "Couldn't save the receipt for this sale. Please try again.");
    }
}
