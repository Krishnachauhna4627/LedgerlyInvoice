<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Libraries\LedgerService;
use App\Models\BankAccountModel;
use App\Models\CompanyModel;

/**
 * /api/company — the logged-in user's own business ("seller") details. Port of modules/company/company.js.
 */
class Company extends BaseController
{
    private const OPTIONAL_TEXT = ['trim', 'empty_to_null'];

    private const SELLER_CLEANERS = [
        'name'      => ['trim'],
        'address'   => self::OPTIONAL_TEXT,
        'stateCode' => [],
        'gstin'     => ['trim', 'upper', 'empty_to_null'],
        'phone'     => ['indian_phone', 'empty_to_null'],
        'email'     => ['trim', 'lower', 'empty_to_null'],
        'terms'     => self::OPTIONAL_TEXT,
        'cashOpeningBalance' => ['default:0', 'nullable_number'],
        'bankAccounts'   => ['default:[]'],
        'bankAccounts.*' => [
            'id'        => ['nullable_number'],
            'bankName'  => self::OPTIONAL_TEXT,
            'accountNo' => self::OPTIONAL_TEXT,
            'ifsc'      => ['trim', 'upper', 'empty_to_null'],
            'openingBalance' => ['default:0', 'nullable_number'],
        ],
    ];

    private CompanyModel $companies;

    public function __construct()
    {
        $this->companies = model(CompanyModel::class);
    }

    public function show()
    {
        return $this->json($this->current());
    }

    public function update()
    {
        $companyId = $this->companyId();
        // Leaving out the cash opening balance or the bank list keeps them (it used to clear them, and delete accounts).
        $current  = $this->current();
        $cleaners = self::SELLER_CLEANERS;
        $cleaners['cashOpeningBalance'][0] = 'default:' . json_encode($current['cashOpeningBalance']);
        $cleaners['bankAccounts'][0]       = 'default:' . json_encode(array_map(static fn (array $a): array => [
            'id' => $a['id'], 'bankName' => $a['bankName'], 'accountNo' => $a['accountNo'], 'ifsc' => $a['ifsc'], 'openingBalance' => $a['openingBalance'],
        ], $current['bankAccounts']));
        $b = $this->validated('seller', $cleaners, static function (array $data, array $errors) use ($companyId): array {
            // Same rule as a party's: intra / inter-state GST is decided by the state, so the GSTIN must belong to it.
            $gstin = $data['gstin'] ?? null;
            $state = $data['stateCode'] ?? null;
            if (isset($errors['gstin']) || isset($errors['stateCode'])) {
                return [];
            }
            // The state decides CGST + SGST or IGST: needed with a GSTIN, and once invoices exist.
            if ($state === null && (is_string($gstin)
                || db_connect()->table('invoices')->where('company_id', $companyId)->countAllResults() > 0)) {
                return ['stateCode' => 'Choose your state: invoices need it for GST.'];
            }
            if (is_string($gstin) && is_string($state) && ! str_starts_with($gstin, $state)) {
                return ['gstin' => 'GSTIN must start with the selected state code.'];
            }

            return [];
        });

        // Entries left completely empty are dropped; the first remaining one is the primary account.
        $accounts = array_values(array_filter(
            array_map(static fn (array $a): array => [
                'id'         => $a['id'] === null ? null : (int) $a['id'],
                'bank_name'  => $a['bankName'],
                'account_no' => $a['accountNo'],
                'ifsc'       => $a['ifsc'],
                'opening_balance' => (float) ($a['openingBalance'] ?? 0),
            ], $b['bankAccounts']),
            static fn (array $a): bool => $a['bank_name'] !== null || $a['account_no'] !== null || $a['ifsc'] !== null || $a['opening_balance'] != 0,
        ));
        $primary = ['bank_name' => $accounts[0]['bank_name'] ?? null, 'account_no' => $accounts[0]['account_no'] ?? null, 'ifsc' => $accounts[0]['ifsc'] ?? null];

        $db = db_connect();
        $db->transException(true)->transStart();
        LedgerService::lockCompany($this->companyId());
        // Pin entries saved without an account to the primary one first, so the check below sees them: removing that
        // account would otherwise move them into another account's book.
        model(BankAccountModel::class)->pinUnassignedEntries($this->companyId());
        // A removed account's entries would move into another account's book (or lose a side of a transfer), so an
        // account that has any can't be removed.
        $existing = array_map('intval', array_column(
            $db->table('company_bank_accounts')->select('id')->where('company_id', $this->companyId())->get()->getResultArray(),
            'id',
        ));
        $removed = array_values(array_diff($existing, array_filter(array_column($accounts, 'id'))));
        if ($removed !== [] && self::hasBankEntries($removed)) {
            $db->transRollback();
            $db->resetTransStatus();

            throw new HttpError(400, 'Please fix the highlighted fields.', [
                'bankAccounts' => "A bank account with receipts, payments, bank sales / purchases or transfers can't be removed. Move or delete those entries first.",
            ]);
        }
        $this->companies->update($this->companyId(), [
            'name'       => $b['name'],
            'address'    => $b['address'],
            'state_code' => $b['stateCode'],
            'gstin'      => $b['gstin'],
            'phone'      => $b['phone'],
            'email'      => $b['email'],
            'terms'      => $b['terms'],
            'cash_opening_balance' => (float) ($b['cashOpeningBalance'] ?? 0),
        ] + $primary);
        model(BankAccountModel::class)->syncForCompany($this->companyId(), $accounts);
        // The first account added takes the bank entries made while there was none.
        model(BankAccountModel::class)->pinUnassignedEntries($this->companyId());
        $db->transComplete();

        return $this->json($this->current());
    }

    /**
     * Whether any receipt, payment, bank sale / purchase or transfer uses one of the accounts $ids.
     *
     * @param list<int> $ids
     */
    private static function hasBankEntries(array $ids): bool
    {
        $db = db_connect();
        foreach (['receipts' => ['bank_account_id'], 'vendor_payments' => ['bank_account_id'], 'invoices' => ['payment_bank_account_id'],
            'purchases' => ['payment_bank_account_id'], 'cash_transfers' => ['from_bank_account_id', 'to_bank_account_id']] as $table => $columns) {
            $query = $db->table($table)->groupStart();
            foreach ($columns as $column) {
                $query->orWhereIn($column, $ids);
            }
            if ($query->groupEnd()->countAllResults() > 0) {
                return true;
            }
        }

        return false;
    }

    public function saveSignature()
    {
        $this->companies->update($this->companyId(), ['signature' => $this->validated('signature')['signature']]);

        return $this->json($this->current());
    }

    public function deleteSignature()
    {
        $this->companies->update($this->companyId(), ['signature' => null]);

        return $this->json($this->current());
    }

    /**
     * @return array<string, mixed>
     */
    private function current(): array
    {
        return $this->companies->getDto($this->companyId());
    }
}
