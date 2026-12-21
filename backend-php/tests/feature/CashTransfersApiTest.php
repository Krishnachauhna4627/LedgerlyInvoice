<?php

use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Cash deposited into / withdrawn from a bank and bank-to-bank transfers: saved through /api/cash-transfers and
 * shown in the cash and bank books as money out of one account and into the other.
 *
 * @internal
 */
final class CashTransfersApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private const INVALID = 'Please fix the highlighted fields.';

    private int $hdfc;
    private int $sbi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
        $this->testDb->table('companies')->update(['cash_opening_balance' => 5000]);
        $this->hdfc = $this->addBankAccount('HDFC', 1000);
        $this->sbi  = $this->addBankAccount('SBI', 0);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function transfer(array $overrides = []): array
    {
        return [
            'transferNumber' => '1', 'transferDate' => '2026-12-10', 'fromMode' => 'cash', 'fromBankAccountId' => null,
            'toMode' => 'bank', 'toBankAccountId' => $this->hdfc, 'amount' => 2000, 'reference' => 'Deposit slip 17',
            ...$overrides,
        ];
    }

    /**
     * @return array<string, array{in: float, out: float, closing: float}> by account key
     */
    private function balances(): array
    {
        $rows = $this->json($this->api('get', 'api/reports/cash-bank'));
        $out  = [];
        foreach ($rows as $r) {
            $out[$r['key']] = ['in' => $r['in'], 'out' => $r['out'], 'closing' => $r['closing']];
        }

        return $out;
    }

    public function testCashDepositMovesMoneyFromCashToTheBank(): void
    {
        $res = $this->api('post', 'api/cash-transfers', $this->transfer());
        $res->assertStatus(201);
        $saved = $this->json($res);
        $this->assertSame('deposit', $saved['kind']);
        $this->assertSame(['bankName' => 'HDFC', 'accountNo' => '1234567890'], $saved['toBankAccount']);

        $b = $this->balances();
        $this->assertEqualsWithDelta(3000, $b['cash']['closing'], 0.001);
        $this->assertEqualsWithDelta(2000, $b['cash']['out'], 0.001);
        $this->assertEqualsWithDelta(3000, $b["bank-{$this->hdfc}"]['closing'], 0.001);
        $this->assertEqualsWithDelta(2000, $b["bank-{$this->hdfc}"]['in'], 0.001);
        $this->assertEqualsWithDelta(0, $b["bank-{$this->sbi}"]['closing'], 0.001);
    }

    public function testWithdrawalAndBankTransferShowInBothBooks(): void
    {
        $this->api('post', 'api/cash-transfers', $this->transfer([
            'transferNumber' => '1', 'fromMode' => 'bank', 'fromBankAccountId' => $this->hdfc, 'toMode' => 'cash', 'amount' => 400,
        ]))->assertStatus(201);
        $this->api('post', 'api/cash-transfers', $this->transfer([
            'transferNumber' => '2', 'fromMode' => 'bank', 'fromBankAccountId' => $this->hdfc, 'toBankAccountId' => $this->sbi, 'amount' => 250,
        ]))->assertStatus(201);

        $b = $this->balances();
        $this->assertEqualsWithDelta(5400, $b['cash']['closing'], 0.001);
        $this->assertEqualsWithDelta(350, $b["bank-{$this->hdfc}"]['closing'], 0.001);
        $this->assertEqualsWithDelta(250, $b["bank-{$this->sbi}"]['closing'], 0.001);

        $book = $this->json($this->api('get', "api/reports/cash-bank/bank-{$this->hdfc}"));
        $this->assertSame(['transfer', 'transfer'], array_column($book['entries'], 'type'));
        $this->assertSame(['Cash withdrawal', 'Bank transfer'], array_column($book['entries'], 'party'));
        $this->assertEqualsWithDelta(650, $book['totals']['out'], 0.001);
        $this->assertEqualsWithDelta(350, $book['totals']['closingBalance'], 0.001);

        $kinds = array_column($this->json($this->api('get', 'api/cash-transfers')), 'kind');
        sort($kinds);
        $this->assertSame(['transfer', 'withdrawal'], $kinds);
    }

    public function testEditAndDeleteUpdateTheBooks(): void
    {
        $id = $this->json($this->api('post', 'api/cash-transfers', $this->transfer()))['id'];

        $this->api('put', "api/cash-transfers/{$id}", $this->transfer(['amount' => 500, 'toBankAccountId' => $this->sbi]))->assertStatus(200);
        $b = $this->balances();
        $this->assertEqualsWithDelta(4500, $b['cash']['closing'], 0.001);
        $this->assertEqualsWithDelta(1000, $b["bank-{$this->hdfc}"]['closing'], 0.001);
        $this->assertEqualsWithDelta(500, $b["bank-{$this->sbi}"]['closing'], 0.001);

        $this->api('delete', "api/cash-transfers/{$id}")->assertStatus(204);
        $b = $this->balances();
        $this->assertEqualsWithDelta(5000, $b['cash']['closing'], 0.001);
        $this->assertEqualsWithDelta(0, $b["bank-{$this->sbi}"]['closing'], 0.001);
    }

    public function testTransfersBeforeThePeriodFoldIntoTheOpeningBalance(): void
    {
        $this->api('post', 'api/cash-transfers', $this->transfer(['transferDate' => '2026-03-31']))->assertStatus(201);

        $rows = array_column($this->json($this->api('get', 'api/reports/cash-bank?from=2026-04-01&to=2027-03-31')), null, 'key');
        $this->assertEqualsWithDelta(3000, $rows['cash']['periodOpening'], 0.001);
        $this->assertEqualsWithDelta(0, $rows['cash']['out'], 0.001);
    }

    public function testCashToCashIsRefused(): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/cash-transfers', $this->transfer(['toMode' => 'cash', 'toBankAccountId' => null])),
            ['toMode' => 'Choose a bank account on one side.']);
    }

    public function testSameBankAccountOnBothSidesIsRefused(): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/cash-transfers', $this->transfer(['fromMode' => 'bank', 'fromBankAccountId' => $this->hdfc])),
            ['toMode' => 'Choose two different bank accounts.']);
    }

    public function testBankSideNeedsOneOfYourBankAccounts(): void
    {
        $other = $this->addBankAccount('Not yours', 0, $this->otherCompany());

        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/cash-transfers', $this->transfer(['toBankAccountId' => null])),
            ['toBankAccountId' => 'Choose one of your bank accounts.']);
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/cash-transfers', $this->transfer(['toBankAccountId' => $other])),
            ['toBankAccountId' => 'Choose one of your bank accounts.']);
        $this->assertSame(0, $this->testDb->table('cash_transfers')->countAllResults());
    }

    public function testFieldChecks(): void
    {
        $this->assertApiError(400, self::INVALID,
            fn () => $this->api('post', 'api/cash-transfers', $this->transfer(['amount' => 0, 'transferDate' => '2026-02-30', 'fromMode' => 'upi', 'transferNumber' => ''])),
            [
                'amount'         => 'Amount must be more than 0.',
                'transferDate'   => 'Date must be a valid date.',
                'fromMode'       => 'Choose cash or bank.',
                'transferNumber' => 'Voucher No. is required.',
            ]);
    }

    public function testVoucherNumberIsUniqueAndSuggested(): void
    {
        $this->assertSame('1', $this->json($this->api('get', 'api/cash-transfers/next-number'))['transferNumber']);
        $this->api('post', 'api/cash-transfers', $this->transfer())->assertStatus(201);
        $this->assertSame('2', $this->json($this->api('get', 'api/cash-transfers/next-number'))['transferNumber']);

        $this->assertApiError(409, 'This voucher number is already used.',
            fn () => $this->api('post', 'api/cash-transfers', $this->transfer()));
    }

    public function testAnotherCompanysTransferIsNotFound(): void
    {
        $company = $this->otherCompany();
        $this->testDb->table('cash_transfers')->insert([
            'company_id' => $company, 'transfer_number' => '1', 'transfer_date' => '2026-12-10', 'from_mode' => 'cash',
            'to_mode' => 'bank', 'to_bank_account_id' => $this->addBankAccount('X', 0, $company), 'amount' => 10,
        ]);
        $id = (int) $this->testDb->insertID();

        $this->assertApiError(404, 'Entry not found.', fn () => $this->api('put', "api/cash-transfers/{$id}", $this->transfer()));
        $this->assertApiError(404, 'Entry not found.', fn () => $this->api('delete', "api/cash-transfers/{$id}"));
        $this->assertSame([], $this->json($this->api('get', 'api/cash-transfers')));
    }

    public function testRemovedBankAccountKeepsTheTransferInTheBankBucket(): void
    {
        $this->testDb->table('company_bank_accounts')->delete(['id' => $this->sbi]);
        $this->testDb->table('company_bank_accounts')->delete(['id' => $this->hdfc]);
        $this->testDb->table('cash_transfers')->insert([
            'company_id' => $this->companyId(), 'transfer_number' => '9', 'transfer_date' => '2026-12-10', 'from_mode' => 'cash',
            'to_mode' => 'bank', 'to_bank_account_id' => null, 'amount' => 300,
        ]);

        $b = $this->balances();
        $this->assertEqualsWithDelta(4700, $b['cash']['closing'], 0.001);
        $this->assertEqualsWithDelta(300, $b['bank']['closing'], 0.001);
    }

    private function otherCompany(): int
    {
        $this->testDb->table('companies')->insert(['name' => 'Other Co', 'state_code' => '03']);

        return (int) $this->testDb->insertID();
    }
}
