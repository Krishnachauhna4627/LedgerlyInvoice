import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { Client, Ledger } from '../../core/data/models';
import { ClientLedger } from './client-ledger';

const party = (closingBalance: number, balance: number): Client => ({
  id: 7,
  name: 'Both Ways Traders',
  address: null,
  stateCode: '03',
  gstin: null,
  phone: null,
  email: null,
  openingBalance: 0,
  balance,
  debit: 0,
  credit: 0,
  closingBalance,
});

const ledgerOf = (client: Client): Ledger =>
  ({
    client,
    from: null,
    to: null,
    openingBalance: 0,
    entries: [],
    totals: { sales: 0, receipts: 0, purchases: 0, payments: 0, debit: 0, credit: 0, closingBalance: client.closingBalance },
  }) as unknown as Ledger;

describe('ClientLedger "Record Receipt" prefill', () => {
  let http: HttpTestingController;

  // dueAmount() is what the page passes to <app-receipt-form [amount]>.
  function dueAmountFor(client: Client): number | null {
    TestBed.configureTestingModule({
      imports: [ClientLedger],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: '7' }) } } },
      ],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(ClientLedger);
    http.expectOne('/api/company').flush({ bankAccounts: [] });
    http.expectOne((r) => r.url === '/api/clients/7/ledger').flush(ledgerOf(client));
    return (fixture.componentInstance as unknown as { dueAmount(): number | null }).dueAmount();
  }

  afterEach(() => http.verify());

  it('uses the party balance net of purchases (sale 10,000 − purchase 4,000)', () => {
    expect(dueAmountFor(party(6000, 10000))).toBe(6000);
  });

  it('leaves the amount empty when we owe the party (Cr)', () => {
    expect(dueAmountFor(party(-3000, 2000))).toBeNull();
  });
});
