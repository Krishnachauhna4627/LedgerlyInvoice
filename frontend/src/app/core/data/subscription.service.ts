import { HttpClient } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Observable, of, tap } from 'rxjs';
import { AuthService } from '../auth/auth.service';
import { setExportCheck } from '../ui/export-gate';
import { ToastService } from '../ui/toast.service';
import { PlanCheckout, SubscriptionOverview } from './models';

// How old the loaded plan may get before an export refreshes it.
const PLAN_REFRESH_MS = 10 * 60 * 1000;

// The logged-in company's plan (/api/subscription). Loaded once per session; the plans guard and the
// app shell read `overview()`.
@Injectable({ providedIn: 'root' })
export class SubscriptionService {
  private readonly http = inject(HttpClient);
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly toast = inject(ToastService);

  constructor() {
    // Every CSV download, PDF and print asks this first (core/ui/export-gate.ts).
    setExportCheck(() => {
      // Not loaded (or loading failed): don't guess. Load it and ask to try again.
      if (!this.overview() || this.loadedFor !== this.auth.getToken()) {
        this.load(true).subscribe({ error: () => undefined });
        this.toast.error('Checking your plan… please try again in a moment.');
        return false;
      }
      // Loaded a while ago: refresh in the background, so a free month that ended since is noticed.
      if (Date.now() - this.loadedAt > PLAN_REFRESH_MS) this.load(true).subscribe({ error: () => undefined });
      if (this.canExport()) return true;
      this.toast.error('Downloads, PDFs and printing are available on paid plans.');
      void this.router.navigateByUrl('/plans');
      return false;
    });
  }

  readonly overview = signal<SubscriptionOverview | null>(null);
  // The free month, a paid plan, or an admin account. The Free plan has no purchases, payments, reports or
  // party / stock ledgers (paidGuard; the server answers 402). True until loaded, so nothing shows locked by mistake.
  readonly fullAccess = computed(() => {
    const o = this.overview();
    return !o || o.exempt || o.subscription.status === 'trial' || o.subscription.status === 'active';
  });
  // Downloads (CSV), PDFs and printing: the free month and paid plans, not the Free plan. True until loaded.
  readonly canExport = computed(() => {
    const o = this.overview();
    return !o || o.exempt || o.subscription.canExport;
  });
  // Keyed by token so logging out or "log in as" another user never reuses the previous company's plan.
  private loadedFor: string | null = null;
  private loadedAt = 0;

  // `fresh` skips the cache (the plans page always shows the latest).
  load(fresh = false): Observable<SubscriptionOverview> {
    const token = this.auth.getToken();
    const cached = this.overview();
    if (!fresh && cached && this.loadedFor === token) {
      return of(cached);
    }
    return this.http.get<SubscriptionOverview>('/api/subscription').pipe(tap((o) => this.remember(o, token)));
  }

  // Starts the free month (once per company).
  startFree(): Observable<SubscriptionOverview> {
    const token = this.auth.getToken();
    return this.http
      .post<SubscriptionOverview>('/api/subscription/free', {})
      .pipe(tap((o) => this.remember(o, token)));
  }

  // Buying a plan: the server records the payment and signs the PayU form. Post it with `goToPayu`.
  checkout(planCode: string): Observable<PlanCheckout> {
    return this.http.post<PlanCheckout>('/api/subscription/checkout', { planCode });
  }

  // Demo mode: completes a demo checkout (no real charge) and starts the plan period.
  demoPay(paymentId: number): Observable<SubscriptionOverview> {
    const token = this.auth.getToken();
    return this.http
      .post<SubscriptionOverview>('/api/subscription/demo-pay', { paymentId })
      .pipe(tap((o) => this.remember(o, token)));
  }

  // Leaves the app for PayU's payment page (a form post, as PayU requires). PayU sends the browser back to
  // /plans?payment=paid|failed|pending through the server's callback.
  goToPayu(checkout: { action: string; fields: Record<string, string> }): void {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = checkout.action;
    for (const [name, value] of Object.entries(checkout.fields)) {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      input.value = value;
      form.appendChild(input);
    }
    document.body.appendChild(form);
    form.submit();
  }

  // The server said a paid plan is needed (402): load again next time.
  forget(): void {
    this.overview.set(null);
    this.loadedFor = null;
  }

  private remember(overview: SubscriptionOverview, token: string | null): void {
    this.overview.set(overview);
    this.loadedFor = token;
    this.loadedAt = Date.now();
  }
}
