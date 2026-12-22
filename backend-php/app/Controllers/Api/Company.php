<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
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
        $b = $this->validated('seller', self::SELLER_CLEANERS, static function (array $data, array $errors): array {
            // Same rule as a party's: intra / inter-state GST is decided by the state, so the GSTIN must belong to it.
            $gstin = $data['gstin'] ?? null;
            $state = $data['stateCode'] ?? null;
            $valid = ! isset($errors['gstin']) && ! isset($errors['stateCode']) && is_string($gstin) && is_string($state);
            if ($valid && ! str_starts_with($gstin, $state)) {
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
        // A removed account's transfers would lose that side and fall back to the primary account (money in and
        // out of the same account). Receipts and payments keep mode "bank" without an account, which is fine.
        $existing = array_map('intval', array_column(
            $db->table('company_bank_accounts')->select('id')->where('company_id', $this->companyId())->get()->getResultArray(),
            'id',
        ));
        $removed = array_values(array_diff($existing, array_filter(array_column($accounts, 'id'))));
        if ($removed !== [] && $db->table('cash_transfers')->groupStart()->whereIn('from_bank_account_id', $removed)
            ->orWhereIn('to_bank_account_id', $removed)->groupEnd()->countAllResults() > 0) {
            throw new HttpError(400, 'Please fix the highlighted fields.', [
                'bankAccounts' => "A bank account with cash / bank transfers can't be removed. Delete its transfers first.",
            ]);
        }

        $db->transException(true)->transStart();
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
        $db->transComplete();

        return $this->json($this->current());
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
