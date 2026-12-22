<?php

namespace App\Libraries;

use App\Models\ReceiptModel;
use App\Models\VendorPaymentModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Cash / bank sales and purchases: an invoice or purchase saved with payment mode 'cash' or 'bank' carries one
 * linked receipt (receipts.invoice_id) or vendor payment (vendor_payments.purchase_id) for its full amount, on
 * its date, into / out of the chosen account. 'credit' (pay later) has none. Call after every save; deleting the
 * invoice or purchase deletes the linked entry (ON DELETE CASCADE).
 *
 * Draft invoices aren't issued yet, so they get no receipt until they are.
 */
class PaidOnSave
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    public function syncInvoiceReceipt(int $companyId, int $invoiceId): void
    {
        $invoice = $this->db->table('invoices')
            ->select('id, client_id, invoice_number, invoice_date, status, payment_mode, payment_bank_account_id, grand_total')
            ->where(['id' => $invoiceId, 'company_id' => $companyId])
            ->get()->getRowArray();
        $receipt = $this->db->table('receipts')->select('id')->where('invoice_id', $invoiceId)->get()->getRowArray();

        $paid = $invoice !== null && $invoice['client_id'] !== null && $invoice['status'] !== 'draft'
            && in_array($invoice['payment_mode'], ['cash', 'bank'], true) && (float) $invoice['grand_total'] > 0;
        if (! $paid) {
            if ($receipt) {
                $this->db->table('receipts')->where('id', $receipt['id'])->delete();
            }

            return;
        }

        $row = [
            'client_id'       => (int) $invoice['client_id'],
            'receipt_date'    => $invoice['invoice_date'],
            'mode'            => $invoice['payment_mode'],
            'bank_account_id' => $invoice['payment_mode'] === 'bank' ? $invoice['payment_bank_account_id'] : null,
            'amount'          => $invoice['grand_total'],
            'reference'       => self::reference('Inv', $invoice['invoice_number']),
        ];
        if ($receipt) {
            $this->db->table('receipts')->where('id', $receipt['id'])->update($row);
        } else {
            $this->lockCompany($companyId);
            $this->db->table('receipts')->insert([
                ...$row,
                'company_id'     => $companyId,
                'invoice_id'     => $invoiceId,
                'receipt_number' => model(ReceiptModel::class)->nextReceiptNumber($companyId),
            ]);
        }
    }

    public function syncPurchasePayment(int $companyId, int $purchaseId): void
    {
        $purchase = $this->db->table('purchases')
            ->select('id, client_id, vendor_name, purchase_number, purchase_date, payment_mode, payment_bank_account_id, grand_total')
            ->where(['id' => $purchaseId, 'company_id' => $companyId])
            ->get()->getRowArray();
        $payment = $this->db->table('vendor_payments')->select('id')->where('purchase_id', $purchaseId)->get()->getRowArray();

        $paid = $purchase !== null && in_array($purchase['payment_mode'], ['cash', 'bank'], true) && (float) $purchase['grand_total'] > 0;
        if (! $paid) {
            if ($payment) {
                $this->db->table('vendor_payments')->where('id', $payment['id'])->delete();
            }

            return;
        }

        $row = [
            'client_id'       => $purchase['client_id'],
            'vendor_name'     => $purchase['vendor_name'],
            'payment_date'    => $purchase['purchase_date'],
            'mode'            => $purchase['payment_mode'],
            'bank_account_id' => $purchase['payment_mode'] === 'bank' ? $purchase['payment_bank_account_id'] : null,
            'amount'          => $purchase['grand_total'],
            'reference'       => self::reference('Bill', $purchase['purchase_number']),
        ];
        if ($payment) {
            $this->db->table('vendor_payments')->where('id', $payment['id'])->update($row);
        } else {
            $this->lockCompany($companyId);
            $this->db->table('vendor_payments')->insert([
                ...$row,
                'company_id'     => $companyId,
                'purchase_id'    => $purchaseId,
                'payment_number' => model(VendorPaymentModel::class)->nextPaymentNumber($companyId),
            ]);
        }
    }

    /**
     * Two sales (or purchases) of one company saved at the same moment would pick the same next number for their
     * automatic receipt (payment). Locking the company row until the transaction ends makes the second wait.
     * Callers run inside a transaction.
     */
    private function lockCompany(int $companyId): void
    {
        $this->db->query('SELECT id FROM companies WHERE id = ? FOR UPDATE', [$companyId]);
    }

    // "Inv 42" / "Bill A-17", cut to the narration column's 100 characters.
    private static function reference(string $prefix, string $number): string
    {
        return mb_substr("{$prefix} {$number}", 0, 100);
    }
}
