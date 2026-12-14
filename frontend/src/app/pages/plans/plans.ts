import { DatePipe } from '@angular/common';
import { Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { toApiError } from '../../core/api/api-error';
import { SubscriptionService } from '../../core/data/subscription.service';
import { Plan } from '../../core/data/models';
import { ToastService } from '../../core/ui/toast.service';
import { Icon } from '../../shared/components/icon/icon';
import { Modal } from '../../shared/components/modal/modal';
import { PageHeader } from '../../shared/components/page-header/page-header';
import { PlanBadge } from '../../shared/components/plan-badge/plan-badge';
import { InrPipe } from '../../shared/pipes/inr.pipe';

// /plans — the company's plan. A company that has never chosen one is sent here (planGuard) and must
// start the free month or buy a plan before using the rest of the app. Admin accounts need no plan.
@Component({
  selector: 'app-plans-page',
  imports: [DatePipe, Icon, Modal, PageHeader, PlanBadge, InrPipe],
  templateUrl: './plans.html',
  styleUrl: './plans.scss',
})
export class Plans {
  private readonly subscriptions = inject(SubscriptionService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly toast = inject(ToastService);

  protected readonly overview = this.subscriptions.overview;
  protected readonly loading = signal(true);
  protected readonly loadError = signal<string | null>(null);
  protected readonly starting = signal(false);
  protected readonly startError = signal<string | null>(null);
  // Code of the plan being bought (waiting for the server, then leaving for PayU).
  protected readonly buying = signal<string | null>(null);

  // Demo mode (PayU not set up yet): the card form for this plan. The card details are only checked here
  // and never sent anywhere; paying starts the plan with no real charge.
  protected readonly demoPlan = signal<Plan | null>(null);
  protected readonly card = signal({ number: '', name: '', expiry: '', cvv: '' });
  protected readonly cardTouched = signal(false);
  protected readonly demoPaying = signal(false);
  protected readonly demoError = signal<string | null>(null);
  protected readonly cardErrors = computed(() => {
    const c = this.card();
    const digits = c.number.replace(/\D/g, '');
    const errors: Partial<Record<'number' | 'name' | 'expiry' | 'cvv', string>> = {};
    if (digits.length < 12 || digits.length > 19 || !luhn(digits)) errors.number = 'Enter a valid card number.';
    if (c.name.trim().length < 2) errors.name = 'Enter the name on the card.';
    const m = /^(\d{2})\s*\/\s*(\d{2})$/.exec(c.expiry.trim());
    if (!m || +m[1] < 1 || +m[1] > 12) {
      errors.expiry = 'Use MM/YY.';
    } else {
      const now = new Date();
      const year = 2000 + +m[2];
      if (year < now.getFullYear() || (year === now.getFullYear() && +m[1] < now.getMonth() + 1)) {
        errors.expiry = 'This card has expired.';
      }
    }
    if (!/^\d{3,4}$/.test(c.cvv)) errors.cvv = 'Enter the 3 or 4 digit CVV.';
    return errors;
  });

  constructor() {
    this.showPaymentResult();
    this.load();
  }

  protected buy(plan: Plan): void {
    if (this.buying()) return;
    if (this.overview()?.paymentMode === 'demo') {
      this.card.set({ number: '', name: '', expiry: '', cvv: '' });
      this.cardTouched.set(false);
      this.demoError.set(null);
      this.demoPlan.set(plan);
      return;
    }
    this.buying.set(plan.code);
    this.startError.set(null);
    this.subscriptions.checkout(plan.code).subscribe({
      // Stays "Redirecting…" while the browser leaves for PayU.
      next: (checkout) => {
        if (checkout.mode === 'payu') {
          this.subscriptions.goToPayu(checkout);
        } else {
          this.startError.set('Online payment changed on the server. Please reload the page.');
          this.buying.set(null);
        }
      },
      error: (err: unknown) => {
        this.startError.set(toApiError(err).message);
        this.buying.set(null);
      },
    });
  }

  protected setCard(field: 'number' | 'name' | 'expiry' | 'cvv', event: Event): void {
    let value = (event.target as HTMLInputElement).value;
    if (field === 'number') {
      value = value.replace(/\D/g, '').slice(0, 19).replace(/(\d{4})(?=\d)/g, '$1 ');
    } else if (field === 'expiry') {
      const d = value.replace(/\D/g, '').slice(0, 4);
      value = d.length > 2 ? `${d.slice(0, 2)}/${d.slice(2)}` : d;
    } else if (field === 'cvv') {
      value = value.replace(/\D/g, '').slice(0, 4);
    }
    (event.target as HTMLInputElement).value = value;
    this.card.update((c) => ({ ...c, [field]: value }));
  }

  protected closeDemo(): void {
    if (!this.demoPaying()) this.demoPlan.set(null);
  }

  // Demo checkout: record the payment, then complete it. Only the plan is sent, never the card.
  protected payDemo(): void {
    const plan = this.demoPlan();
    if (!plan || this.demoPaying()) return;
    this.cardTouched.set(true);
    if (Object.keys(this.cardErrors()).length > 0) return;
    this.demoPaying.set(true);
    this.demoError.set(null);
    this.subscriptions.checkout(plan.code).subscribe({
      next: (checkout) => {
        if (checkout.mode !== 'demo') {
          this.demoError.set('Online payment changed on the server. Please reload the page.');
          this.demoPaying.set(false);
          return;
        }
        this.subscriptions.demoPay(checkout.paymentId).subscribe({
          next: (o) => {
            this.demoPaying.set(false);
            this.demoPlan.set(null);
            const until = o.subscription.endsAt ? ` until ${new Date(o.subscription.endsAt).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })}` : '';
            this.toast.success(`Payment received. ${plan.name} plan is active${until}. Thank you!`);
          },
          error: (err: unknown) => {
            this.demoError.set(toApiError(err).message);
            this.demoPaying.set(false);
          },
        });
      },
      error: (err: unknown) => {
        this.demoError.set(toApiError(err).message);
        this.demoPaying.set(false);
      },
    });
  }

  // PayU sends the browser back here with ?payment=paid|failed|pending (see the server's PayU callback).
  private showPaymentResult(): void {
    const result = this.route.snapshot.queryParamMap.get('payment');
    if (!result) return;
    if (result === 'paid') {
      this.toast.success('Payment received. Your plan is active. Thank you!');
    } else if (result === 'pending') {
      this.toast.success("We're confirming your payment with the bank. Your plan will update shortly.");
    } else {
      this.toast.error('The payment did not go through. If money was deducted, PayU refunds it automatically.');
    }
    this.router.navigate([], { relativeTo: this.route, queryParams: {}, replaceUrl: true });
  }

  protected load(): void {
    this.loading.set(true);
    this.loadError.set(null);
    this.subscriptions.load(true).subscribe({
      next: () => this.loading.set(false),
      error: (err: unknown) => {
        this.loadError.set(toApiError(err).message);
        this.loading.set(false);
      },
    });
  }

  protected startFree(): void {
    if (this.starting()) return;
    this.starting.set(true);
    this.startError.set(null);
    this.subscriptions.startFree().subscribe({
      next: () => {
        this.toast.success('Your free month has started. Enjoy full access!');
        this.router.navigateByUrl('/dashboard');
      },
      error: (err: unknown) => {
        this.startError.set(toApiError(err).message);
        this.starting.set(false);
      },
    });
  }

  // Price per month, to compare the longer plans.
  protected perMonth(plan: Plan): number {
    return plan.durationMonths > 0 ? Math.round(plan.price / plan.durationMonths) : plan.price;
  }

  // How much a longer plan saves against paying the 1-month price every month.
  protected savingPercent(plan: Plan, plans: Plan[]): number {
    const monthly = plans.find((p) => p.durationMonths === 1);
    if (!monthly || plan.durationMonths <= 1) return 0;
    const full = monthly.price * plan.durationMonths;
    return Math.round(((full - plan.price) / full) * 100);
  }
}

// Card number checksum, so obvious typos are caught like on a real payment page.
function luhn(digits: string): boolean {
  let sum = 0;
  for (let i = 0; i < digits.length; i++) {
    let d = +digits[digits.length - 1 - i];
    if (i % 2 === 1) {
      d *= 2;
      if (d > 9) d -= 9;
    }
    sum += d;
  }
  return sum % 10 === 0;
}
