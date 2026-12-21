<?php

namespace App\Models;

use App\Exceptions\HttpError;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

/**
 * Contra entries between the business's own accounts: cash deposited into a bank ('deposit'), cash withdrawn
 * from a bank ('withdrawal') or money moved between two bank accounts ('transfer').
 */
class CashTransferModel extends Model
{
    protected $table         = 'cash_transfers';
    protected $returnType    = 'array';
    protected $allowedFields = [
        'company_id', 'transfer_number', 'transfer_date', 'from_mode', 'from_bank_account_id', 'to_mode',
        'to_bank_account_id', 'amount', 'reference',
    ];

    /**
     * This company's transfers, with both bank accounts' names and numbers.
     */
    private function withBanks(int $companyId): BaseBuilder
    {
        return $this->db->table('cash_transfers')
            ->select('cash_transfers.*, fb.bank_name AS from_bank_name, fb.account_no AS from_account_no, tb.bank_name AS to_bank_name, tb.account_no AS to_account_no')
            ->join('company_bank_accounts fb', 'fb.id = cash_transfers.from_bank_account_id', 'left')
            ->join('company_bank_accounts tb', 'tb.id = cash_transfers.to_bank_account_id', 'left')
            ->where('cash_transfers.company_id', $companyId);
    }

    /**
     * Next plain number (1, 2, 3...): one more than the highest numeric one.
     */
    public function nextTransferNumber(int $companyId): string
    {
        $row = $this->db->table('cash_transfers')
            ->select('MAX(CAST(transfer_number AS DECIMAL(65,0))) AS highest', false)
            ->where('company_id', $companyId)
            ->where("transfer_number REGEXP '^[0-9]+$'", null, false)
            ->get()->getRowArray();

        return number_format((float) ($row['highest'] ?? 0) + 1, 0, '', '');
    }

    /**
     * @return array<string, mixed> the API shape
     */
    public function findOwnedDto(int $companyId, int $id): array
    {
        $row = $this->withBanks($companyId)->where('cash_transfers.id', $id)->get()->getRowArray();
        if (! $row) {
            throw new HttpError(404, 'Entry not found.');
        }

        return self::toDto($row);
    }

    /**
     * @param array{from?: string, to?: string} $query
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(int $companyId, array $query): array
    {
        $builder = $this->withBanks($companyId)->orderBy('transfer_date', 'desc')->orderBy('cash_transfers.id', 'desc');
        if (isset($query['from'])) {
            $builder->where('transfer_date >=', $query['from']);
        }
        if (isset($query['to'])) {
            $builder->where('transfer_date <=', $query['to']);
        }

        return array_map(self::toDto(...), $builder->get()->getResultArray());
    }

    /**
     * 'deposit' (cash → bank), 'withdrawal' (bank → cash) or 'transfer' (bank → bank).
     */
    public static function kind(string $fromMode, string $toMode): string
    {
        return match (true) {
            $fromMode === 'cash' => 'deposit',
            $toMode === 'cash'   => 'withdrawal',
            default              => 'transfer',
        };
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function toDto(array $row): array
    {
        $bank = static fn (string $side): ?array => $row["{$side}_bank_account_id"] === null
            ? null
            : ['bankName' => $row["{$side}_bank_name"], 'accountNo' => $row["{$side}_account_no"]];

        return [
            'id'                => (int) $row['id'],
            'transferNumber'    => $row['transfer_number'],
            'transferDate'      => $row['transfer_date'],
            'createdAt'         => iso_timestamp($row['created_at'] ?? null),
            'kind'              => self::kind($row['from_mode'], $row['to_mode']),
            'fromMode'          => $row['from_mode'],
            'fromBankAccountId' => $row['from_bank_account_id'] === null ? null : (int) $row['from_bank_account_id'],
            'fromBankAccount'   => $bank('from'),
            'toMode'            => $row['to_mode'],
            'toBankAccountId'   => $row['to_bank_account_id'] === null ? null : (int) $row['to_bank_account_id'],
            'toBankAccount'     => $bank('to'),
            'amount'            => (float) $row['amount'],
            'reference'         => $row['reference'],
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
            'transfer_number'      => $body['transferNumber'],
            'transfer_date'        => $body['transferDate'],
            'from_mode'            => $body['fromMode'],
            'from_bank_account_id' => $body['fromMode'] === 'bank' ? $body['fromBankAccountId'] : null,
            'to_mode'              => $body['toMode'],
            'to_bank_account_id'   => $body['toMode'] === 'bank' ? $body['toBankAccountId'] : null,
            'amount'               => $body['amount'],
            'reference'            => $body['reference'],
        ];
    }
}
