<?php

namespace App\Models;

use App\Exceptions\HttpError;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/**
 * Money received from a customer, on account (port of modules/receipts/receipts.js).
 */
class ReceiptModel extends Model
{
    protected $table         = 'receipts';
    protected $returnType    = 'array';
    protected $allowedFields = ['company_id', 'client_id', 'receipt_number', 'receipt_date', 'mode', 'bank_account_id', 'amount', 'reference'];

    public const MODES = ['cash', 'bank'];

    /**
     * This company's receipts, with the customer's name.
     */
    public function withClient(int $companyId): BaseBuilder
    {
        return $this->db->table('receipts')
            ->select('receipts.*, clients.name AS client_name, bank.bank_name, bank.account_no, inv.invoice_number AS linked_invoice_number')
            ->join('clients', 'clients.id = receipts.client_id')
            ->join('company_bank_accounts bank', 'bank.id = receipts.bank_account_id', 'left')
            ->join('invoices inv', 'inv.id = receipts.invoice_id', 'left')
            ->where('receipts.company_id', $companyId);
    }

    /**
     * Next plain number (1, 2, 3...) for this company's receipts: one more than the highest numeric one.
     */
    public function nextReceiptNumber(int $companyId): string
    {
        $row = $this->db->table('receipts')
            ->select('MAX(CAST(receipt_number AS DECIMAL(65,0))) AS highest', false)
            ->where('company_id', $companyId)
            ->where("receipt_number REGEXP '^[0-9]+$'", null, false)
            ->get()->getRowArray();

        return number_format((float) ($row['highest'] ?? 0) + 1, 0, '', '');
    }

    /**
     * @return array<string, mixed>
     */
    public function findOwned(int $companyId, int $id): array
    {
        $row = $this->withClient($companyId)->where('receipts.id', $id)->get()->getRowArray();
        if (! $row) {
            throw new HttpError(404, 'Receipt not found.');
        }

        return $row;
    }

    /**
     * @param array{from?: string, to?: string, clientId?: int, mode?: string} $query
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(int $companyId, array $query): array
    {
        $builder = $this->withClient($companyId)->orderBy('receipt_date', 'desc')->orderBy('receipts.id', 'desc');
        if (isset($query['from'])) {
            $builder->where('receipt_date >=', $query['from']);
        }
        if (isset($query['to'])) {
            $builder->where('receipt_date <=', $query['to']);
        }
        if (isset($query['clientId'])) {
            $builder->where('receipts.client_id', $query['clientId']);
        }
        if (isset($query['mode'])) {
            $builder->where('mode', $query['mode']);
        }

        return array_map(self::toDto(...), $builder->get()->getResultArray());
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function toDto(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'clientId'      => (int) $row['client_id'],
            'clientName'    => $row['client_name'],
            'receiptNumber' => $row['receipt_number'],
            'receiptDate'   => $row['receipt_date'],
            // When it was saved (ISO timestamp); the date above has no time.
            'createdAt'     => iso_timestamp($row['created_at'] ?? null),
            'mode'          => $row['mode'],
            'bankAccountId' => $row['bank_account_id'] === null ? null : (int) $row['bank_account_id'],
            'bankAccount'   => self::bankAccountDto($row),
            'amount'        => (float) $row['amount'],
            'reference'     => $row['reference'],
            // Set when the receipt was made by a cash / bank sale: it changes with that invoice, not on its own.
            'invoiceId'     => isset($row['invoice_id']) ? (int) $row['invoice_id'] : null,
            'invoiceNumber' => $row['linked_invoice_number'] ?? null,
        ];
    }

    /**
     * The bank account a receipt went into, from the joined bank_name / account_no columns.
     *
     * @param array<string, mixed> $row
     *
     * @return array{bankName: ?string, accountNo: ?string}|null
     */
    public static function bankAccountDto(array $row): ?array
    {
        return $row['bank_account_id'] === null ? null : ['bankName' => $row['bank_name'], 'accountNo' => $row['account_no']];
    }

    /**
     * Validated API fields → columns.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public static function toRow(array $body, int $clientId): array
    {
        return [
            'client_id'      => $clientId,
            'receipt_number' => $body['receiptNumber'],
            'receipt_date'   => $body['receiptDate'],
            'mode'           => $body['mode'],
            'bank_account_id' => $body['bankAccountId'],
            'amount'         => $body['amount'],
            'reference'      => $body['reference'],
        ];
    }
}
