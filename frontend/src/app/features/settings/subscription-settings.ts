import { ChangeDetectionStrategy, Component, inject, OnInit, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { ApiService } from '../../core/api/api.service';
import { Organization } from '../../core/api/models';
import { CheckoutResponse, Plan, SubscriptionInfo, SUBSCRIPTION_LABELS, SUBSCRIPTION_TONES, SubscriptionState } from '../../core/api/subscription.models';
import { AuthStore } from '../../core/auth/auth.store';
import { ToastService } from '../../core/ui/toast.service';
import { errorMessage } from '../../core/utils/http-error';
import { planInterval, planPrice } from '../../core/utils/plan-price';
import { Icon } from '../../shared/icon';

const RAZORPAY_JS = 'https://checkout.razorpay.com/v1/checkout.js';

interface RazorpayResult {
  razorpay_payment_id: string;
  razorpay_order_id: string;
  razorpay_signature: string;
}

/** Settings → Subscription: current plan and end date, plans, pay online (when switched on), history. */
@Component({
  selector: 'app-subscription-settings',
  imports: [DatePipe, Icon],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <div class="card">
      <div class="card__header">
        <div>
          <h2>Subscription</h2>
          <p class="muted">Your plan, when it renews, and payments made for it.</p>
        </div>
        @if (info()?.subscription; as s) {
          <span class="badge" [attr.data-tone]="tones[s.status]">{{ labels[s.status] }}</span>
        }
      </div>
      <div class="card__body">
        @if (info()?.subscription; as s) {
          <div class="summary">
            <div><span class="muted">Plan</span><strong>{{ s.plan?.name || (s.status === 'trial' ? 'Free trial' : '—') }}</strong></div>
            <div>
              <span class="muted">{{ s.status === 'trial' ? 'Trial ends' : s.locked ? 'Ended' : 'Valid until' }}</span>
              <strong>{{ s.ends_at ? (s.ends_at | date: 'dd MMM yyyy') : 'No end date' }}</strong>
            </div>
            @if (s.days_left !== null) { <div><span class="muted">Days left</span><strong>{{ s.days_left }}</strong></div> }
            @if (s.plan?.max_users) { <div><span class="muted">Users allowed</span><strong>{{ s.plan.max_users }}</strong></div> }
          </div>
          @if (s.locked) {
            <div class="alert"><app-icon name="lock" [size]="18" /> Your organization is read only. Your data is safe and you can still view and export it. {{ s.status === 'suspended' ? 'Please contact support.' : 'Renew below to add or change records.' }}</div>
          }
        } @else if (loading()) {
          <p class="muted">Loading…</p>
        }
      </div>
    </div>

    @if (info(); as i) {
      @if (i.plans.length) {
        <div class="card">
          <div class="card__header"><div><h2>{{ i.subscription.status === 'trial' ? 'Choose a plan' : 'Renew or change plan' }}</h2>
            <p class="muted">Paying adds time on top of what is left, so nothing is lost by renewing early.</p></div></div>
          <div class="card__body">
            <div class="plans">
              @for (p of i.plans; track p.id) {
                <div class="plan" [class.is-current]="p.id === i.subscription.plan?.id">
                  <h3>{{ p.name }}</h3>
                  <div class="plan__price">{{ price(p) }}</div>
                  @if (p.description) { <p class="muted">{{ p.description }}</p> }
                  @if (p.max_users) { <p class="muted small">Up to {{ p.max_users }} users</p> }
                  @if (i.subscription.online_payments && auth.isAdmin()) {
                    <button type="button" class="btn" (click)="pay(p)" [disabled]="paying() !== null">
                      <app-icon name="card" [size]="16" /> {{ paying() === p.id ? 'Opening…' : 'Pay ' + interval(p.interval_months) }}
                    </button>
                  }
                </div>
              }
            </div>
            @if (!i.subscription.online_payments) {
              <div class="alert alert--info contact"><app-icon name="phone" [size]="18" />
                <div>To start or renew your subscription, please contact us{{ i.subscription.support_contact ? ':' : '.' }}
                  @if (i.subscription.support_contact) { <strong>{{ i.subscription.support_contact }}</strong> }
                  We activate it as soon as payment is received.</div>
              </div>
            } @else if (!auth.isAdmin()) {
              <p class="muted small">Ask an administrator of your organization to renew.</p>
            }
          </div>
        </div>
      }

      <div class="card">
        <div class="card__header"><div><h2>Payment history</h2></div></div>
        @if (i.history.length) {
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Date</th><th>Plan</th><th>Period</th><th>Paid by</th><th class="num">Amount</th></tr></thead>
              <tbody>
                @for (h of i.history; track h.id) {
                  <tr>
                    <td>{{ h.paid_at | date: 'dd MMM yyyy' }}</td>
                    <td>{{ h.plan?.name || '—' }}</td>
                    <td>{{ h.period_start | date: 'dd MMM yyyy' }} – {{ h.period_end ? (h.period_end | date: 'dd MMM yyyy') : 'no end date' }}</td>
                    <td>{{ h.source === 'online' ? 'Online' + (h.gateway_payment_id ? ' · ' + h.gateway_payment_id : '') : 'Activated by v-one' + (h.reference ? ' · ' + h.reference : '') }}</td>
                    <td class="num">{{ +h.amount ? h.currency + ' ' + h.amount : '—' }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <div class="card__body"><p class="muted">No payments yet.</p></div>
        }
      </div>
    }
  `,
  styles: `
    .card + .card { margin-top: 16px; }
    .summary { display: flex; flex-wrap: wrap; gap: 32px; margin-bottom: 12px; }
    .summary div { display: flex; flex-direction: column; gap: 2px; }
    .summary strong { font-size: 16px; }
    .plans { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px; }
    .plan { border: 1px solid var(--border, #e5e7eb); border-radius: var(--radius-sm, 8px); padding: 16px; display: flex; flex-direction: column; gap: 8px; }
    .plan.is-current { border-color: var(--primary, #4f46e5); box-shadow: 0 0 0 1px var(--primary, #4f46e5); }
    .plan h3 { margin: 0; font-size: 15px; }
    .plan__price { font-size: 20px; font-weight: 700; }
    .plan p { margin: 0; }
    .plan .btn { margin-top: auto; align-self: flex-start; }
    .small { font-size: 12px; }
    .contact { margin-top: 16px; align-items: center; }
    .num { text-align: right; }
  `,
})
export class SubscriptionSettings implements OnInit {
  private readonly api = inject(ApiService);
  private readonly toast = inject(ToastService);
  protected readonly auth = inject(AuthStore);

  protected readonly labels = SUBSCRIPTION_LABELS;
  protected readonly tones = SUBSCRIPTION_TONES;
  protected readonly info = signal<SubscriptionInfo | null>(null);
  protected readonly loading = signal(true);
  protected readonly paying = signal<number | null>(null);
  protected readonly interval = planInterval;

  ngOnInit(): void {
    this.load();
  }

  protected price(p: Plan): string {
    return planPrice(p.price, p.currency, p.interval_months);
  }

  private load(): void {
    this.api.get<SubscriptionInfo>('subscription').subscribe({
      next: (i) => {
        this.info.set(i);
        this.loading.set(false);
        this.syncOrg(i.subscription);
      },
      error: (e) => {
        this.loading.set(false);
        this.toast.error(errorMessage(e));
      },
    });
  }

  private syncOrg(subscription: SubscriptionState): void {
    const org = this.auth.organization();
    if (org) this.auth.setOrganization({ ...org, subscription });
  }

  protected pay(plan: Plan): void {
    this.paying.set(plan.id);
    this.api.post<CheckoutResponse>('subscription/checkout', { plan_id: plan.id }).subscribe({
      next: (res) => {
        if (res.checkout.redirect_url) {
          window.location.href = res.checkout.redirect_url;
          return;
        }
        if (res.gateway === 'razorpay') {
          void this.openRazorpay(res);
          return;
        }
        this.paying.set(null);
        this.toast.error('This payment method is not supported in the app yet.');
      },
      error: (e) => {
        this.paying.set(null);
        this.toast.error(errorMessage(e));
      },
    });
  }

  private loadScript(src: string): Promise<void> {
    return new Promise((resolve, reject) => {
      if (document.querySelector(`script[src="${src}"]`)) return resolve();
      const s = document.createElement('script');
      s.src = src;
      s.onload = () => resolve();
      s.onerror = () => reject(new Error('load'));
      document.head.appendChild(s);
    });
  }

  private async openRazorpay(res: CheckoutResponse): Promise<void> {
    try {
      await this.loadScript(RAZORPAY_JS);
    } catch {
      this.paying.set(null);
      this.toast.error('Could not load the payment window. Check your internet connection.');
      return;
    }
    const Razorpay = (window as unknown as { Razorpay: new (o: Record<string, unknown>) => { open(): void } }).Razorpay;
    const rzp = new Razorpay({
      ...res.checkout,
      theme: { color: '#4f46e5' },
      handler: (result: RazorpayResult) => this.verify(res.payment_id, result),
      modal: { ondismiss: () => this.paying.set(null) },
    });
    rzp.open();
  }

  private verify(paymentId: number, payload: RazorpayResult): void {
    this.api.post<{ subscription: SubscriptionState; organization: Organization }>('subscription/verify', { payment_id: paymentId, payload }).subscribe({
      next: (r) => {
        this.paying.set(null);
        this.auth.setOrganization(r.organization);
        this.toast.success('Payment received. Thank you, your subscription is active.');
        this.load();
      },
      error: (e) => {
        this.paying.set(null);
        this.toast.error(errorMessage(e));
        this.load();
      },
    });
  }
}
