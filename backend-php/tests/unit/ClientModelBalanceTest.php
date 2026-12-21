<?php

use App\Models\ClientModel;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * ClientModel::toDto(): `balance` is the customer side only; `closingBalance` is the whole party
 * (sales and purchases), the figure the ledger, receipt form and payment form show.
 *
 * @internal
 */
final class ClientModelBalanceTest extends CIUnitTestCase
{
    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function row(array $overrides): array
    {
        return [
            'id'              => '7',
            'name'            => 'Both Ways Traders',
            'address'         => null,
            'state_code'      => '03',
            'gstin'           => null,
            'phone'           => null,
            'email'           => null,
            'opening_balance' => '0.00',
            'balance'         => '0',
            'debit'           => '0',
            'credit'          => '0',
            ...$overrides,
        ];
    }

    public function testCustomerOnlyPartyHasTheSameBalanceBothWays(): void
    {
        // Sale 10,000, receipt 3,000.
        $dto = ClientModel::toDto($this->row(['balance' => '7000', 'debit' => '10000', 'credit' => '3000']));

        $this->assertSame(7000.0, $dto['balance']);
        $this->assertSame(7000.0, $dto['closingBalance']);
    }

    public function testPurchasesFromTheSamePartyReduceTheClosingBalance(): void
    {
        // Sale 10,000 and a purchase of 4,000 from the same party: they owe us 6,000 net.
        $dto = ClientModel::toDto($this->row(['balance' => '10000', 'debit' => '10000', 'credit' => '4000']));

        $this->assertSame(10000.0, $dto['balance'], 'balance stays customer-side only');
        $this->assertSame(6000.0, $dto['closingBalance']);
    }

    public function testPartyBecomesPayableWhenPurchasesExceedSales(): void
    {
        // Opening 500 Dr, sale 2,000, receipt 1,000, purchase 5,000, payment 1,200.
        // Debit = 2,000 + 1,200; credit = 1,000 + 5,000 → 500 + 3,200 − 6,000 = −2,300 (Cr, payable).
        $dto = ClientModel::toDto($this->row([
            'opening_balance' => '500.00',
            'balance'         => '1500',
            'debit'           => '3200',
            'credit'          => '6000',
        ]));

        $this->assertSame(1500.0, $dto['balance']);
        $this->assertSame(-2300.0, $dto['closingBalance']);
        $this->assertSame(3200.0, $dto['debit']);
        $this->assertSame(6000.0, $dto['credit']);
    }

    public function testClosingBalanceIsRoundedToPaise(): void
    {
        $dto = ClientModel::toDto($this->row(['debit' => '100.456', 'credit' => '0.1']));

        $this->assertSame(100.36, $dto['closingBalance']);
    }
}
