<?php

namespace App\Models;

use App\Exceptions\HttpError;
use CodeIgniter\Model;

/**
 * A company's bank accounts, in display order. The first one is the primary account printed on invoices.
 */
class BankAccountModel extends Model
{
    public const MAX_ACCOUNTS = 10;

    protected $table         = 'company_bank_accounts';
    protected $returnType    = 'array';
    protected $allowedFields = ['company_id', 'bank_name', 'account_no', 'ifsc', 'opening_balance', 'position'];

    /**
     * @return list<array<string, mixed>>
     */
    public function listForCompany(int $companyId): array
    {
        return array_map(
            self::toDto(...),
            $this->where('company_id', $companyId)->orderBy('position')->orderBy('id')->findAll(),
        );
    }

    /**
     * Makes the company's accounts match $accounts (in order). Entries with the id of one of the
     * company's accounts update it, so receipts keep pointing at it; others are added; accounts
     * left out are removed (their receipts keep mode "bank" without an account). Call inside a transaction.
     *
     * @param list<array{id: ?int, bank_name: ?string, account_no: ?string, ifsc: ?string, opening_balance: float}> $accounts
     */
    public function syncForCompany(int $companyId, array $accounts): void
    {
        $existing = array_map('intval', array_column(
            $this->db->table($this->table)->select('id')->where('company_id', $companyId)->get()->getResultArray(),
            'id',
        ));
        $kept = [];
        foreach ($accounts as $position => $account) {
            $id  = $account['id'];
            $row = [
                'bank_name'       => $account['bank_name'],
                'account_no'      => $account['account_no'],
                'ifsc'            => $account['ifsc'],
                'opening_balance' => $account['opening_balance'],
                'position'        => $position,
            ];
            if ($id !== null && in_array($id, $existing, true) && ! in_array($id, $kept, true)) {
                $this->update($id, $row);
                $kept[] = $id;
            } else {
                $this->insert(['company_id' => $companyId] + $row);
            }
        }
        $removed = array_diff($existing, $kept);
        if ($removed !== []) {
            $this->where('company_id', $companyId)->whereIn('id', $removed)->delete();
        }
    }

    /**
     * The bank account of a bank receipt / payment / sale / purchase: one of the company's. Once the company has
     * accounts, one must be chosen: an entry without one would move between bank books whenever the primary
     * account changed. Not 'bank': null.
     */
    public function resolveFor(int $companyId, string $mode, mixed $id, string $field): ?int
    {
        if ($mode !== 'bank') {
            return null;
        }
        if ($id === null) {
            if ($this->where('company_id', $companyId)->countAllResults() > 0) {
                throw new HttpError(400, 'Please fix the highlighted fields.', [$field => 'Choose the bank account.']);
            }

            return null;
        }
        if (! $this->isOwned($companyId, (int) $id)) {
            throw new HttpError(400, 'Please fix the highlighted fields.', [$field => 'Choose one of your bank accounts.']);
        }

        return (int) $id;
    }

    // Bank entries that can be saved without an account (from before accounts were required, or made while the
    // company had none): table => [mode column, account column].
    private const BANK_ENTRIES = [
        'receipts'        => ['mode', 'bank_account_id'],
        'vendor_payments' => ['mode', 'bank_account_id'],
        'invoices'        => ['payment_mode', 'payment_bank_account_id'],
        'purchases'       => ['payment_mode', 'payment_bank_account_id'],
    ];

    /**
     * Gives the company's bank entries without an account its current primary account, so they stay in that book
     * when accounts are added, reordered or removed. Call before changing the accounts.
     */
    public function pinUnassignedEntries(int $companyId): void
    {
        $primary = $this->where('company_id', $companyId)->orderBy('position')->orderBy('id')->first();
        if (! $primary) {
            return;
        }
        foreach (self::BANK_ENTRIES as $table => [$mode, $account]) {
            $this->db->table($table)->where('company_id', $companyId)->where($mode, 'bank')->where($account, null)
                ->update([$account => (int) $primary['id']]);
        }
    }

    /**
     * Whether $id is one of the company's accounts.
     */
    public function isOwned(int $companyId, int $id): bool
    {
        return $this->where('company_id', $companyId)->where('id', $id)->countAllResults() > 0;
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
            'bankName'  => $row['bank_name'],
            'accountNo' => $row['account_no'],
            'ifsc'      => $row['ifsc'],
            // Money in the account before using the app (cash & bank book).
            'openingBalance' => (float) ($row['opening_balance'] ?? 0),
        ];
    }
}
