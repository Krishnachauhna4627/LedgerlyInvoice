import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { Client } from '../../../../core/data/models';
import { PaymentForm } from './payment-form';

// A party we both sell to and buy from: sale 2,000, purchase 5,000 → we owe them 3,000 (Cr, payable).
const bothWays: Client = {
  id: 7,
  name: 'Both Ways Traders',
  address: null,
  stateCode: '03',
  gstin: null,
  phone: null,
  email: null,
  openingBalance: 0,
  balance: 2000,
  debit: 2000,
  credit: 5000,
  closingBalance: -3000,
};

describe('PaymentForm current balance', () => {
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      imports: [PaymentForm],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])],
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('shows the payable balance once a vendor is picked, the same as the ledger', () => {
    const fixture = TestBed.createComponent(PaymentForm);
    fixture.detectChanges();
    http.expectOne('/api/clients').flush([bothWays]);
    http.expectOne('/api/company').flush({ bankAccounts: [] });
    http.match('/api/payments/next-number').forEach((r) => r.flush({ paymentNumber: 'PAY-1' }));
    fixture.detectChanges();

    const el = fixture.nativeElement as HTMLElement;
    expect(el.textContent).not.toContain('Current balance');

    // Same as picking the vendor in the search picker.
    (fixture.componentInstance as unknown as { form: { controls: { clientId: { setValue(v: number): void } } } }).form.controls.clientId.setValue(7);
    fixture.detectChanges();

    const hint = el.querySelector('#payment-vendor-error')?.textContent ?? '';
    expect(hint).toContain('Current balance');
    expect(hint).toContain('3,000.00 Cr');
  });
});
