import { ChangeDetectionStrategy, Component, computed, effect, input, signal } from '@angular/core';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { BankAccount, PaymentMode } from '../../../core/data/models';

/**
 * "Payment" on a sale or purchase: Credit (pay later), Cash, or Bank with the account it went into / came from.
 * Cash and bank record a receipt (sale) or payment (purchase) for the full amount on the bill's date.
 */
@Component({
  selector: 'app-payment-mode-field',
  imports: [ReactiveFormsModule],
  templateUrl: './payment-mode-field.html',
  styleUrl: './payment-mode-field.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PaymentModeField {
  readonly mode = input.required<FormControl<PaymentMode>>();
  readonly bankAccount = input.required<FormControl<number | null>>();
  readonly bankAccounts = input<BankAccount[]>([]);
  // 'sale' → "received", 'purchase' → "paid".
  readonly kind = input<'sale' | 'purchase'>('sale');
  readonly idPrefix = input('pay');

  protected readonly options: { value: PaymentMode; label: string }[] = [
    { value: 'credit', label: 'Credit' },
    { value: 'cash', label: 'Cash' },
    { value: 'bank', label: 'Bank' },
  ];
  // The control's value, kept as a signal for the template.
  protected readonly current = signal<PaymentMode>('credit');

  protected readonly hint = computed(() => {
    const done = this.kind() === 'sale' ? 'received' : 'paid';
    const entry = this.kind() === 'sale' ? 'receipt' : 'payment';
    if (this.current() === 'credit') return `To be ${done} later; shows in the party's balance.`;
    return `Full amount ${done} by ${this.current()} on the bill date; a ${entry} is recorded with it.`;
  });

  constructor() {
    effect((onCleanup) => {
      const mode = this.mode();
      const sub = mode.valueChanges.subscribe(() => this.sync());
      this.sync();
      onCleanup(() => sub.unsubscribe());
    });
    // Accounts usually arrive after the form: pick the primary one then too.
    effect(() => {
      this.bankAccounts();
      this.sync();
    });
  }

  // Follow the control; "Bank" with no account chosen takes the primary (first) account.
  private sync(): void {
    const mode = this.mode().value;
    this.current.set(mode);
    const accounts = this.bankAccounts();
    if (mode === 'bank' && this.bankAccount().value === null && accounts.length) {
      this.bankAccount().setValue(accounts[0].id);
    }
  }
}
