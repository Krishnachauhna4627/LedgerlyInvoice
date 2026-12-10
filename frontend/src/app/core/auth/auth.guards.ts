import { inject } from '@angular/core';
import { CanActivateChildFn, CanActivateFn, Router } from '@angular/router';
import { catchError, map, of } from 'rxjs';
import { SubscriptionService } from '../data/subscription.service';
import { ToastService } from '../ui/toast.service';
import { AuthService } from './auth.service';

// Pages that need a logged-in user.
export const authGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (!auth.isLoggedIn()) {
    return router.createUrlTree(['/login']);
  }
  // Unused for longer than the idle limit (e.g. the tab was closed or the computer slept): log in again.
  if (auth.expireIfIdle()) {
    return router.createUrlTree(['/login']);
  }
  const toast = inject(ToastService);
  return auth.loadCurrentUser().pipe(
    map((user) => (user ? true : router.createUrlTree(['/login']))),
    // Server unreachable (not a 401): keep the session and open the page anyway; it shows its own
    // load error and the user is loaded again on the next navigation.
    catchError(() => {
      toast.error("Couldn't reach the server. Please check your connection and try again.");
      return of(true);
    }),
  );
};

// Every logged-in page except /plans (use as canActivateChild of the shell, after authGuard): a company that
// has never chosen a plan goes to /plans first. Admin accounts need no plan.
export const planGuard: CanActivateChildFn = (_route, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (auth.user()?.isAdmin || state.url.split(/[?#]/)[0] === '/plans') {
    return true;
  }
  return inject(SubscriptionService)
    .load()
    .pipe(
      map((o) => (o.exempt || o.subscription.status !== 'none' ? true : router.createUrlTree(['/plans']))),
      // Server unreachable: open the page; the server still refuses data without a plan (402 → /plans).
      catchError(() => of(true)),
    );
};

// Pages not on the Free plan (purchases, payments, reports, party and stock ledgers). Put the feature's name in
// route data `paidFeature` for the message. Free-plan companies go to /plans instead.
export const paidGuard: CanActivateFn = (route) => {
  const router = inject(Router);
  const toast = inject(ToastService);
  const subscriptions = inject(SubscriptionService);
  return subscriptions.load().pipe(
    map(() => {
      if (subscriptions.fullAccess()) return true;
      const feature = (route.data['paidFeature'] as string | undefined) ?? 'This feature';
      toast.error(`${feature} is available on paid plans.`);
      return router.createUrlTree(['/plans']);
    }),
    // Server unreachable: open the page; the server still refuses it on the Free plan (402 → /plans).
    catchError(() => of(true)),
  );
};

// Admin-only pages (use after authGuard, which has loaded the user). Others go to the dashboard.
export const adminGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  return auth.user()?.isAdmin ? true : inject(Router).createUrlTree(['/dashboard']);
};

// Login/signup page: already logged-in users go straight to the dashboard.
export const guestGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  // An idle session is ended here, so the login form shows instead of the dashboard.
  auth.expireIfIdle();
  return auth.isLoggedIn() ? inject(Router).createUrlTree(['/dashboard']) : true;
};
