import { TestBed } from '@angular/core/testing';
import { FormControl } from '@angular/forms';
import { BankAccount, PaymentMode } from '../../../core/data/models';
import { PaymentModeField } from './payment-mode-field';

const banks: BankAccount[] = [
  { id: 11, bankName: 'HDFC', accountNo: '111', ifsc: null, openingBalance: 0 },
  { id: 12, bankName: 'SBI', accountNo: '222', ifsc: null, openingBalance: 0 },
];

describe('PaymentModeField', () => {
  function render(accounts: BankAccount[] = banks, kind: 'sale' | 'purchase' = 'sale') {
    const mode = new FormControl<PaymentMode>('credit', { nonNullable: true });
    const bank = new FormControl<number | null>(null);
    const fixture = TestBed.createComponent(PaymentModeField);
    fixture.componentRef.setInput('mode', mode);
    fixture.componentRef.setInput('bankAccount', bank);
    fixture.componentRef.setInput('bankAccounts', accounts);
    fixture.componentRef.setInput('kind', kind);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const pick = (label: string) => {
      const radio = Array.from(el.querySelectorAll<HTMLLabelElement>('.segmented__option')).find((l) => l.textContent?.trim() === label)!;
      radio.querySelector('input')!.click();
      fixture.detectChanges();
    };
    return { mode, bank, el, pick };
  }

  it('starts on credit with no bank account list', () => {
    const { el } = render();
    expect(el.querySelector('.is-active')?.textContent?.trim()).toBe('Credit');
    expect(el.querySelector('select')).toBeNull();
    expect(el.textContent).toContain('To be received later');
  });

  it('picks the primary bank account when Bank is chosen', () => {
    const { mode, bank, el, pick } = render();
    pick('Bank');
    expect(mode.value).toBe('bank');
    expect(bank.value).toBe(11);
    expect(el.querySelector('select')).not.toBeNull();
    expect(el.textContent).toContain('a receipt is recorded');
  });

  it('records cash on a purchase as a payment', () => {
    const { mode, bank, el, pick } = render(banks, 'purchase');
    pick('Cash');
    expect(mode.value).toBe('cash');
    expect(bank.value).toBeNull();
    expect(el.textContent).toContain('Full amount paid by cash');
    expect(el.textContent).toContain('a payment is recorded');
  });

  it('warns when there is no bank account to choose', () => {
    const { el, pick } = render([]);
    pick('Bank');
    expect(el.querySelector('.hint-warn')?.textContent).toContain('No bank account saved yet');
  });
});
