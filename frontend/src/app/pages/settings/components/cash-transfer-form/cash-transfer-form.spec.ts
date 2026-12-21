import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { CashTransfer } from '../../../../core/data/models';
import { CashTransferForm } from './cash-transfer-form';

const banks = [
  { id: 11, bankName: 'HDFC', accountNo: '111', ifsc: null, openingBalance: 0 },
  { id: 12, bankName: 'SBI', accountNo: '222', ifsc: null, openingBalance: 0 },
];

describe('CashTransferForm', () => {
  let http: HttpTestingController;

  function render(transfer: CashTransfer | null = null) {
    TestBed.configureTestingModule({
      imports: [CashTransferForm],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])],
    });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(CashTransferForm);
    fixture.componentRef.setInput('transfer', transfer);
    fixture.detectChanges();
    http.expectOne('/api/company').flush({ bankAccounts: banks });
    if (!transfer) http.expectOne('/api/cash-transfers/next-number').flush({ transferNumber: '7' });
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const set = (id: string, value: string) => {
      const input = el.querySelector<HTMLInputElement | HTMLSelectElement>(`#${id}`)!;
      if (input instanceof HTMLSelectElement) {
        input.selectedIndex = Array.from(input.options).findIndex((o) => o.textContent?.trim().startsWith(value) || o.value === value);
        input.dispatchEvent(new Event('change'));
      } else {
        input.value = value;
        input.dispatchEvent(new Event('input'));
      }
      fixture.detectChanges();
    };
    const submit = () => {
      el.querySelector('form')!.dispatchEvent(new Event('submit'));
      fixture.detectChanges();
    };
    return { fixture, el, set, submit };
  }

  afterEach(() => http.verify());

  it('records cash deposited into the primary bank account', () => {
    const { el, set, submit } = render();
    expect(el.querySelector('#transfer-from')).toBeNull();
    expect(el.querySelector('label[for="transfer-to"]')?.textContent).toContain('Deposited into');
    set('transfer-amount', '2500');
    submit();
    const req = http.expectOne('/api/cash-transfers');
    expect(req.request.method).toBe('POST');
    expect(req.request.body).toMatchObject({
      transferNumber: '7',
      fromMode: 'cash',
      fromBankAccountId: null,
      toMode: 'bank',
      toBankAccountId: 11,
      amount: 2500,
    });
    req.flush({});
  });

  it('records cash withdrawn from a chosen bank account', () => {
    const { el, set, submit } = render();
    set('transfer-kind', 'withdrawal');
    expect(el.querySelector('#transfer-to')).toBeNull();
    set('transfer-from', 'SBI');
    set('transfer-amount', '400');
    submit();
    const req = http.expectOne('/api/cash-transfers');
    expect(req.request.body).toMatchObject({ fromMode: 'bank', fromBankAccountId: 12, toMode: 'cash', toBankAccountId: null, amount: 400 });
    req.flush({});
  });

  it('refuses a bank transfer to the same account without calling the server', () => {
    const { el, set, submit } = render();
    set('transfer-kind', 'transfer');
    set('transfer-amount', '100');
    submit();
    expect(el.querySelector('#transfer-to-error')?.textContent).toContain('Choose two different bank accounts.');
    http.expectNone('/api/cash-transfers');
  });

  it('edits an existing entry with PUT', () => {
    const { submit } = render({
      id: 5, transferNumber: '3', transferDate: '2026-12-10', kind: 'transfer', fromMode: 'bank', fromBankAccountId: 11,
      fromBankAccount: null, toMode: 'bank', toBankAccountId: 12, toBankAccount: null, amount: 900, reference: null,
    });
    submit();
    const req = http.expectOne('/api/cash-transfers/5');
    expect(req.request.method).toBe('PUT');
    expect(req.request.body).toMatchObject({ transferNumber: '3', fromBankAccountId: 11, toBankAccountId: 12, amount: 900 });
    req.flush({});
  });
});
