import { DOCUMENT } from '@angular/common';
import { DestroyRef, Injectable, NgZone, inject } from '@angular/core';
import { Router } from '@angular/router';
import { AuthService } from './auth.service';

const LOGGED_OUT_ELSEWHERE = 'You were logged out. Please log in again.';

// Keeps the open tabs in step: logging out (or into another account) in one tab logs this tab out too.
// There is no logout for inactivity; a session lasts until the user logs out or the server ends it
// (token expiry, password change, a login on another device). Started by AppShell (the logged-in layout).
@Injectable()
export class SessionSync {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly document = inject(DOCUMENT);
  private readonly zone = inject(NgZone);

  start(destroyRef: DestroyRef): void {
    const view = this.document.defaultView;
    if (!view) return;

    this.zone.runOutsideAngular(() => {
      const onVisible = () => {
        if (this.document.visibilityState === 'visible') this.check();
      };
      // Another tab changed the stored session (e.g. logged out): check straight away.
      const onStorage = (e: StorageEvent) => {
        if (e.key === null || e.key === 'ledgerly.token') this.check();
      };
      view.addEventListener('storage', onStorage);
      this.document.addEventListener('visibilitychange', onVisible);

      destroyRef.onDestroy(() => {
        this.document.removeEventListener('visibilitychange', onVisible);
        view.removeEventListener('storage', onStorage);
      });
    });
  }

  private check(): void {
    if (!this.auth.isLoggedIn() || this.auth.hasStoredSession()) return;
    this.zone.run(() => {
      this.auth.logout(LOGGED_OUT_ELSEWHERE);
      this.router.navigateByUrl('/login');
    });
  }
}
