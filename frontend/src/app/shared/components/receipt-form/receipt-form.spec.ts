import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { Client } from '../../../core/data/models';
import { ReceiptForm } from './receipt-form';

// A party we both sell to and buy from: sale 10,000, purchase 4,000.
// `balance` (customer side only) is 10,000; the real party balance is 6,000 Dr.
const bothWays: Client = {
  id: 7,
  name: 'Both Ways Traders',
  address: null,
  stateCode: '03',
  gstin: null,
  phone: null,
  email: null,
  openingBalance: 0,
  balance: 10000,
  debit: 10000,
  credit: 4000,
  closingBalance: 6000,
};

describe('ReceiptForm current balance', () => {
  let http: HttpTestingController;

  function render(client: Client) {
    TestBed.configureTestingModule({
      imports: [ReceiptForm],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(ReceiptForm);
    fixture.componentRef.setInput('clientId', client.id);
    fixture.detectChanges();
    http.expectOne('/api/clients').flush([client]);
    http.expectOne('/api/company').flush({ bankAccounts: [] });
    http.expectOne('/api/receipts/next-number').flush({ receiptNumber: 'RCT-1' });
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  afterEach(() => http.verify());

  it('shows the party closing balance (sales and purchases), the same as the ledger', () => {
    const hint = render(bothWays).querySelector('#receipt-client-error')?.textContent ?? '';
    expect(hint).toContain('6,000.00 Dr');
    expect(hint).not.toContain('10,000');
  });

  it('shows Cr when we owe the party (purchases more than sales)', () => {
    const hint = render({ ...bothWays, balance: 2000, debit: 2000, credit: 5000, closingBalance: -3000 })
      .querySelector('#receipt-client-error')?.textContent ?? '';
    expect(hint).toContain('3,000.00 Cr');
  });
});
