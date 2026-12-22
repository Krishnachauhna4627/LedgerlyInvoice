<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\HttpError;
use App\Libraries\LedgerService;
use App\Models\ClientModel;

/**
 * /api/clients — port of modules/clients/clients.js.
 */
class Clients extends BaseController
{
    private const CLEANERS = [
        'name'      => ['trim'],
        'partyType' => ['default:"party"'],
        'address'   => ['trim', 'empty_to_null'],
        'stateCode' => [],
        'gstin'     => ['trim', 'upper', 'empty_to_null'],
        'phone'     => ['indian_phone', 'empty_to_null'],
        'email'     => ['trim', 'lower', 'empty_to_null'],
        // Missing → 0; null counts as 0 too (like Number(null) in the Node schema).
        'openingBalance' => ['default:0', 'nullable_number'],
    ];

    private ClientModel $clients;

    public function __construct()
    {
        $this->clients = model(ClientModel::class);
    }

    public function index()
    {
        return $this->json($this->clients->listFor($this->companyId()));
    }

    public function show(string $id)
    {
        return $this->json(ClientModel::toDto($this->clients->findOwned($this->companyId(), $this->id($id))));
    }

    /**
     * Date-wise sales, receipts, purchases and payments with a running balance for one party.
     */
    public function ledger(string $id)
    {
        $client = $this->clients->findOwned($this->companyId(), $this->id($id));
        $get    = $this->request->getGet();
        $range  = ['from' => null, 'to' => null];
        foreach (['from', 'to'] as $key) {
            if (array_key_exists($key, $get)) {
                if (! is_iso_date($get[$key])) {
                    // Any invalid value means no range at all (same as the Node ledgerQuerySchema fallback).
                    $range = ['from' => null, 'to' => null];

                    break;
                }
                $range[$key] = $get[$key];
            }
        }

        return $this->json(['client' => ClientModel::toDto($client), ...(new LedgerService())->getLedger($client, $range['from'], $range['to'])]);
    }

    public function create()
    {
        $id = $this->clients->insert([...ClientModel::toRow($this->validatedClient(null)), 'company_id' => $this->companyId()]);

        return $this->json(ClientModel::toDto($this->clients->findOwned($this->companyId(), (int) $id)), 201);
    }

    public function update(string $id)
    {
        $row  = $this->clients->findOwned($this->companyId(), $this->id($id));
        $data = ClientModel::toRow($this->validatedClient((int) $row['id']));
        $db   = db_connect();
        $db->transException(true)->transStart();
        LedgerService::lockCompany($this->companyId());
        $this->clients->update($row['id'], $data);
        (new LedgerService())->settleInvoices((int) $row['id']);
        $db->transComplete();

        return $this->json(ClientModel::toDto($this->clients->findOwned($this->companyId(), (int) $row['id'])));
    }

    /**
     * Invoices keep their own copy of the client's details, so deleting a client never changes them.
     * Receipts, purchases and payments don't, so a party with any of them stays (their ledger would lose entries).
     */
    public function delete(string $id)
    {
        $row = $this->clients->findOwned($this->companyId(), $this->id($id));
        $db = db_connect();
        if ($db->table('receipts')->where('client_id', $row['id'])->countAllResults() > 0) {
            throw new HttpError(409, 'This party has receipts. Delete their receipts first.');
        }
        // Its invoices would lose their party, and what it owes would drop out of the balances.
        if ($db->table('invoices')->where('client_id', $row['id'])->countAllResults() > 0) {
            throw new HttpError(409, 'This party has invoices. Delete their invoices first.');
        }
        // Purchases and payments would lose their party (and drop out of every ledger) too.
        if ($db->table('purchases')->where('client_id', $row['id'])->countAllResults() > 0) {
            throw new HttpError(409, 'This party has purchases. Delete their purchases first.');
        }
        if ($db->table('vendor_payments')->where('client_id', $row['id'])->countAllResults() > 0) {
            throw new HttpError(409, 'This party has payments. Delete their payments first.');
        }
        $this->clients->delete($row['id']);

        return $this->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedClient(?int $id): array
    {
        $current  = $id === null ? null : db_connect()->table('clients')->select('party_type, opening_balance')->where('id', $id)->get()->getRowArray();
        $cleaners = self::CLEANERS;
        if ($current !== null) {
            // An edit that doesn't send the type keeps it (it used to turn a head back into a party).
            $cleaners['partyType'] = ['default:' . json_encode($current['party_type'])];
        }
        $body = $this->validated('client', $cleaners, function (array $data, array $errors) use ($id, $current): array {
            $type = $data['partyType'];
            if (isset($errors['partyType'])) {
                return [];
            }
            if ($type === 'party') {
                // A head's payments / receipts would turn into money the party owes or is owed.
                if ($id !== null && $current !== null && $current['party_type'] !== 'party') {
                    $change = self::typeChangeError($id, $type, $current);
                    if ($change !== []) {
                        return $change;
                    }
                }
                if (! isset($errors['stateCode']) && $data['stateCode'] === null) {
                    return ['stateCode' => 'Choose a valid state.'];
                }
                $valid = ! isset($errors['gstin']) && ! isset($errors['stateCode']);
                if ($valid && $data['gstin'] !== null && ! str_starts_with($data['gstin'], $data['stateCode'])) {
                    return ['gstin' => 'GSTIN must start with the selected state code.'];
                }

                return [];
            }

            // A head can't hold entries of the other kinds (a party's sales / purchases, the other head's entries).
            return $id === null || $current === null ? [] : self::typeChangeError($id, $type, $current);
        });

        if ($body['partyType'] !== 'party') {
            // Heads have no GSTIN; their state is the business's own (no GST either way). They have no opening
            // balance either: the Expenses & Income report only adds up the period's entries.
            $body['gstin']          = null;
            $body['openingBalance'] = 0;
            if ($body['stateCode'] === null) {
                $company           = db_connect()->table('companies')->select('state_code')->where('id', $this->companyId())->get()->getRowArray();
                $body['stateCode'] = $company['state_code'] ?? '97';
            }
        }

        return $body;
    }

    /**
     * Turning a party into an expense / income head is refused once it has entries or an opening balance: its
     * receipts would be reported as income (or payments as expenses), and heads keep no opening balance. A head
     * can't become the other kind of head once it has entries of its own kind.
     *
     * @param array{party_type: string, opening_balance: string|float} $current
     *
     * @return array<string, string>
     */
    private static function typeChangeError(int $id, string $type, array $current): array
    {
        $db       = db_connect();
        $has      = static fn (string $table): bool => $db->table($table)->where('client_id', $id)->countAllResults() > 0;
        $head     = $type === 'expense' ? 'an expense head' : 'an income head';
        if ($current['party_type'] === 'party' && $type !== 'party') {
            if ((float) $current['opening_balance'] != 0) {
                return ['partyType' => "This party has an opening balance, so it can't be {$head}. Set it to 0 first."];
            }
            foreach (['invoices' => 'sales', 'purchases' => 'purchases', 'receipts' => 'receipts', 'vendor_payments' => 'payments'] as $table => $label) {
                if ($has($table)) {
                    return ['partyType' => "This party has {$label}, so it can't be {$head}."];
                }
            }

            return [];
        }
        if ($type === 'party') {
            foreach (['vendor_payments' => 'payments', 'receipts' => 'receipts'] as $table => $label) {
                if ($has($table)) {
                    return ['partyType' => "This head has {$label}, so it can't be a party. Delete or move them first."];
                }
            }

            return [];
        }
        $notAllowed = $type === 'expense'
            ? ['invoices' => 'sales', 'purchases' => 'purchases', 'receipts' => 'receipts']
            : ['invoices' => 'sales', 'purchases' => 'purchases', 'vendor_payments' => 'payments'];
        foreach ($notAllowed as $table => $label) {
            if ($has($table)) {
                return ['partyType' => "This head has {$label}, so it can't be {$head}."];
            }
        }

        return [];
    }
}
