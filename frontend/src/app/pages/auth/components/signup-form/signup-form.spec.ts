import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { vi } from 'vitest';
import { SignupForm } from './signup-form';

const details = { company: 'Sharma Traders', username: 'sharma', email: 'owner@example.com', phone: '9876543210', password: 'Str0ng!Passw0rd' };

describe('SignupForm email code', () => {
  let http: HttpTestingController;

  function render() {
    TestBed.configureTestingModule({ imports: [SignupForm], providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    http = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(SignupForm);
    fixture.detectChanges();
    const el = fixture.nativeElement as HTMLElement;
    const set = (id: string, value: string) => {
      const input = el.querySelector<HTMLInputElement>(`#${id}`)!;
      input.value = value;
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    };
    // The form on show: the code form while it is there, else the details form.
    const submit = () => {
      const forms = Array.from(el.querySelectorAll('form'));
      (forms.find((f) => f.querySelector('#signup-code')) ?? forms[0]).dispatchEvent(new Event('submit'));
      fixture.detectChanges();
    };
    // Fills step 1 and asks for the code.
    const toCodeStep = () => {
      for (const [field, value] of Object.entries(details)) set(`signup-${field}`, value);
      el.querySelector<HTMLInputElement>('#signup-terms')!.click();
      fixture.detectChanges();
      submit();
      const req = http.expectOne('/api/auth/signup/code');
      expect(req.request.body).toEqual({ ...details, name: 'Sharma Traders' });
      req.flush({ message: 'sent', expiresInMinutes: 10 });
      fixture.detectChanges();
    };
    return { fixture, el, set, submit, toCodeStep };
  }

  afterEach(() => http.verify());

  it('emails a code first, then creates the account with it', () => {
    const { el, set, submit, toCodeStep } = render();
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigateByUrl').mockResolvedValue(true);
    toCodeStep();
    expect(el.textContent).toContain('owner@example.com');

    set('signup-code', '123456');
    submit();
    const req = http.expectOne('/api/auth/signup');
    expect(req.request.body).toEqual({ ...details, name: 'Sharma Traders', code: '123456' });
    req.flush({ token: 't', user: { id: 1, name: 'Sharma Traders', username: 'sharma' } });
    expect(navigate).toHaveBeenCalledWith('/dashboard');
  });

  it('shows a wrong code under the code field', () => {
    const { fixture, el, set, submit, toCodeStep } = render();
    toCodeStep();
    set('signup-code', '000000');
    submit();
    http.expectOne('/api/auth/signup').flush(
      { message: 'Please fix the highlighted fields.', errors: { code: 'Wrong code. 4 tries left.' } },
      { status: 400, statusText: 'Bad Request' },
    );
    fixture.detectChanges();
    expect(el.querySelector('#signup-code-hint')?.textContent).toContain('Wrong code. 4 tries left.');
  });

  it('needs six digits before calling the server', () => {
    const { el, set, submit, toCodeStep } = render();
    toCodeStep();
    set('signup-code', '12a');
    submit();
    http.expectNone('/api/auth/signup');
    expect(el.querySelector('#signup-code-hint')?.textContent).toContain('Enter the 6-digit code');
  });

  it('goes back to the details when the username was taken meanwhile', () => {
    const { fixture, el, set, submit, toCodeStep } = render();
    toCodeStep();
    set('signup-code', '123456');
    submit();
    http.expectOne('/api/auth/signup').flush(
      { message: 'That username is already taken.', errors: { username: 'That username is already taken.' } },
      { status: 409, statusText: 'Conflict' },
    );
    fixture.detectChanges();
    expect(el.querySelector('#signup-code')).toBeNull();
    expect(el.querySelector<HTMLElement>('#signup-username')!.closest('[hidden]')).toBeNull();
    expect(el.querySelector('#signup-username-error')?.textContent).toContain('That username is already taken.');
  });

  it('waits a minute before another code can be sent', () => {
    const { el, toCodeStep } = render();
    toCodeStep();
    const resend = Array.from(el.querySelectorAll<HTMLButtonElement>('.code-actions .link')).find((b) => b.textContent?.includes('Resend'))!;
    expect(resend.disabled).toBe(true);
    expect(resend.textContent).toContain('Resend code in 60s');
  });
});
