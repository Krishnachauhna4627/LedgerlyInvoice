import { Component, DestroyRef, inject, output, signal } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router } from '@angular/router';
import { toApiError } from '../../../../core/api/api-error';
import { SignupDetails } from '../../../../core/auth/auth.models';
import { AuthService } from '../../../../core/auth/auth.service';
import { NEW_PASSWORD_VALIDATORS, PASSWORD_HINT, PASSWORD_STRENGTH_MESSAGES } from '../../../../core/auth/password-rules';
import { Modal } from '../../../../shared/components/modal/modal';
import { LEGAL_TITLES, LegalContent, LegalDoc } from '../legal-content/legal-content';

type Field = 'username' | 'email' | 'phone' | 'company' | 'password' | 'acceptTerms';

// Same rules as the backend (auth.validation.js); the backend has the final say.
const MESSAGES: Record<Field, Record<string, string>> = {
  username: {
    required: 'Username is required.',
    pattern: 'Use 3–30 letters, numbers, dots or underscores, with at least one letter or number.',
  },
  email: {
    required: 'Email is required.',
    email: 'Enter a valid email address.',
    maxlength: 'Email is too long.',
  },
  phone: {
    required: 'Phone number is required.',
    pattern: 'Enter a valid phone number (10–15 digits).',
  },
  company: { required: 'Company name is required.', maxlength: 'Company name is too long.' },
  password: {
    required: 'Password is required.',
    minlength: 'Password must be at least 8 characters.',
    maxlength: 'Password is too long.',
    ...PASSWORD_STRENGTH_MESSAGES,
  },
  acceptTerms: { required: 'Please accept the Terms & Conditions and Privacy Policy.' },
};

@Component({
  selector: 'app-signup-form',
  imports: [ReactiveFormsModule, Modal, LegalContent],
  templateUrl: './signup-form.html',
  styleUrl: './signup-form.scss',
})
export class SignupForm {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);

  readonly loginRequested = output();

  protected readonly form = inject(NonNullableFormBuilder).group({
    username: ['', [Validators.required, Validators.pattern(/^(?=[._]*[A-Za-z0-9])[A-Za-z0-9._]{3,30}$/)]],
    email: ['', [Validators.required, Validators.email, Validators.maxLength(254)]],
    phone: ['', [Validators.required, Validators.pattern(/^\+?(?:[\s-]*\d){10,15}[\s-]*$/)]],
    // Also saved as the account's name (shown in the sidebar and "Welcome back"); the account's name is at most 100.
    company: ['', [Validators.required, Validators.maxLength(100)]],
    password: ['', NEW_PASSWORD_VALIDATORS],
    acceptTerms: [false, Validators.requiredTrue],
  });
  protected readonly submitted = signal(false);
  protected readonly submitting = signal(false);
  // Step 1 fills in the details and emails a code; step 2 enters the code and creates the account.
  protected readonly step = signal<'details' | 'code'>('details');
  protected readonly codeForm = inject(NonNullableFormBuilder).group({
    code: ['', [Validators.required, Validators.pattern(/^\d{6}$/)]],
  });
  protected readonly code = this.codeForm.controls.code;
  protected readonly codeSubmitted = signal(false);
  protected readonly codeError = signal<string | null>(null);
  protected readonly sentTo = signal('');
  // Seconds until another code may be asked for (the server allows one a minute).
  protected readonly resendIn = signal(0);
  private timer: ReturnType<typeof setInterval> | null = null;

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stopTimer());
  }
  protected readonly error = signal<string | null>(null);
  // Which legal document is open in the modal, if any.
  protected readonly legalDoc = signal<LegalDoc | null>(null);
  protected readonly legalTitles = LEGAL_TITLES;
  protected readonly passwordHint = PASSWORD_HINT;

  protected errorFor(field: Field): string | null {
    const control = this.form.controls[field];
    if (!control.errors || !(control.touched || this.submitted())) {
      return null;
    }
    if (control.errors['server']) {
      return control.errors['server'];
    }
    const key = Object.keys(control.errors)[0];
    return MESSAGES[field][key] ?? 'Please check this field.';
  }

  // "I agree" in the legal modal ticks the checkbox for the user.
  protected acceptLegal(): void {
    this.form.controls.acceptTerms.setValue(true);
    this.form.controls.acceptTerms.markAsTouched();
    this.legalDoc.set(null);
  }

  private details(): SignupDetails {
    const { acceptTerms, ...rest } = this.form.getRawValue();
    const company = rest.company.trim();
    return { ...rest, company, name: company };
  }

  // Step 1: check the details and email a code.
  protected submit(): void {
    this.submitted.set(true);
    if (this.form.invalid || this.submitting()) {
      return;
    }
    this.sendCode();
  }

  protected sendCode(): void {
    if (this.submitting() || this.resendIn() > 0) return;
    this.submitting.set(true);
    this.error.set(null);
    this.codeError.set(null);
    const details = this.details();
    this.auth.requestSignupCode(details).subscribe({
      next: () => {
        this.sentTo.set(details.email);
        this.step.set('code');
        this.code.reset('');
        this.codeSubmitted.set(false);
        this.submitting.set(false);
        this.startTimer();
      },
      error: (err: unknown) => this.onError(err),
    });
  }

  // Step 2: create the account with the emailed code.
  protected createAccount(): void {
    this.codeSubmitted.set(true);
    if (this.code.invalid || this.submitting()) return;
    this.submitting.set(true);
    this.codeError.set(null);
    this.auth.signup({ ...this.details(), code: this.code.value.trim() }).subscribe({
      next: () => this.router.navigateByUrl('/dashboard'),
      error: (err: unknown) => this.onError(err),
    });
  }

  // Back to the details (e.g. to fix a mistyped email); a new code is needed afterwards.
  protected changeDetails(): void {
    this.step.set('details');
    this.codeError.set(null);
  }

  protected codeMessage(): string | null {
    if (this.codeError()) return this.codeError();
    if (!this.codeSubmitted() || !this.code.errors) return null;
    return 'Enter the 6-digit code we emailed you.';
  }

  private onError(err: unknown): void {
    const { message, fieldErrors } = toApiError(err);
    this.submitting.set(false);
    if (fieldErrors['code']) {
      this.codeError.set(fieldErrors['code']);
      return;
    }
    let detailsError = false;
    for (const [field, fieldMessage] of Object.entries(fieldErrors)) {
      // The account's name is the company name here.
      const control = this.form.get(field === 'name' ? 'company' : field);
      if (control) {
        control.setErrors({ server: fieldMessage });
        detailsError = true;
      }
    }
    // A problem with the details (e.g. the username was just taken): show them again.
    if (detailsError) this.step.set('details');
    if (this.step() === 'code') this.codeError.set(message);
    else this.error.set(message);
  }

  private startTimer(): void {
    this.stopTimer();
    this.resendIn.set(60);
    this.timer = setInterval(() => {
      this.resendIn.update((s) => Math.max(s - 1, 0));
      if (this.resendIn() === 0) this.stopTimer();
    }, 1000);
  }

  private stopTimer(): void {
    if (this.timer) clearInterval(this.timer);
    this.timer = null;
  }
}
