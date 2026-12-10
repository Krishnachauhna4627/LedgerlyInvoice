import { Component, computed, input } from '@angular/core';
import { CurrentSubscription } from '../../../core/data/models';
import { Icon } from '../icon/icon';
import { IconName } from '../icon/icons';

// A company's plan as a badge (icon + label, never color alone). `subscription` null = an admin account, which needs no plan.
// Reuses the invoice status colors: paid (green), unpaid (indigo), draft (amber), overdue (red).
@Component({
  selector: 'app-plan-badge',
  imports: [Icon],
  template: `<span class="badge badge--{{ meta().tone }}"><app-icon [name]="meta().icon" [size]="12" [strokeWidth]="2.5" />{{ meta().label }}</span>`,
})
export class PlanBadge {
  readonly subscription = input.required<CurrentSubscription | null>();

  protected readonly meta = computed((): { label: string; icon: IconName; tone: string } => {
    const s = this.subscription();
    if (!s) return { label: 'Admin · no plan needed', icon: 'shield', tone: 'unpaid' };
    switch (s.status) {
      case 'active':
        return { label: s.plan?.name ?? 'Paid', icon: 'check', tone: 'paid' };
      case 'trial':
        return { label: 'Free trial', icon: 'clock', tone: 'unpaid' };
      case 'free':
        return { label: 'Free', icon: 'user', tone: 'draft' };
      default:
        return { label: 'No plan', icon: 'alert-circle', tone: 'overdue' };
    }
  });
}
