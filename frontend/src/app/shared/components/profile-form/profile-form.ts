import { Component, OnInit, inject, output, signal } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { toApiError } from '../../../core/api/api-error';
import { AuthService } from '../../../core/auth/auth.service';
import { ToastService } from '../../../core/ui/toast.service';

type Field = 'name' | 'username' | 'email' | 'phone' | 'emailCode';

// Same rules as the backend (auth.validation.js profileSchema); the backend has the final say.
const MESSAGES: Record<Field, Record<string, string>> = {
  name: { required: 'Name is required.', maxlength: 'Name is too long.' },
  username: {
    required: 'Username is required.',
    pattern: 'Use 3–30 letters, numbers, dots or underscores, with at least one letter or number.',
  },
  email: {
    required: 'Email is required.',
    email: 'Enter a valid email address.',
    pattern: 'Enter a valid email address (English letters, numbers and symbols only).',
    maxlength: 'Email is too long.',
  },
  emailCode: { pattern: 'Enter the 6-digit code we emailed you.' },
  phone: {
    required: 'Phone number is required.',
    pattern: 'Enter a valid phone number (10–15 digits).',
  },
};

// Edit the logged-in user's own details. Emits when saved; the parent closes its modal.
@Component({
  selector: 'app-profile-form',
  imports: [ReactiveFormsModule],
  templateUrl: './profile-form.html',
  styleUrl: './profile-form.scss',
})
export class ProfileForm implements OnInit {
  private readonly auth = inject(AuthService);
  private readonly toast = inject(ToastService);

  readonly saved = output();
  readonly cancelled = output();
  readonly passwordRequested = output();

  protected readonly form = inject(NonNullableFormBuilder).group({
    name: ['', [Validators.required, Validators.maxLength(100)]],
    username: ['', [Validators.required, Validators.pattern(/^(?=[._]*[A-Za-z0-9])[A-Za-z0-9._]{3,30}$/)]],
    // Same as the server: plain ASCII (no look-alike letters).
    email: ['', [Validators.required, Validators.email, Validators.pattern(/^\s*[\x21-\x7E]+\s*$/), Validators.maxLength(254)]],
    phone: ['', [Validators.required, Validators.pattern(/^\+?(?:[\s-]*\d){10,15}[\s-]*$/)]],
    emailCode: ['', Validators.pattern(/^\s*\d{6}\s*$/)],
  });
  // Adding an email: a code is sent to it first (it proves the address is theirs).
  protected readonly codeSentTo = signal<string | null>(null);
  protected readonly sendingCode = signal(false);
  protected readonly submitted = signal(false);
  protected readonly submitting = signal(false);
  protected readonly error = signal<string | null>(null);
  // An email, once set, can't be changed; accounts made before emails were asked for add theirs once.
  protected readonly hasEmail = signal(false);

  ngOnInit(): void {
    const user = this.auth.user();
    if (user) {
      this.form.setValue({
        name: user.name,
        username: user.username,
        email: user.email ?? '',
        phone: user.phone,
        emailCode: '',
      });
      this.hasEmail.set(!!user.email);
    }
  }

  protected errorFor(field: Field): string | null {
    const control = this.form.controls[field];
    if (!control.errors || !(control.touched || this.submitted())) return null;
    if (control.errors['server']) return control.errors['server'];
    return MESSAGES[field][Object.keys(control.errors)[0]] ?? 'Please check this field.';
  }

  protected sendCode(): void {
    const email = this.form.controls.email;
    email.markAsTouched();
    if (email.invalid || this.sendingCode()) return;
    this.sendingCode.set(true);
    this.error.set(null);
    const address = email.value.trim().toLowerCase();
    this.auth.requestEmailCode(address).subscribe({
      next: ({ message }) => {
        this.sendingCode.set(false);
        this.codeSentTo.set(address);
        this.toast.success(message);
      },
      error: (err: unknown) => {
        this.sendingCode.set(false);
        this.showErrors(err);
      },
    });
  }

  private showErrors(err: unknown): void {
    const { message, fieldErrors } = toApiError(err);
    for (const [field, msg] of Object.entries(fieldErrors)) {
      this.form.get(field)?.setErrors({ server: msg });
      this.form.get(field)?.markAsTouched();
    }
    this.error.set(message);
  }

  protected submit(): void {
    this.submitted.set(true);
    if (this.form.invalid || this.submitting()) return;
    if (!this.hasEmail() && this.codeSentTo() !== this.form.controls.email.value.trim().toLowerCase()) {
      this.error.set('Send a code to your email first, then enter it below.');
      return;
    }
    if (!this.hasEmail() && !this.form.controls.emailCode.value.trim()) {
      this.form.controls.emailCode.setErrors({ server: 'Enter the 6-digit code we emailed you.' });
      return;
    }
    this.submitting.set(true);
    this.error.set(null);
    const v = this.form.getRawValue();
    const body = { name: v.name, username: v.username, email: v.email, phone: v.phone, ...(this.hasEmail() ? {} : { emailCode: v.emailCode.trim() }) };
    this.auth.updateProfile(body).subscribe({
      next: () => {
        this.toast.success('Profile updated');
        this.saved.emit();
      },
      error: (err: unknown) => {
        this.showErrors(err);
        this.submitting.set(false);
      },
    });
  }
}
