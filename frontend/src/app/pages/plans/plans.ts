import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute, Router } from '@angular/router';
import { toApiError } from '../../core/api/api-error';
import { SubscriptionService } from '../../core/data/subscription.service';
import { Plan } from '../../core/data/models';
import { ToastService } from '../../core/ui/toast.service';
import { Icon } from '../../shared/components/icon/icon';
import { PageHeader } from '../../shared/components/page-header/page-header';
import { PlanBadge } from '../../shared/components/plan-badge/plan-badge';
import { InrPipe } from '../../shared/pipes/inr.pipe';

// /plans — the company's plan. A company that has never chosen one is sent here (planGuard) and must
// start the free month or buy a plan before using the rest of the app. Admin accounts need no plan.
@Component({
  selector: 'app-plans-page',
  imports: [DatePipe, Icon, PageHeader, PlanBadge, InrPipe],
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

  constructor() {
    this.showPaymentResult();
    this.load();
  }

  protected buy(plan: Plan): void {
    if (this.buying()) return;
    this.buying.set(plan.code);
    this.startError.set(null);
    this.subscriptions.checkout(plan.code).subscribe({
      // Stays "Redirecting…" while the browser leaves for PayU.
      next: (checkout) => this.subscriptions.goToPayu(checkout),
      error: (err: unknown) => {
        this.startError.set(toApiError(err).message);
        this.buying.set(null);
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
