import { HttpErrorResponse, HttpInterceptorFn } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, throwError } from 'rxjs';
import { SubscriptionService } from '../data/subscription.service';
import { AuthService } from './auth.service';

// Adds the session token to API calls, and sends the user back to login if the session has expired.
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  const subscriptions = inject(SubscriptionService);
  const token = auth.getToken();

  const authReq = token && req.url.startsWith('/api/')
    ? req.clone({ setHeaders: { Authorization: `Bearer ${token}` } })
    : req;

  return next(authReq).pipe(
    catchError((err: unknown) => {
      // A 401 from logging out (that token had already ended) needs no handling: the app is leaving it anyway.
      const isAuthAttempt = req.url.startsWith('/api/auth/login') || req.url.startsWith('/api/auth/signup')
        || req.url.startsWith('/api/auth/logout');
      if (err instanceof HttpErrorResponse && err.status === 401 && token && !isAuthAttempt && auth.isImpersonating()) {
        // A "log in as" session ends after an hour: back to the super user's own session (reloaded, so no data
        // of the other account stays in memory).
        auth.returnToAdmin();
        window.location.assign('/admin/users');
      } else if (err instanceof HttpErrorResponse && err.status === 401 && token && !isAuthAttempt) {
        // e.g. "Your password was changed. Please log in again…" when it was changed on another device.
        auth.logout((err.error as { message?: string } | null)?.message ?? 'Your session has expired. Please log in again.');
        router.navigateByUrl('/login');
      }
      // 402: a paid feature, and the company is on the Free plan or has no plan. Send them to the plans page.
      if (err instanceof HttpErrorResponse && err.status === 402 && token) {
        subscriptions.forget();
        if (!router.url.startsWith('/plans')) router.navigateByUrl('/plans');
      }
      return throwError(() => err);
    }),
  );
};
