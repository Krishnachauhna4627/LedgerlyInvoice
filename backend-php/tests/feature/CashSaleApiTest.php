<?php

use Tests\Support\LedgerlyApi;
use Tests\Support\LedgerlyDatabaseTestCase;

/**
 * Cash / bank sales and purchases: an invoice or purchase paid on the spot carries a linked receipt or vendor
 * payment for its full amount, so the party owes nothing for it and the money shows in the cash / bank book.
 *
 * @internal
 */
final class CashSaleApiTest extends LedgerlyDatabaseTestCase
{
    use LedgerlyApi;

    private int $party;
    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signUpWithFullAccess();
        $this->party = $this->createParty();
        $this->bank  = $this->addBankAccount('HDFC');
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function sell(array $overrides = []): array
    {
        $res = $this->api('post', 'api/invoices', $this->invoiceBody($this->party, $overrides));
        $res->assertStatus(201);

        return $this->json($res);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function buy(array $overrides = []): array
    {
        $res = $this->api('post', 'api/purchases', [
            'clientId' => $this->party, 'purchaseNumber' => 'B-1', 'purchaseDate' => '2026-12-05', 'note' => null,
            'lines' => [$this->line(300)], ...$overrides,
        ]);
        $res->assertStatus(201);

        return $this->json($res);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function receipts(): array
    {
        return $this->json($this->api('get', 'api/receipts'));
    }

    /**
     * @return array<string, float> closing balance by cash / bank account key
     */
    private function books(): array
    {
        return array_column($this->json($this->api('get', 'api/reports/cash-bank')), 'closing', 'key');
    }

    private function partyBalance(): float
    {
        return $this->json($this->api('get', "api/clients/{$this->party}"))['closingBalance'];
    }

    public function testCreditSaleIsUnpaidWithNoReceipt(): void
    {
        $invoice = $this->sell();

        $this->assertSame('credit', $invoice['paymentMode']);
        $this->assertSame('unpaid', $invoice['status']);
        $this->assertSame([], $this->receipts());
        $this->assertEqualsWithDelta(100, $this->partyBalance(), 0.001);
    }

    public function testCashSaleIsPaidAndShowsInTheCashBook(): void
    {
        $invoice = $this->sell(['paymentMode' => 'cash', 'invoiceNumber' => '42', 'invoiceDate' => '2026-12-03']);

        $this->assertSame('paid', $invoice['status']);
        $this->assertSame(0.0, (float) $invoice['amountDue']);
        $receipts = $this->receipts();
        $this->assertCount(1, $receipts);
        $this->assertEquals(['cash', 100.0, '2026-12-03', 'Inv 42', $invoice['id'], '42'], [
            $receipts[0]['mode'], $receipts[0]['amount'], $receipts[0]['receiptDate'], $receipts[0]['reference'],
            $receipts[0]['invoiceId'], $receipts[0]['invoiceNumber'],
        ]);
        $this->assertEqualsWithDelta(0, $this->partyBalance(), 0.001);
        $this->assertEqualsWithDelta(100, $this->books()['cash'], 0.001);

        $ledger = $this->json($this->api('get', "api/clients/{$this->party}/ledger"));
        $this->assertSame(['sale', 'receipt'], array_column($ledger['entries'], 'type'));
    }

    public function testBankSaleGoesIntoTheChosenAccount(): void
    {
        $this->sell(['paymentMode' => 'bank', 'paymentBankAccountId' => $this->bank]);

        $this->assertSame($this->bank, $this->receipts()[0]['bankAccountId']);
        $this->assertEqualsWithDelta(100, $this->books()["bank-{$this->bank}"], 0.001);
        $this->assertEqualsWithDelta(0, $this->books()['cash'], 0.001);
    }

    public function testCashSaleStaysPaidWhenAnOlderCreditInvoiceIsUnpaid(): void
    {
        $old  = $this->sell(['invoiceNumber' => '1', 'invoiceDate' => '2026-12-01', 'lines' => [$this->line(500)]]);
        $cash = $this->sell(['invoiceNumber' => '2', 'invoiceDate' => '2026-12-02', 'paymentMode' => 'cash', 'lines' => [$this->line(300)]]);

        $statuses = array_column($this->json($this->api('get', 'api/invoices')), 'status', 'id');
        $this->assertSame('unpaid', $statuses[$old['id']], 'the cash receipt must not pay the older invoice');
        $this->assertSame('paid', $statuses[$cash['id']]);
        $this->assertEqualsWithDelta(500, $this->partyBalance(), 0.001);

        // An ordinary receipt then settles the credit invoice as before.
        $this->api('post', 'api/receipts', $this->receiptBody($this->party, ['receiptNumber' => 'R-9', 'amount' => 500]))->assertStatus(201);
        $statuses = array_column($this->json($this->api('get', 'api/invoices')), 'status', 'id');
        $this->assertSame('paid', $statuses[$old['id']]);
    }

    public function testEditingTheSaleUpdatesOrRemovesItsReceipt(): void
    {
        $invoice = $this->sell(['paymentMode' => 'cash']);
        $number  = $this->receipts()[0]['receiptNumber'];

        $this->api('put', "api/invoices/{$invoice['id']}", $this->invoiceBody($this->party, [
            'paymentMode' => 'bank', 'paymentBankAccountId' => $this->bank, 'lines' => [$this->line(250)], 'invoiceDate' => '2026-12-09',
        ]))->assertStatus(200);
        $receipts = $this->receipts();
        $this->assertCount(1, $receipts);
        $this->assertEquals([$number, 'bank', 250.0, '2026-12-09'], [$receipts[0]['receiptNumber'], $receipts[0]['mode'], $receipts[0]['amount'], $receipts[0]['receiptDate']]);

        $this->api('put', "api/invoices/{$invoice['id']}", $this->invoiceBody($this->party, ['paymentMode' => 'credit']))->assertStatus(200);
        $this->assertSame([], $this->receipts());
        $this->assertSame('unpaid', $this->json($this->api('get', "api/invoices/{$invoice['id']}"))['status']);
    }

    public function testDeletingTheSaleDeletesItsReceipt(): void
    {
        $invoice = $this->sell(['paymentMode' => 'cash']);
        $this->api('delete', "api/invoices/{$invoice['id']}")->assertStatus(204);

        $this->assertSame([], $this->receipts());
        $this->assertEqualsWithDelta(0, $this->books()['cash'], 0.001);
    }

    public function testDraftCashSaleGetsItsReceiptWhenIssued(): void
    {
        $invoice = $this->sell(['paymentMode' => 'cash', 'status' => 'draft']);
        $this->assertSame([], $this->receipts());

        $this->api('patch', "api/invoices/{$invoice['id']}/status", ['status' => 'unpaid'])->assertStatus(200);
        $this->assertCount(1, $this->receipts());
        $this->assertSame('paid', $this->json($this->api('get', "api/invoices/{$invoice['id']}"))['status']);
    }

    public function testTheLinkedReceiptCannotBeEditedOrDeletedOnItsOwn(): void
    {
        $this->sell(['paymentMode' => 'cash', 'invoiceNumber' => '42']);
        $receipt = $this->receipts()[0];
        $message = 'This receipt was made by a cash / bank sale. Change or delete invoice 42 instead.';

        $this->assertApiError(409, $message, fn () => $this->api('delete', "api/receipts/{$receipt['id']}"));
        $this->assertApiError(409, $message, fn () => $this->api('put', "api/receipts/{$receipt['id']}", $this->receiptBody($this->party, ['amount' => 1])));
    }

    public function testBankSaleNeedsOneOfYourBankAccounts(): void
    {
        $this->testDb->table('companies')->insert(['name' => 'Other', 'state_code' => '03']);
        $foreign = $this->addBankAccount('Not yours', 0, (int) $this->testDb->insertID());

        $this->assertApiError(400, 'Please fix the highlighted fields.',
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['paymentMode' => 'bank', 'paymentBankAccountId' => $foreign])),
            ['paymentBankAccountId' => 'Choose one of your bank accounts.']);
        $this->assertApiError(400, 'Please fix the highlighted fields.',
            fn () => $this->api('post', 'api/invoices', $this->invoiceBody($this->party, ['paymentMode' => 'upi'])),
            ['paymentMode' => 'Choose credit, cash or bank.']);
        $this->assertSame(0, $this->testDb->table('invoices')->countAllResults());
    }

    public function testCashPurchaseRecordsAPaymentThatFollowsTheBill(): void
    {
        $purchase = $this->buy(['paymentMode' => 'cash', 'purchaseNumber' => 'B-7']);
        $this->assertSame('cash', $purchase['paymentMode']);

        $payments = $this->json($this->api('get', 'api/payments'));
        $this->assertCount(1, $payments);
        $this->assertEquals(['cash', 300.0, $purchase['id'], 'B-7', 'Bill B-7'], [
            $payments[0]['mode'], $payments[0]['amount'], $payments[0]['purchaseId'], $payments[0]['purchaseNumber'], $payments[0]['reference'],
        ]);
        $this->assertEqualsWithDelta(0, $this->partyBalance(), 0.001);
        $this->assertEqualsWithDelta(-300, $this->books()['cash'], 0.001);

        $this->assertApiError(409, 'This payment was made by a cash / bank purchase. Change or delete purchase B-7 instead.',
            fn () => $this->api('delete', "api/payments/{$payments[0]['id']}"));

        $this->api('put', "api/purchases/{$purchase['id']}", [
            'clientId' => $this->party, 'purchaseNumber' => 'B-7', 'purchaseDate' => '2026-12-05', 'note' => null,
            'paymentMode' => 'bank', 'paymentBankAccountId' => $this->bank, 'lines' => [$this->line(120)],
        ])->assertStatus(200);
        $this->assertEqualsWithDelta(-120, $this->books()["bank-{$this->bank}"], 0.001);

        $this->api('delete', "api/purchases/{$purchase['id']}")->assertStatus(204);
        $this->assertSame([], $this->json($this->api('get', 'api/payments')));
    }

    public function testOldClientsWithoutPaymentModeStillGetCredit(): void
    {
        $purchase = $this->buy();

        $this->assertSame('credit', $purchase['paymentMode']);
        $this->assertSame([], $this->json($this->api('get', 'api/payments')));
        $this->assertEqualsWithDelta(-300, $this->partyBalance(), 0.001);
    }
}
