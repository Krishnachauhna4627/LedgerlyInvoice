<?php

use App\Libraries\LedgerService;
use App\Models\ClientModel;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * A party we both sell to and buy from: the balance on the Parties list / receipt / payment forms
 * (ClientModel closingBalance) must equal the ledger's closing balance, at any moment.
 *
 * @internal
 */
final class PartyBalanceTest extends LedgerlyDatabaseTestCase
{
    private int $companyId;
    private int $clientId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDb->table('companies')->insert(['name' => 'Test Co', 'state_code' => '03']);
        $this->companyId = (int) $this->testDb->insertID();
        $this->clientId  = $this->addParty('Both Ways Traders', 0);
    }

    private function addParty(string $name, float $opening): int
    {
        $this->testDb->table('clients')->insert([
            'company_id' => $this->companyId, 'name' => $name, 'state_code' => '03', 'opening_balance' => $opening,
        ]);

        return (int) $this->testDb->insertID();
    }

    private function sale(float $total, string $date, string $status = 'unpaid', ?int $clientId = null): void
    {
        static $n = 0;
        $n++;
        $this->testDb->table('invoices')->insert([
            'company_id' => $this->companyId, 'client_id' => $clientId ?? $this->clientId,
            'invoice_number' => "INV-{$n}", 'invoice_date' => $date, 'status' => $status,
            'place_of_supply_code' => '03', 'is_inter_state' => 0,
            'seller_name' => 'Test Co', 'seller_state_code' => '03', 'client_name' => 'Party', 'client_state_code' => '03',
            'sub_total' => $total, 'total_cgst' => 0, 'total_sgst' => 0, 'total_igst' => 0, 'total_tax' => 0, 'grand_total' => $total,
        ]);
    }

    private function purchase(float $total, string $date): void
    {
        static $n = 0;
        $n++;
        $this->testDb->table('purchases')->insert([
            'company_id' => $this->companyId, 'client_id' => $this->clientId, 'purchase_number' => "PUR-{$n}",
            'vendor_name' => 'Both Ways Traders', 'purchase_date' => $date, 'grand_total' => $total,
        ]);
    }

    private function receipt(float $amount, string $date): void
    {
        $this->testDb->table('receipts')->insert([
            'company_id' => $this->companyId, 'client_id' => $this->clientId,
            'receipt_date' => $date, 'mode' => 'cash', 'amount' => $amount,
        ]);
    }

    private function payment(float $amount, string $date): void
    {
        static $n = 0;
        $n++;
        $this->testDb->table('vendor_payments')->insert([
            'company_id' => $this->companyId, 'client_id' => $this->clientId, 'payment_number' => "PAY-{$n}",
            'vendor_name' => 'Both Ways Traders', 'payment_date' => $date, 'mode' => 'cash', 'amount' => $amount,
        ]);
    }

    /**
     * @return array{party: array<string, mixed>, ledger: array<string, mixed>}
     */
    private function balances(): array
    {
        $row = model(ClientModel::class)->findOwned($this->companyId, $this->clientId);

        return ['party' => ClientModel::toDto($row), 'ledger' => (new LedgerService())->getLedger($row, null, null)];
    }

    public function testSaleAndPurchaseFromOnePartyGiveOneBalance(): void
    {
        $this->sale(10000, '2026-12-01');
        $this->purchase(4000, '2026-12-02');

        ['party' => $party, 'ledger' => $ledger] = $this->balances();

        $this->assertSame(6000.0, $party['closingBalance']);
        $this->assertSame($party['closingBalance'], $ledger['totals']['closingBalance']);
        // The old figure the receipt form used: customer side only, so it ignored the purchase.
        $this->assertSame(10000.0, $party['balance']);
    }

    public function testPartyTurnsPayableAndStaysInStepWithTheLedger(): void
    {
        $this->testDb->table('clients')->where('id', $this->clientId)->update(['opening_balance' => 500]);
        $this->sale(2000, '2026-12-01');
        $this->receipt(1000, '2026-12-03');
        $this->purchase(5000, '2026-12-04');
        $this->payment(1200, '2026-12-05');

        ['party' => $party, 'ledger' => $ledger] = $this->balances();

        // 500 + (2,000 + 1,200) − (1,000 + 5,000) = −2,300: we owe them (Cr, payable).
        $this->assertSame(-2300.0, $party['closingBalance']);
        $this->assertSame($party['closingBalance'], $ledger['totals']['closingBalance']);
        $this->assertSame(3200.0, $party['debit']);
        $this->assertSame(6000.0, $party['credit']);
        $this->assertSame(['sales' => 2000.0, 'receipts' => 1000.0, 'purchases' => 5000.0, 'payments' => 1200.0], [
            'sales'     => $ledger['totals']['sales'],
            'receipts'  => $ledger['totals']['receipts'],
            'purchases' => $ledger['totals']['purchases'],
            'payments'  => $ledger['totals']['payments'],
        ]);
        // The last running balance in the ledger is the closing balance.
        $this->assertSame(-2300.0, end($ledger['entries'])['balance']);
    }

    public function testEveryStepKeepsListAndLedgerEqual(): void
    {
        $steps = [
            fn () => $this->sale(1180, '2026-12-01'),
            fn () => $this->purchase(590, '2026-12-01'),
            fn () => $this->receipt(1000.5, '2026-12-02'),
            fn () => $this->payment(590, '2026-12-02'),
            fn () => $this->purchase(2360.75, '2026-12-03'),
            fn () => $this->sale(99.99, '2026-12-04'),
        ];
        foreach ($steps as $i => $step) {
            $step();
            ['party' => $party, 'ledger' => $ledger] = $this->balances();
            $this->assertSame($party['closingBalance'], $ledger['totals']['closingBalance'], "after step {$i}");
        }
        // 1,180 + 590 + 99.99 − 590 − 1,000.50 − 2,360.75 = −2,081.26
        $this->assertSame(-2081.26, $party['closingBalance']);
    }

    public function testDraftsAndOtherPartiesDoNotCount(): void
    {
        $other = $this->addParty('Someone Else', 0);
        $this->sale(5000, '2026-12-01', 'draft');
        $this->sale(7000, '2026-12-01', 'unpaid', $other);
        $this->purchase(300, '2026-12-01');

        ['party' => $party, 'ledger' => $ledger] = $this->balances();

        $this->assertSame(-300.0, $party['closingBalance']);
        $this->assertSame(-300.0, $ledger['totals']['closingBalance']);
    }

    public function testLedgerUpToADateFoldsLaterEntriesOut(): void
    {
        $this->sale(1000, '2026-12-01');
        $this->purchase(400, '2026-12-10');

        $row    = model(ClientModel::class)->findOwned($this->companyId, $this->clientId);
        $ledger = (new LedgerService())->getLedger($row, null, '2026-12-05');

        $this->assertSame(1000.0, $ledger['totals']['closingBalance']);
        $this->assertSame(600.0, ClientModel::toDto($row)['closingBalance'], 'the party list is always "now"');
    }
}
