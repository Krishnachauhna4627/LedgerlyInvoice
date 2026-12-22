import { Component, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { AbstractControl, NonNullableFormBuilder, ReactiveFormsModule, ValidationErrors, Validators } from '@angular/forms';
import { toApiError } from '../../../../core/api/api-error';
import { openingAmountMessage, openingAmountValidator } from '../../../../core/ui/amount-validators';
import { CompanyService } from '../../../../core/data/company.service';
import { BankAccountInput, CashBankAccount, Company } from '../../../../core/data/models';
import { companyInput } from '../../cash-bank-accounts';

const IFSC_PATTERN = /^[A-Z]{4}0[A-Z0-9]{6}$/;

function ifscValidator(control: AbstractControl): ValidationErrors | null {
  const value = String(control.value ?? '').trim().toUpperCase();
  return value && !IFSC_PATTERN.test(value) ? { pattern: true } : null;
}

// Edit cash in hand (its opening balance) or a bank account (name, number, IFSC, opening balance) from the
// Ledgers page. These live in Business Details, so saving sends the whole company back with only this changed.
@Component({
  selector: 'app-cash-bank-form',
  imports: [ReactiveFormsModule],
  templateUrl: './cash-bank-form.html',
  styleUrl: './cash-bank-form.scss',
})
export class CashBankForm implements OnInit {
  private readonly companyService = inject(CompanyService);
  private readonly fb = inject(NonNullableFormBuilder);

  readonly company = input.required<Company>();
  // The account to edit; null adds a new bank account.
  readonly account = input<CashBankAccount | null>(null);
  readonly saved = output<Company>();
  readonly cancelled = output();

  protected readonly isCash = computed(() => this.account()?.type === 'cash');
  protected readonly submitted = signal(false);
  protected readonly submitting = signal(false);
  protected readonly error = signal<string | null>(null);

  protected readonly form = this.fb.group({
    bankName: ['', Validators.maxLength(100)],
    accountNo: ['', Validators.maxLength(34)],
    ifsc: ['', ifscValidator],
    openingBalance: this.fb.control<number | null>(0, openingAmountValidator),
    primary: [false],
  });

  ngOnInit(): void {
    const c = this.company();
    const a = this.account();
    if (a?.type === 'cash') {
      this.form.patchValue({ openingBalance: c.cashOpeningBalance ?? 0 });
      return;
    }
    const bank = c.bankAccounts.find((b) => b.id === a?.bankAccountId);
    this.form.patchValue({
      bankName: bank?.bankName ?? '',
      accountNo: bank?.accountNo ?? '',
      ifsc: bank?.ifsc ?? '',
      openingBalance: bank?.openingBalance ?? 0,
      primary: !!bank && c.bankAccounts[0]?.id === bank.id,
    });
  }

  protected errorFor(field: 'bankName' | 'accountNo' | 'ifsc' | 'openingBalance'): string | null {
    const control = this.form.controls[field];
    if (!control.errors || !(control.touched || this.submitted())) return null;
    if (field === 'openingBalance') return openingAmountMessage(control.errors);
    if (control.errors['server']) return control.errors['server'];
    if (field === 'ifsc') return 'Enter a valid 11-character IFSC (e.g. HDFC0001234).';
    return field === 'bankName' ? 'Bank name is too long.' : 'Account number is too long.';
  }

  // The server checks the whole company: errors on this account or amount go on its fields; any other (an older
  // GSTIN, state or another account that no longer passes the checks) can only be fixed in Business Details.
  private showErrors(apiError: { message: string; fieldErrors: Record<string, string> }, index: number): void {
    const elsewhere: string[] = [];
    for (const [key, message] of Object.entries(apiError.fieldErrors)) {
      const mine = key.match(/^bankAccounts\.(\d+)\.(bankName|accountNo|ifsc|openingBalance)$/);
      const field = key === 'cashOpeningBalance' && this.isCash() ? 'openingBalance' : mine && Number(mine[1]) === index ? mine[2] : null;
      if (field) {
        const control = this.form.get(field);
        control?.setErrors({ ...(control.errors ?? {}), server: message });
        control?.markAsTouched();
      } else {
        elsewhere.push(message);
      }
    }
    this.error.set(
      elsewhere.length ? `Fix these in Business Details first: ${elsewhere.join(' ')}` : apiError.message,
    );
  }

  protected submit(): void {
    this.submitted.set(true);
    if (this.form.invalid || this.submitting()) return;
    const v = this.form.getRawValue();
    const blank = (s: string) => s.trim() || null;
    const opening = Number(v.openingBalance) || 0;
    const c = this.company();
    let cashOpening = c.cashOpeningBalance ?? 0;
    let accounts: BankAccountInput[] = c.bankAccounts.map((b) => ({ ...b }));
    let edited: BankAccountInput | null = null;

    if (this.isCash()) {
      cashOpening = opening;
    } else {
      const row: BankAccountInput = {
        id: this.account()?.bankAccountId ?? null,
        bankName: blank(v.bankName),
        accountNo: blank(v.accountNo),
        ifsc: blank(v.ifsc)?.toUpperCase() ?? null,
        openingBalance: opening,
      };
      edited = row;
      if (!row.bankName && !row.accountNo && !row.ifsc) {
        this.error.set('Enter the bank name, account number or IFSC.');
        return;
      }
      const index = accounts.findIndex((b) => b.id !== null && b.id === row.id);
      if (index >= 0) accounts[index] = row;
      else accounts.push(row);
      // The first account is the primary one, printed on invoices.
      if (v.primary) accounts = [row, ...accounts.filter((b) => b !== row)];
    }

    this.submitting.set(true);
    this.error.set(null);
    this.companyService.update(companyInput(c, accounts, cashOpening)).subscribe({
      next: (company) => {
        this.submitting.set(false);
        this.saved.emit(company);
      },
      error: (err: unknown) => {
        this.showErrors(toApiError(err), edited === null ? -1 : accounts.indexOf(edited));
        this.submitting.set(false);
      },
    });
  }
}
