import { Component, OnInit, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { AbstractControl, NonNullableFormBuilder, ReactiveFormsModule, ValidationErrors, Validators } from '@angular/forms';
import { toApiError } from '../../../core/api/api-error';
import { ClientService } from '../../../core/data/client.service';
import { Client, ClientInput, PARTY_TYPES, PartyType } from '../../../core/data/models';
import { GST_STATES, GSTIN_PATTERN, gstinChecksumValid } from '../../../core/gst/gst-states';
import { MOBILE_PATTERN, toMobileDigits } from '../../../core/ui/phone';
import { ToastService } from '../../../core/ui/toast.service';
import { maxDecimals } from '../../../core/ui/amount-validators';

type Field = 'name' | 'address' | 'stateCode' | 'gstin' | 'phone' | 'email' | 'openingAmount';

const MESSAGES: Record<Field, Record<string, string>> = {
  name: { required: 'Party name is required.', maxlength: 'Party name is too long.' },
  address: { maxlength: 'Address is too long.' },
  stateCode: { stateRequired: 'Choose a state.' },
  gstin: {
    pattern: 'Enter a valid 15-character GSTIN.',
    stateMismatch: 'GSTIN must start with the selected state code.',
    checksum: "This GSTIN's last character doesn't match. Please check it.",
  },
  phone: { pattern: 'Enter a valid 10-digit mobile number starting with 6, 7, 8 or 9.' },
  email: { email: 'Enter a valid email address.', maxlength: 'Email is too long.' },
  openingAmount: { min: "Opening balance can't be negative.", max: 'Opening balance is too large.', decimals: 'Opening balance can have at most 2 decimals.' },
};

// Customers / vendors need a state; heads take the business's own.
function stateForParties(control: AbstractControl): ValidationErrors | null {
  return control.parent?.get('partyType')?.value === 'party' && !control.value ? { stateRequired: true } : null;
}

// Same rules as the server: optional, 15-char format, first two digits = state code.
function gstinValidator(control: AbstractControl): ValidationErrors | null {
  const value = String(control.value ?? '').trim().toUpperCase();
  if (!value) return null;
  if (!GSTIN_PATTERN.test(value)) return { pattern: true };
  if (!gstinChecksumValid(value)) return { checksum: true };
  const stateCode = control.parent?.get('stateCode')?.value;
  return stateCode && !value.startsWith(stateCode) ? { stateMismatch: true } : null;
}

// Add / edit a saved client. Emits the saved client; the parent closes its modal.
@Component({
  selector: 'app-client-form',
  imports: [ReactiveFormsModule],
  templateUrl: './client-form.html',
  styleUrl: './client-form.scss',
})
export class ClientForm implements OnInit {
  private readonly clients = inject(ClientService);
  private readonly toast = inject(ToastService);

  readonly client = input<Client | null>(null);
  // Which kinds may be created here: the invoice / purchase editors allow only customers / vendors.
  readonly types = input<PartyType[]>(['party', 'expense', 'income']);
  readonly saved = output<Client>();
  readonly cancelled = output();

  protected readonly states = GST_STATES;
  protected readonly partyTypes = PARTY_TYPES;
  private readonly fb = inject(NonNullableFormBuilder);
  protected readonly form = this.fb.group({
    partyType: this.fb.control<PartyType>('party'),
    name: ['', [Validators.required, Validators.maxLength(150)]],
    address: ['', Validators.maxLength(1000)],
    stateCode: ['', stateForParties],
    gstin: ['', gstinValidator],
    phone: ['', Validators.pattern(MOBILE_PATTERN)],
    email: ['', [Validators.email, Validators.maxLength(254)]],
    // Stored as one signed number (due = positive); entered as an amount plus Due / Advance.
    openingAmount: [0 as number | null, [Validators.min(0), Validators.max(9_999_999_999), maxDecimals(2)]],
    openingType: this.fb.control<'due' | 'advance'>('due'),
  });
  protected readonly submitted = signal(false);
  protected readonly submitting = signal(false);
  protected readonly error = signal<string | null>(null);

  constructor() {
    // The GSTIN check depends on the state, so re-run it when the state changes.
    this.form.controls.stateCode.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.form.controls.gstin.updateValueAndValidity());
    this.form.controls.partyType.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe((type) => {
        this.isHead.set(type !== 'party');
        this.form.controls.stateCode.updateValueAndValidity();
      });
  }

  // Expense / income heads: just a name (and opening balance); no GST or contact details.
  protected readonly isHead = signal(false);

  ngOnInit(): void {
    const c = this.client();
    if (!c) this.form.controls.partyType.setValue(this.types()[0]);
    if (c) {
      this.form.setValue({
        partyType: c.partyType ?? 'party',
        name: c.name,
        address: c.address ?? '',
        stateCode: c.stateCode,
        gstin: c.gstin ?? '',
        phone: c.phone ?? '',
        email: c.email ?? '',
        openingAmount: Math.abs(c.openingBalance),
        openingType: c.openingBalance < 0 ? 'advance' : 'due',
      });
    }
  }

  protected onPhoneInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    const digits = toMobileDigits(input.value);
    if (digits !== input.value) {
      input.value = digits;
      this.form.controls.phone.setValue(digits);
    }
  }

  protected errorFor(field: Field): string | null {
    const control = this.form.controls[field];
    if (!control.errors || !(control.touched || this.submitted())) return null;
    if (control.errors['server']) return control.errors['server'];
    return MESSAGES[field][Object.keys(control.errors)[0]] ?? 'Please check this field.';
  }

  protected submit(): void {
    this.submitted.set(true);
    const head = this.form.controls.partyType.value !== 'party';
    // A head keeps only its name (and state): fields hidden for it mustn't block saving.
    const invalid = head ? this.form.controls.name.invalid || this.form.controls.stateCode.invalid : this.form.invalid;
    if (invalid || this.submitting()) return;
    const v = this.form.getRawValue();
    const input: ClientInput = {
      partyType: v.partyType,
      name: v.name.trim(),
      // A head keeps only its name; the server gives it the business's state.
      address: head ? null : v.address.trim() || null,
      stateCode: v.stateCode || null,
      gstin: head ? null : v.gstin.trim().toUpperCase() || null,
      phone: head ? null : v.phone || null,
      email: head ? null : v.email.trim().toLowerCase() || null,
      openingBalance: (v.openingType === 'advance' ? -1 : 1) * (Number(v.openingAmount) || 0),
    };
    const existing = this.client();
    this.submitting.set(true);
    this.error.set(null);
    (existing ? this.clients.update(existing.id, input) : this.clients.create(input)).subscribe({
      next: (client) => {
        const what = head ? (v.partyType === 'expense' ? 'Expense head' : 'Income head') : 'Party';
        this.toast.success(existing ? `${what} updated` : `${what} added`);
        this.saved.emit(client);
      },
      error: (err: unknown) => {
        const { message, fieldErrors } = toApiError(err);
        for (const [field, msg] of Object.entries(fieldErrors)) {
          this.form.get(field === 'openingBalance' ? 'openingAmount' : field)?.setErrors({ server: msg });
        }
        this.error.set(message);
        this.submitting.set(false);
      },
    });
  }
}
