<?php

use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Expense and income heads: saved like parties (Add Party → type), paid from Payments (expense) or received in
 * Receipts (income), each with its own ledger, totalled per period in the Expenses & Income report.
 *
 * @internal
 */
final class ExpenseIncomeHeadsApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
    }

    private function head(string $name, string $type): int
    {
        // No state, GSTIN or contact details needed for a head.
        $res = $this->api('post', 'api/clients', ['name' => $name, 'partyType' => $type]);
        $res->assertStatus(201);

        return $this->json($res)['id'];
    }

    private function pay(int $to, float $amount, string $number, string $date): void
    {
        $this->api('post', 'api/payments', [
            'clientId' => $to, 'paymentNumber' => $number, 'paymentDate' => $date, 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => $amount, 'reference' => null,
        ])->assertStatus(201);
    }

    private function receive(int $from, float $amount, string $number, string $date): void
    {
        $this->api('post', 'api/receipts', $this->receiptBody($from, ['receiptNumber' => $number, 'receiptDate' => $date, 'amount' => $amount]))
            ->assertStatus(201);
    }

    public function testHeadsAreSavedWithTheirTypeAndBusinessState(): void
    {
        $salary = $this->head('Salary', 'expense');
        $client = $this->json($this->api('get', "api/clients/{$salary}"));

        $this->assertSame(['Salary', 'expense', '03', null], [$client['name'], $client['partyType'], $client['stateCode'], $client['gstin']]);
        $this->assertSame('party', $this->json($this->api('get', 'api/clients/' . $this->createParty()))['partyType']);
    }

    public function testPartiesStillNeedAState(): void
    {
        $this->assertApiError(400, 'Please fix the highlighted fields.',
            fn () => $this->api('post', 'api/clients', ['name' => 'No State Traders']),
            ['stateCode' => 'Choose a valid state.']);
        $this->assertApiError(400, 'Please fix the highlighted fields.',
            fn () => $this->api('post', 'api/clients', ['name' => 'Odd', 'partyType' => 'asset']),
            ['partyType' => 'Choose customer / vendor, expense head or income head.']);
    }

    public function testExpenseAndIncomeLedgersShowTheirTotals(): void
    {
        $salary = $this->head('Salary', 'expense');
        $rent   = $this->head('Rent received', 'income');
        $this->pay($salary, 15000, 'P-1', '2026-11-30');
        $this->pay($salary, 15000, 'P-2', '2026-12-31');
        $this->receive($rent, 8000, 'R-1', '2026-12-05');

        $salaryLedger = $this->json($this->api('get', "api/clients/{$salary}/ledger"));
        $this->assertSame(['payment', 'payment'], array_column($salaryLedger['entries'], 'type'));
        $this->assertEquals(30000, $salaryLedger['client']['closingBalance'], 'expense: Dr balance = total spent');

        $rentLedger = $this->json($this->api('get', "api/clients/{$rent}/ledger"));
        $this->assertEquals(-8000, $rentLedger['client']['closingBalance'], 'income: Cr balance = total received');
    }

    public function testReportTotalsEachHeadForThePeriod(): void
    {
        $salary = $this->head('Salary', 'expense');
        $power  = $this->head('Electricity', 'expense');
        $rent   = $this->head('Rent received', 'income');
        $this->head('Commission', 'income');
        $party = $this->createParty();
        $this->pay($salary, 15000, 'P-1', '2026-11-30');
        $this->pay($salary, 15000, 'P-2', '2026-12-31');
        $this->pay($power, 2400.5, 'P-3', '2026-12-10');
        $this->pay($party, 999, 'P-4', '2026-12-10');
        $this->receive($rent, 8000, 'R-1', '2026-12-05');
        $this->receive($party, 50, 'R-2', '2026-12-05');

        $report = $this->json($this->api('get', 'api/reports/heads?from=2026-12-01&to=2026-12-31'));

        $this->assertSame(['2026-12-01', '2026-12-31'], [$report['from'], $report['to']]);
        $this->assertEquals([
            ['id' => $power, 'name' => 'Electricity', 'count' => 1, 'amount' => 2400.5],
            ['id' => $salary, 'name' => 'Salary', 'count' => 1, 'amount' => 15000],
        ], $report['expenses']);
        $this->assertSame(['Commission', 'Rent received'], array_column($report['income'], 'name'));
        $this->assertEquals([0, 8000], array_column($report['income'], 'amount'));
        $this->assertEquals(['expenses' => 17400.5, 'income' => 8000, 'net' => -9400.5], $report['totals']);

        $all = $this->json($this->api('get', 'api/reports/heads'));
        $this->assertEquals(32400.5, $all['totals']['expenses']);
    }

    public function testHeadsShowInTheCashBook(): void
    {
        $salary = $this->head('Salary', 'expense');
        $rent   = $this->head('Rent received', 'income');
        $this->pay($salary, 1000, 'P-1', '2026-12-01');
        $this->receive($rent, 300, 'R-1', '2026-12-02');

        $book = $this->json($this->api('get', 'api/reports/cash-bank/cash'));
        $this->assertSame(['Salary', 'Rent received'], array_column($book['entries'], 'party'));
        $this->assertEquals(-700, array_column($this->json($this->api('get', 'api/reports/cash-bank')), 'closing', 'key')['cash']);
    }

    public function testEachEntryTakesOnlyTheRightKind(): void
    {
        $salary = $this->head('Salary', 'expense');
        $rent   = $this->head('Rent received', 'income');
        $fields = 'Please fix the highlighted fields.';

        $this->assertApiError(400, $fields, fn () => $this->api('post', 'api/invoices', $this->invoiceBody($rent)),
            ['clientId' => 'Choose a customer, not an expense or income head.']);
        $this->assertApiError(400, $fields, fn () => $this->api('post', 'api/purchases', [
            'clientId' => $salary, 'purchaseNumber' => 'B-1', 'purchaseDate' => '2026-12-05', 'note' => null, 'lines' => [$this->line(10)],
        ]), ['clientId' => 'Choose a vendor, not an expense or income head.']);
        $this->assertApiError(400, $fields, fn () => $this->api('post', 'api/receipts', $this->receiptBody($salary)),
            ['clientId' => 'An expense head is paid from Payments, not received from.']);
        $this->assertApiError(400, $fields, fn () => $this->api('post', 'api/payments', [
            'clientId' => $rent, 'paymentNumber' => 'P-1', 'paymentDate' => '2026-12-01', 'mode' => 'cash',
            'bankAccountId' => null, 'amount' => 1, 'reference' => null,
        ]), ['clientId' => 'An income head is received in Receipts, not paid.']);
    }

    public function testAPartyWithSalesCannotBecomeAHead(): void
    {
        $party = $this->createParty();
        $this->api('post', 'api/invoices', $this->invoiceBody($party))->assertStatus(201);

        $this->assertApiError(400, 'Please fix the highlighted fields.',
            fn () => $this->api('put', "api/clients/{$party}", ['name' => 'Both Ways Traders', 'partyType' => 'expense']),
            ['partyType' => "This party has sales, so it can't be an expense head."]);

        $salary = $this->head('Salary', 'expense');
        $this->pay($salary, 10, 'P-1', '2026-12-01');
        $this->assertApiError(400, 'Please fix the highlighted fields.',
            fn () => $this->api('put', "api/clients/{$salary}", ['name' => 'Salary', 'partyType' => 'income']),
            ['partyType' => "This party has payments, so it can't be an income head."]);
    }

    public function testHeadsAreNotCountedAsCustomersOrVendors(): void
    {
        $this->createParty();
        $salary = $this->head('Salary', 'expense');
        $rent   = $this->head('Rent received', 'income');
        $this->pay($salary, 500, 'P-1', today());
        $this->receive($rent, 500, 'R-1', today());

        $dash = $this->json($this->api('get', 'api/reports/dashboard'));
        $this->assertSame([1, 0], [$dash['clientCount'], $dash['vendorCount']]);
        $this->assertEquals(0, $dash['payable']['amount']);
        $this->assertEquals(0, $dash['receivable']['amount']);
    }
}
