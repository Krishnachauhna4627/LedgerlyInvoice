<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Models\BankAccountModel;
use App\Models\CashTransferModel;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * /api/cash-transfers — contra entries: cash deposited into a bank, cash withdrawn from a bank, or a transfer
 * between two bank accounts. They show in the cash and bank books (money out of one, into the other).
 */
class CashTransfers extends BaseController
{
    private const CLEANERS = [
        'transferNumber'    => ['trim'],
        'transferDate'      => [],
        'fromMode'          => [],
        'fromBankAccountId' => ['nullable_number'],
        'toMode'            => [],
        'toBankAccountId'   => ['nullable_number'],
        'amount'            => ['number'],
        'reference'         => ['trim', 'empty_to_null'],
    ];

    private CashTransferModel $transfers;

    public function __construct()
    {
        $this->transfers = model(CashTransferModel::class);
    }

    public function index()
    {
        return $this->json($this->transfers->listFor($this->companyId(), $this->listQuery()));
    }

    public function nextNumber()
    {
        return $this->json(['transferNumber' => $this->transfers->nextTransferNumber($this->companyId())]);
    }

    public function create()
    {
        $row = CashTransferModel::toRow($this->validatedBody());
        try {
            $id = (int) $this->transfers->insert(['company_id' => $this->companyId()] + $row);
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        }

        return $this->json($this->transfers->findOwnedDto($this->companyId(), $id), 201);
    }

    public function update(string $id)
    {
        $existing = $this->transfers->findOwnedDto($this->companyId(), $this->id($id));
        $row      = CashTransferModel::toRow($this->validatedBody());
        try {
            $this->transfers->update($existing['id'], $row);
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        }

        return $this->json($this->transfers->findOwnedDto($this->companyId(), $existing['id']));
    }

    public function delete(string $id)
    {
        $existing = $this->transfers->findOwnedDto($this->companyId(), $this->id($id));
        $this->transfers->delete($existing['id']);

        return $this->noContent();
    }

    private static function duplicateNumberError(DatabaseException $e): \Throwable
    {
        if ($e->getCode() === 1062) {
            return new HttpError(409, 'This voucher number is already used.', ['transferNumber' => 'This voucher number is already used.']);
        }

        return $e;
    }

    /**
     * Validated body: each bank side names one of this company's bank accounts, and money moves between two
     * different accounts (cash to cash or a bank account to itself is refused).
     *
     * @return array<string, mixed>
     */
    private function validatedBody(): array
    {
        $body   = $this->validated('cashTransfer', self::CLEANERS);
        $banks  = model(BankAccountModel::class);
        $errors = [];
        foreach (['from', 'to'] as $side) {
            if ($body["{$side}Mode"] !== 'bank') {
                $body["{$side}BankAccountId"] = null;

                continue;
            }
            $id = $body["{$side}BankAccountId"];
            if ($id === null || ! $banks->isOwned($this->companyId(), (int) $id)) {
                $errors["{$side}BankAccountId"] = 'Choose one of your bank accounts.';

                continue;
            }
            $body["{$side}BankAccountId"] = (int) $id;
        }
        if ($errors === [] && $body['fromMode'] === $body['toMode'] && $body['fromBankAccountId'] === $body['toBankAccountId']) {
            $errors['toMode'] = $body['fromMode'] === 'cash'
                ? 'Choose a bank account on one side.'
                : 'Choose two different bank accounts.';
        }
        if ($errors !== []) {
            throw new HttpError(400, 'Please fix the highlighted fields.', $errors);
        }

        return $body;
    }

    /**
     * List filters from the query string; any invalid value means no filters.
     *
     * @return array{from?: string, to?: string}
     */
    private function listQuery(): array
    {
        $get   = $this->request->getGet();
        $query = [];
        foreach (['from', 'to'] as $key) {
            if (array_key_exists($key, $get)) {
                if (! is_string($get[$key]) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $get[$key]) !== 1) {
                    return [];
                }
                $query[$key] = $get[$key];
            }
        }

        return $query;
    }
}
