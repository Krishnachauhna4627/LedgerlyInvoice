import { Component, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { toApiError } from '../../../../core/api/api-error';
import { CashTransferService } from '../../../../core/data/cash-transfer.service';
import { CompanyService } from '../../../../core/data/company.service';
import { BankAccount, CashTransfer, CashTransferInput, CashTransferKind } from '../../../../core/data/models';
import { bankAccountLabel } from '../../../../core/receipts/receipt-labels';
import { todayIso } from '../../../../core/ui/dates';
import { ToastService } from '../../../../core/ui/toast.service';

type Field = 'transferNumber' | 'transferDate' | 'kind' | 'fromBankAccountId' | 'toBankAccountId' | 'amount' | 'reference';

const MESSAGES: Record<Field, Record<string, string>> = {
  transferNumber: { required: 'Voucher No. is required.', maxlength: 'Voucher No. is too long.' },
  transferDate: { required: 'Date is required.' },
  kind: { required: 'Choose what happened.' },
  fromBankAccountId: { required: 'Choose a bank account.' },
  toBankAccountId: { required: 'Choose a bank account.', same: 'Choose two different bank accounts.' },
  amount: { required: 'Amount is required.', min: 'Amount must be more than 0.', max: 'Amount is too large.' },
  reference: { maxlength: 'Narration is too long.' },
};

export const CASH_TRANSFER_KINDS: { value: CashTransferKind; label: string }[] = [
  { value: 'deposit', label: 'Cash deposited into bank' },
  { value: 'withdrawal', label: 'Cash withdrawn from bank' },
  { value: 'transfer', label: 'Bank to bank transfer' },
];

// Record / edit a contra entry: cash deposited into a bank, cash withdrawn from a bank, or bank to bank.
// Emits the saved entry; the parent closes its modal.
@Component({
  selector: 'app-cash-transfer-form',
  imports: [ReactiveFormsModule],
  templateUrl: './cash-transfer-form.html',
  styleUrl: './cash-transfer-form.scss',
})
export class CashTransferForm implements OnInit {
  private readonly transfers = inject(CashTransferService);
  private readonly toast = inject(ToastService);

  readonly transfer = input<CashTransfer | null>(null);
  readonly saved = output<CashTransfer>();
  readonly cancelled = output();
  // "Business Details" link when there is no bank account yet: the parent switches to that tab.
  readonly addBank = output();

  protected readonly kinds = CASH_TRANSFER_KINDS;
  protected readonly bankAccounts = signal<BankAccount[]>([]);
  protected readonly bankAccountLabel = (a: BankAccount) => bankAccountLabel(a) ?? a.ifsc ?? `Account ${a.id}`;
  protected readonly form = inject(NonNullableFormBuilder).group({
    transferNumber: ['', [Validators.required, Validators.maxLength(40)]],
    transferDate: [todayIso(), Validators.required],
    kind: ['deposit' as CashTransferKind, Validators.required],
    fromBankAccountId: [null as number | null],
    toBankAccountId: [null as number | null],
    amount: [null as number | null, [Validators.required, Validators.min(0.01), Validators.max(999_999_999_999.99)]],
    reference: ['', Validators.maxLength(100)],
  });
  private readonly kind = toSignal(this.form.controls.kind.valueChanges, { initialValue: this.form.controls.kind.value });
  // Which bank account pickers the chosen kind needs.
  protected readonly needsFrom = computed(() => this.kind() !== 'deposit');
  protected readonly needsTo = computed(() => this.kind() !== 'withdrawal');
  protected readonly submitted = signal(false);
  protected readonly submitting = signal(false);
  protected readonly error = signal<string | null>(null);

  constructor() {
    inject(CompanyService)
      .get()
      .subscribe({
        next: (company) => {
          this.bankAccounts.set(company.bankAccounts);
          // A new entry uses the primary account unless the user picks another.
          const primary = company.bankAccounts[0]?.id ?? null;
          for (const control of [this.form.controls.fromBankAccountId, this.form.controls.toBankAccountId]) {
            if (!this.transfer() && control.value === null && !control.dirty) control.setValue(primary);
          }
        },
      });
  }

  ngOnInit(): void {
    const t = this.transfer();
    if (t) {
      this.form.setValue({
        transferNumber: t.transferNumber,
        transferDate: t.transferDate,
        kind: t.kind,
        fromBankAccountId: t.fromBankAccountId,
        toBankAccountId: t.toBankAccountId,
        amount: t.amount,
        reference: t.reference ?? '',
      });
    } else {
      // Suggest the next number; the user can still change it.
      this.transfers.nextNumber().subscribe({
        next: ({ transferNumber }) => {
          if (!this.form.controls.transferNumber.value) this.form.controls.transferNumber.setValue(transferNumber);
        },
      });
    }
  }

  protected errorFor(field: Field): string | null {
    const control = this.form.controls[field];
    const errors = control.errors ?? this.localErrors(field);
    if (!errors || !(control.touched || this.submitted())) return null;
    if (errors['server']) return errors['server'];
    return MESSAGES[field][Object.keys(errors)[0]] ?? 'Please check this field.';
  }

  // The bank pickers are required only for the kinds that use them (checked here, not as validators).
  private localErrors(field: Field): Record<string, true> | null {
    const v = this.form.getRawValue();
    if (field === 'fromBankAccountId' && this.needsFrom() && v.fromBankAccountId === null) return { required: true };
    if (field === 'toBankAccountId' && this.needsTo()) {
      if (v.toBankAccountId === null) return { required: true };
      if (v.kind === 'transfer' && v.fromBankAccountId !== null && Number(v.fromBankAccountId) === Number(v.toBankAccountId)) return { same: true };
    }
    return null;
  }

  protected submit(): void {
    this.submitted.set(true);
    if (this.form.invalid || this.localErrors('fromBankAccountId') || this.localErrors('toBankAccountId') || this.submitting()) return;
    const v = this.form.getRawValue();
    const fromMode = v.kind === 'deposit' ? 'cash' : 'bank';
    const toMode = v.kind === 'withdrawal' ? 'cash' : 'bank';
    const input: CashTransferInput = {
      transferNumber: v.transferNumber.trim(),
      transferDate: v.transferDate,
      fromMode,
      fromBankAccountId: fromMode === 'bank' ? Number(v.fromBankAccountId) : null,
      toMode,
      toBankAccountId: toMode === 'bank' ? Number(v.toBankAccountId) : null,
      amount: Number(v.amount),
      reference: v.reference.trim() || null,
    };
    const existing = this.transfer();
    this.submitting.set(true);
    this.error.set(null);
    (existing ? this.transfers.update(existing.id, input) : this.transfers.create(input)).subscribe({
      next: (saved) => {
        this.toast.success(existing ? 'Entry updated' : `Voucher ${saved.transferNumber} saved`);
        this.saved.emit(saved);
      },
      error: (err: unknown) => {
        const { message, fieldErrors } = toApiError(err);
        for (const [field, msg] of Object.entries(fieldErrors)) {
          // "fromMode" / "toMode" problems are about the accounts chosen.
          const control = this.form.get(field === 'toMode' ? 'toBankAccountId' : field === 'fromMode' ? 'kind' : field);
          control?.setErrors({ server: msg });
          control?.markAsTouched();
        }
        this.error.set(message);
        this.submitting.set(false);
      },
    });
  }
}
