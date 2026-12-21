<?php

use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * End to end through the API (routes, auth + subscription filters, validation, controllers):
 * a party we sell to and buy from. GET /api/clients, GET /api/clients/:id and the party ledger must all
 * report the same closing balance after every sale, purchase, receipt and payment.
 *
 * @internal
 */
final class PartyBalanceApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
    }

    private function sell(int $party, float $amount, string $number, string $date): void
    {
        $this->api('post', 'api/invoices', [
            'clientId' => $party, 'invoiceNumber' => $number, 'invoiceDate' => $date, 'dueDate' => null,
            'placeOfSupplyCode' => null, 'transportDetails' => null, 'reverseCharge' => false,
            'template' => 'classic', 'status' => 'unpaid', 'lines' => [$this->line($amount)],
        ])->assertStatus(201);
    }

    private function buy(int $party, float $amount, string $number, string $date): void
    {
        $this->api('post', 'api/purchases', [
            'clientId' => $party, 'purchaseNumber' => $number, 'purchaseDate' => $date, 'note' => null,
            'lines' => [$this->line($amount)],
        ])->assertStatus(201);
    }

    private function receive(int $party, float $amount, string $number, string $date): void
    {
        $this->api('post', 'api/receipts', [
            'clientId' => $party, 'receiptNumber' => $number, 'receiptDate' => $date, 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => $amount, 'reference' => null,
        ])->assertStatus(201);
    }

    private function pay(int $party, float $amount, string $number, string $date): void
    {
        $this->api('post', 'api/payments', [
            'clientId' => $party, 'paymentNumber' => $number, 'paymentDate' => $date, 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => $amount, 'reference' => null,
        ])->assertStatus(201);
    }

    /**
     * The party's closing balance as the Parties list, the party itself and its ledger report it.
     *
     * @return array{list: float, party: float, ledger: float, ledgerClient: float}
     */
    private function closingBalances(int $party): array
    {
        $list   = array_column($this->json($this->api('get', 'api/clients')), null, 'id')[$party];
        $one    = $this->json($this->api('get', "api/clients/{$party}"));
        $ledger = $this->json($this->api('get', "api/clients/{$party}/ledger"));

        return [
            'list'         => $list['closingBalance'],
            'party'        => $one['closingBalance'],
            'ledger'       => $ledger['totals']['closingBalance'],
            'ledgerClient' => $ledger['client']['closingBalance'],
        ];
    }

    private function assertOneBalance(float $expected, int $party, string $when): void
    {
        $balances = $this->closingBalances($party);
        foreach ($balances as $where => $value) {
            $this->assertEqualsWithDelta($expected, $value, 0.001, "{$where} {$when}");
        }
    }

    public function testSalesAndPurchasesWithOnePartyShowTheSameBalanceEverywhere(): void
    {
        $party = $this->createParty();

        $this->sell($party, 10000, 'INV-1', '2026-12-01');
        $this->assertOneBalance(10000, $party, 'after the sale');

        $this->buy($party, 4000, 'PUR-1', '2026-12-02');
        $this->assertOneBalance(6000, $party, 'after the purchase');

        $this->receive($party, 5000, 'RCT-1', '2026-12-03');
        $this->assertOneBalance(1000, $party, 'after the receipt');

        $this->buy($party, 3500, 'PUR-2', '2026-12-04');
        $this->assertOneBalance(-2500, $party, 'after the second purchase (now payable)');

        $this->pay($party, 2500, 'PAY-1', '2026-12-05');
        $this->assertOneBalance(0, $party, 'after paying them');
    }

    public function testCustomerOnlyBalanceStillIgnoresPurchases(): void
    {
        $party = $this->createParty();
        $this->sell($party, 10000, 'INV-1', '2026-12-01');
        $this->buy($party, 4000, 'PUR-1', '2026-12-02');

        $one = $this->json($this->api('get', "api/clients/{$party}"));

        // `balance` is what the receipt form used to show: it misses the purchase, hence the mismatch.
        $this->assertEqualsWithDelta(10000, $one['balance'], 0.001);
        $this->assertEqualsWithDelta(6000, $one['closingBalance'], 0.001);
        $this->assertEqualsWithDelta(10000, $one['debit'], 0.001);
        $this->assertEqualsWithDelta(4000, $one['credit'], 0.001);
    }

    public function testLedgerOfAnotherCompanysPartyIsNotFound(): void
    {
        $this->testDb->table('companies')->insert(['name' => 'Other Co', 'state_code' => '03']);
        $this->testDb->table('clients')->insert([
            'company_id' => (int) $this->testDb->insertID(), 'name' => 'Not Yours', 'state_code' => '03', 'opening_balance' => 0,
        ]);
        $foreign = (int) $this->testDb->insertID();

        $this->assertApiError(404, 'Party not found.', fn () => $this->api('get', "api/clients/{$foreign}/ledger"));
        $this->assertApiError(404, 'Party not found.', fn () => $this->api('get', "api/clients/{$foreign}"));
    }

    public function testLedgerNeedsLogin(): void
    {
        $party = $this->createParty();

        $this->assertApiError(401, 'Please log in.', fn () => $this->api('get', "api/clients/{$party}/ledger", [], false));
    }
}
