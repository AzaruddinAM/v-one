import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { RouterLink } from '@angular/router';
import { AuthStore } from '../core/auth/auth.store';
import { Icon } from '../shared/icon';

/** Notice above every page when the trial or subscription is ending, has ended, or is suspended. */
@Component({
  selector: 'app-subscription-banner',
  imports: [DatePipe, RouterLink, Icon],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    @if (show(); as s) {
      <div class="sub-banner alert" [class.alert--info]="s.status === 'trial' || s.status === 'active'" [class.alert--warning]="s.status === 'grace'" role="status">
        <app-icon [name]="s.locked ? 'lock' : 'bell'" [size]="18" />
        <div class="sub-banner__text">
          @switch (s.status) {
            @case ('trial') { Your free trial ends in <strong>{{ s.days_left }} {{ s.days_left === 1 ? 'day' : 'days' }}</strong>. }
            @case ('active') { Your subscription ends in <strong>{{ s.days_left }} {{ s.days_left === 1 ? 'day' : 'days' }}</strong> ({{ s.ends_at | date: 'dd MMM yyyy' }}). }
            @case ('grace') { Your subscription ended on {{ s.ends_at | date: 'dd MMM yyyy' }}. Renew by <strong>{{ s.grace_ends_at | date: 'dd MMM yyyy' }}</strong> to keep adding records. }
            @case ('expired') { <strong>Your subscription has ended.</strong> Your data is safe and you can still view and export it. Renew to add or change records. }
            @case ('suspended') { <strong>This organization is suspended.</strong> Your data is safe and you can still view it. Please contact support. }
          }
          @if (s.support_contact && (s.locked || !s.online_payments)) { <span class="muted"> Contact: {{ s.support_contact }}</span> }
        </div>
        @if (s.status !== 'suspended') {
          <a routerLink="/settings/subscription" class="btn btn--sm">{{ s.status === 'trial' ? 'Choose a plan' : 'Renew' }}</a>
        }
        @if (!s.locked && s.status !== 'grace') {
          <button type="button" class="btn btn--ghost btn--icon btn--sm" (click)="dismissed.set(true)" aria-label="Hide"><app-icon name="x" [size]="16" /></button>
        }
      </div>
    }
  `,
  styles: `
    .sub-banner { align-items: center; margin: 0 0 16px; }
    .sub-banner__text { flex: 1; }
  `,
})
export class SubscriptionBanner {
  private readonly auth = inject(AuthStore);
  protected readonly dismissed = signal(false);

  protected readonly show = computed(() => {
    const s = this.auth.subscription();
    if (!s) return null;
    const warn =
      s.locked ||
      s.status === 'grace' ||
      (s.status === 'trial' && s.days_left !== null) ||
      (s.status === 'active' && s.days_left !== null && s.days_left <= 15);
    if (!warn) return null;
    return !s.locked && s.status !== 'grace' && this.dismissed() ? null : s;
  });
}
