<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Libraries\LedgerService;
use App\Models\BankAccountModel;
use App\Models\ClientModel;
use App\Models\ReceiptModel;
use CodeIgniter\Database\Exceptions\DatabaseException;

/**
 * /api/receipts — port of modules/receipts/receipts.js.
 */
class Receipts extends BaseController
{
    private const CLEANERS = [
        'clientId'    => ['number'],
        'receiptNumber' => ['whole_number_text', 'trim'],
        'receiptDate' => [],
        'mode'        => [],
        'bankAccountId' => ['nullable_number'],
        'amount'      => ['number'],
        'reference'   => ['trim', 'empty_to_null'],
    ];

    private ReceiptModel $receipts;
    private LedgerService $ledger;

    public function __construct()
    {
        $this->receipts = model(ReceiptModel::class);
        $this->ledger   = new LedgerService();
    }

    public function index()
    {
        return $this->json($this->receipts->listFor($this->companyId(), $this->listQuery()));
    }

    public function nextNumber()
    {
        return $this->json(['receiptNumber' => $this->receipts->nextReceiptNumber($this->companyId())]);
    }

    public function create()
    {
        $body     = $this->withBankAccount($this->validated('receipt', self::CLEANERS));
        $clientId = $this->ownedClientId((int) $body['clientId']);
        $db = db_connect();
        try {
            $db->transException(true)->transStart();
            LedgerService::lockCompany($this->companyId());
            $id = $this->receipts->insert([...ReceiptModel::toRow($body, $clientId), 'company_id' => $this->companyId()]);
            $this->ledger->settleInvoices($clientId);
            $db->transComplete();
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        }

        return $this->json(ReceiptModel::toDto($this->receipts->findOwned($this->companyId(), (int) $id)), 201);
    }

    public function update(string $id)
    {
        $existing = $this->receipts->findOwned($this->companyId(), $this->id($id));
        self::refuseIfMadeByInvoice($existing);
        $body     = $this->withBankAccount($this->validated('receipt', self::CLEANERS));
        $clientId = $this->ownedClientId((int) $body['clientId']);
        $db = db_connect();
        try {
            $db->transException(true)->transStart();
            LedgerService::lockCompany($this->companyId());
            $this->receipts->update($existing['id'], ReceiptModel::toRow($body, $clientId));
            $this->ledger->settleInvoices($clientId);
            if ((int) $existing['client_id'] !== $clientId) {
                $this->ledger->settleInvoices((int) $existing['client_id']);
            }
            $db->transComplete();
        } catch (DatabaseException $e) {
            throw self::duplicateNumberError($e);
        }

        return $this->json(ReceiptModel::toDto($this->receipts->findOwned($this->companyId(), (int) $existing['id'])));
    }

    public function delete(string $id)
    {
        $existing = $this->receipts->findOwned($this->companyId(), $this->id($id));
        self::refuseIfMadeByInvoice($existing);
        $db = db_connect();
        $db->transException(true)->transStart();
        LedgerService::lockCompany($this->companyId());
        $this->receipts->delete($existing['id']);
        $this->ledger->settleInvoices((int) $existing['client_id']);
        $db->transComplete();

        return $this->noContent();
    }

    /**
     * A cash / bank sale's receipt follows its invoice: change the invoice's payment instead.
     *
     * @param array<string, mixed> $receipt
     */
    private static function refuseIfMadeByInvoice(array $receipt): void
    {
        if (($receipt['invoice_id'] ?? null) !== null) {
            throw new HttpError(409, "This receipt was made by a cash / bank sale. Change or delete invoice {$receipt['linked_invoice_number']} instead.");
        }
    }

    private static function duplicateNumberError(DatabaseException $e): \Throwable
    {
        if ($e->getCode() === 1062) {
            return new HttpError(409, 'This receipt number is already used.', [
                'receiptNumber' => 'This receipt number is already used.',
            ]);
        }

        return $e;
    }

    /**
     * Cash receipts have no bank account; a bank receipt's account must be one of this company's.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function withBankAccount(array $body): array
    {
        return ['bankAccountId' => model(BankAccountModel::class)->resolveFor($this->companyId(), $body['mode'], $body['bankAccountId'], 'bankAccountId')] + $body;
    }

    /**
     * Money is received from one of this company's saved parties or income heads (an expense head is paid, never received from).
     */
    private function ownedClientId(int $clientId): int
    {
        try {
            $client = model(ClientModel::class)->findOwned($this->companyId(), $clientId);
        } catch (HttpError) {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['clientId' => 'Choose a saved party.']);
        }
        if (($client['party_type'] ?? 'party') === 'expense') {
            throw new HttpError(400, 'Please fix the highlighted fields.', ['clientId' => 'An expense head is paid from Payments, not received from.']);
        }

        return (int) $client['id'];
    }

    /**
     * List filters from the query string. Any invalid value means no filters at all
     * (same as the Node listQuerySchema fallback).
     *
     * @return array{from?: string, to?: string, clientId?: int, mode?: string}
     */
    private function listQuery(): array
    {
        $get   = $this->request->getGet();
        $query = [];
        foreach (['from', 'to'] as $key) {
            if (array_key_exists($key, $get)) {
                if (! is_iso_date($get[$key])) {
                    return [];
                }
                $query[$key] = $get[$key];
            }
        }
        if (array_key_exists('clientId', $get)) {
            $clientId = is_string($get['clientId']) ? trim($get['clientId']) : '';
            if (preg_match('/^\d+$/', $clientId) !== 1 || (int) $clientId < 1) {
                return [];
            }
            $query['clientId'] = (int) $clientId;
        }
        if (array_key_exists('mode', $get)) {
            if (! in_array($get['mode'], ReceiptModel::MODES, true)) {
                return [];
            }
            $query['mode'] = $get['mode'];
        }

        return $query;
    }
}
