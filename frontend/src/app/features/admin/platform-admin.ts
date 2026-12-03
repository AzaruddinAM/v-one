import { ChangeDetectionStrategy, Component, computed, inject, OnInit, signal } from '@angular/core';
import { DatePipe } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ApiService } from '../../core/api/api.service';
import { Paginated, User } from '../../core/api/models';
import {
  Plan,
  PlatformOrganization,
  PlatformSettings,
  PlatformSettingsResponse,
  SUBSCRIPTION_LABELS,
  SUBSCRIPTION_TONES,
  SubscriptionPayment,
} from '../../core/api/subscription.models';
import { AuthStore } from '../../core/auth/auth.store';
import { ConfirmService } from '../../core/ui/confirm.service';
import { ToastService } from '../../core/ui/toast.service';
import { errorMessage } from '../../core/utils/http-error';
import { planPrice } from '../../core/utils/plan-price';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { PageHeader } from '../../shared/page-header';
import { Pagination } from '../../shared/pagination';

type Tab = 'orgs' | 'plans' | 'settings';
type PeriodMode = 'months' | 'until' | 'no_end';

interface OrgDetail {
  organization: PlatformOrganization;
  users: User[];
  payments: SubscriptionPayment[];
}

const blankPlan = (): Partial<Plan> => ({ code: '', name: '', description: '', price: 0, currency: 'INR', interval_months: 12, max_users: null, is_active: true, sort: 0 });

/** Super admin: every client organization, manual activation / extension, plans and online payment settings. */
@Component({
  selector: 'app-platform-admin',
  imports: [DatePipe, FormsModule, Icon, Modal, PageHeader, Pagination],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <app-page-header title="Super admin" subtitle="Client organizations, subscriptions, plans and online payments." />
    <nav class="tabs">
      <a href="" [class.is-active]="tab() === 'orgs'" (click)="$event.preventDefault(); tab.set('orgs')">Organizations</a>
      <a href="" [class.is-active]="tab() === 'plans'" (click)="$event.preventDefault(); tab.set('plans')">Plans</a>
      <a href="" [class.is-active]="tab() === 'settings'" (click)="$event.preventDefault(); tab.set('settings')">Payment settings</a>
    </nav>

    @switch (tab()) {
      @case ('orgs') {
        <div class="card">
          <div class="card__header toolbar">
            <input class="input" type="search" placeholder="Search name, phone or email" [(ngModel)]="search" (keyup.enter)="loadOrgs(1)" />
            <select class="select" [(ngModel)]="filter" (ngModelChange)="loadOrgs(1)">
              <option value="">All</option>
              <option value="trial">On trial</option>
              <option value="expiring">Ending in 15 days</option>
              <option value="expired">Ended</option>
              <option value="suspended">Suspended</option>
            </select>
            <button type="button" class="btn btn--outline" (click)="loadOrgs(1)"><app-icon name="search" [size]="16" /> Search</button>
          </div>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Organization</th><th>Country</th><th>Plan</th><th>Status</th><th>Valid until</th><th>Users</th><th>Last active</th><th></th></tr></thead>
              <tbody>
                @for (o of orgs()?.data ?? []; track o.id) {
                  <tr class="is-clickable" (click)="openOrg(o)">
                    <td><strong>{{ o.name }}</strong><span class="sub">{{ o.phone }}{{ o.email ? ' · ' + o.email : '' }}</span>
                      @if (o.subscription_note) { <span class="sub note">📝 {{ o.subscription_note }}</span> }</td>
                    <td>{{ o.country || '—' }}</td>
                    <td>{{ o.plan?.name || '—' }}</td>
                    <td><span class="badge" [attr.data-tone]="tones[o.subscription.status]">{{ labels[o.subscription.status] }}</span></td>
                    <td>{{ o.subscription_ends_at ? (o.subscription_ends_at | date: 'dd MMM yyyy') : 'No end date' }}</td>
                    <td>{{ o.users_count }}</td>
                    <td class="muted">{{ o.users_max_last_login_at ? (o.users_max_last_login_at | date: 'dd MMM yyyy') : 'Never' }}</td>
                    <td class="actions"><button type="button" class="btn btn--sm" (click)="$event.stopPropagation(); openOrg(o)">Extend</button></td>
                  </tr>
                } @empty {
                  <tr><td colspan="8" class="muted">{{ loadingOrgs() ? 'Loading…' : 'No organizations found.' }}</td></tr>
                }
              </tbody>
            </table>
          </div>
          @if (orgs(); as p) {
            <app-pagination [page]="p.current_page" [lastPage]="p.last_page" [label]="p.total + ' organizations'" (go)="loadOrgs($event)" />
          }
        </div>
      }

      @case ('plans') {
        <div class="card">
          <div class="card__header">
            <div><h2>Plans</h2><p class="muted">Shown to clients in Settings → Subscription. Clients see the plans in their own currency first.</p></div>
            <button type="button" class="btn" (click)="editPlan(null)"><app-icon name="plus" /> New plan</button>
          </div>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Name</th><th>Code</th><th>Price</th><th>Users</th><th>Status</th><th></th></tr></thead>
              <tbody>
                @for (p of plans(); track p.id) {
                  <tr>
                    <td><strong>{{ p.name }}</strong><span class="sub">{{ p.description }}</span></td>
                    <td class="muted">{{ p.code }}</td>
                    <td>{{ price(p) }}</td>
                    <td>{{ p.max_users || 'Unlimited' }}</td>
                    <td><span class="badge" [attr.data-tone]="p.is_active ? 'success' : 'muted'">{{ p.is_active ? 'Active' : 'Off' }}</span></td>
                    <td class="actions">
                      <button type="button" class="btn btn--ghost btn--sm btn--icon" (click)="editPlan(p)" aria-label="Edit"><app-icon name="edit" [size]="16" /></button>
                      <button type="button" class="btn btn--ghost btn--sm btn--icon" (click)="deletePlan(p)" aria-label="Delete"><app-icon name="trash" [size]="16" /></button>
                    </td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        </div>
      }

      @case ('settings') {
        @if (settings(); as s) {
          <div class="card">
            <div class="card__header"><div><h2>Payment settings</h2><p class="muted">These apply to every organization.</p></div></div>
            <div class="card__body stack">
              <label class="checkbox">
                <input type="checkbox" [(ngModel)]="s.online_payments" />
                <span><strong>Online payment</strong><br /><span class="muted">When on, client admins can pay in Settings → Subscription and are activated automatically. When off, they are asked to contact you and you activate them here.</span></span>
              </label>
              @if (s.online_payments && !gatewayReady()) {
                <div class="alert alert--warning"><app-icon name="alert" [size]="18" /> {{ gatewayLabel() }} keys are missing on the server, so clients won't see a Pay button yet. Add them to the backend .env (see the note below).</div>
              }
              <div class="form-grid">
                <div class="field">
                  <label for="gw">Payment gateway</label>
                  <select id="gw" class="select" [(ngModel)]="s.gateway">
                    @for (g of gateways(); track g.id) { <option [value]="g.id">{{ g.label }}{{ g.configured ? '' : ' (keys missing)' }}</option> }
                  </select>
                </div>
                <div class="field"><label for="td">Free trial for new sign-ups (days)</label><input id="td" class="input" type="number" min="0" max="365" [(ngModel)]="s.trial_days" /></div>
                <div class="field"><label for="gd">Grace days after the end date</label><input id="gd" class="input" type="number" min="0" max="90" [(ngModel)]="s.grace_days" />
                  <small class="muted">After this, the organization becomes read only until renewed.</small></div>
                <div class="field span-all"><label for="sc">How clients reach you to renew</label><input id="sc" class="input" maxlength="300" placeholder="e.g. WhatsApp +91 90000 00000 or billing@velouraone.in" [(ngModel)]="s.support_contact" /></div>
              </div>
              <div><button type="button" class="btn" (click)="saveSettings(s)" [disabled]="saving()">Save settings</button></div>
              <p class="muted small">Razorpay keys live in the backend <code>.env</code>: <code>RAZORPAY_KEY_ID</code>, <code>RAZORPAY_KEY_SECRET</code> and <code>RAZORPAY_WEBHOOK_SECRET</code>. In the Razorpay dashboard, add a webhook to <code>{{ webhookUrl }}</code> for the <em>order.paid</em> event.</p>
            </div>
          </div>
        }
      }
    }

    @if (detail(); as d) {
      <app-modal [title]="d.organization.name" [width]="720" (closed)="detail.set(null)">
        <div class="detail-head">
          <span class="badge" [attr.data-tone]="tones[d.organization.subscription.status]">{{ labels[d.organization.subscription.status] }}</span>
          <span>{{ d.organization.subscription.plan?.name || 'No plan' }}</span>
          <span class="muted">· {{ d.organization.subscription.ends_at ? 'until ' + (d.organization.subscription.ends_at | date: 'dd MMM yyyy') : 'no end date' }}</span>
        </div>

        <h3>Activate or extend</h3>
        <div class="form-grid">
          <div class="field">
            <label for="ep">Plan</label>
            <select id="ep" class="select" [(ngModel)]="ext.plan_id" (ngModelChange)="onPlanPicked($event)">
              <option [ngValue]="null">Keep current</option>
              @for (p of plans(); track p.id) { <option [ngValue]="p.id">{{ p.name }} · {{ price(p) }}</option> }
            </select>
          </div>
          <div class="field">
            <label for="em">Period</label>
            <select id="em" class="select" [(ngModel)]="mode">
              <option value="months">Add months</option>
              <option value="until">Until a date</option>
              <option value="no_end">No end date</option>
            </select>
          </div>
          @if (mode === 'months') {
            <div class="field"><label for="emo">Months to add</label><input id="emo" class="input" type="number" min="1" max="120" [(ngModel)]="ext.months" />
              <small class="muted">Added on top of any time left.</small></div>
          } @else if (mode === 'until') {
            <div class="field"><label for="eu">Valid until</label><input id="eu" class="input" type="date" [min]="today" [(ngModel)]="ext.until" /></div>
          } @else { <div class="field"></div> }
          <div class="field"><label for="ea">Amount received (optional)</label>
            <div class="gap"><input id="ec" class="input cur" maxlength="10" [(ngModel)]="ext.currency" /><input id="ea" class="input" type="number" min="0" [(ngModel)]="ext.amount" /></div></div>
          <div class="field"><label for="er">Reference</label><input id="er" class="input" maxlength="120" placeholder="UPI / bank ref" [(ngModel)]="ext.reference" /></div>
          <div class="field"><label for="en">Note</label><input id="en" class="input" maxlength="300" [(ngModel)]="ext.note" /></div>
        </div>

        <h3>Users</h3>
        <ul class="users">
          @for (u of d.users; track u.id) { <li><strong>{{ u.name }}</strong> · {{ u.phone }} · {{ u.role }} <span class="muted">· {{ u.last_login_at ? 'last login ' + (u.last_login_at | date: 'dd MMM yyyy') : 'never logged in' }}</span></li> }
        </ul>

        @if (d.payments.length) {
          <h3>History</h3>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>Date</th><th>How</th><th>Period</th><th>Amount</th><th>Status</th></tr></thead>
              <tbody>
                @for (h of d.payments; track h.id) {
                  <tr>
                    <td>{{ (h.paid_at || h.created_at) | date: 'dd MMM yyyy' }}</td>
                    <td>{{ h.source === 'online' ? 'Online (' + h.gateway + ')' : 'Manual' + (h.creator ? ' by ' + h.creator.name : '') }}<span class="sub">{{ h.reference || h.gateway_payment_id || '' }} {{ h.note || '' }}</span></td>
                    <td>{{ h.period_end ? (h.period_end | date: 'dd MMM yyyy') : h.status === 'paid' ? 'No end date' : '—' }}</td>
                    <td>{{ +h.amount ? h.currency + ' ' + h.amount : '—' }}</td>
                    <td>{{ h.status }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        }

        <div modal-footer class="footer">
          @if (d.organization.subscription_status === 'suspended') {
            <button type="button" class="btn btn--outline" (click)="setStatus(d, 'active')" [disabled]="saving()">Unsuspend</button>
          } @else {
            <button type="button" class="btn btn--outline danger" (click)="setStatus(d, 'suspended')" [disabled]="saving()"><app-icon name="ban" [size]="16" /> Suspend</button>
          }
          <span class="spacer"></span>
          <button type="button" class="btn btn--ghost" (click)="detail.set(null)">Close</button>
          <button type="button" class="btn" (click)="extend(d)" [disabled]="saving() || !canExtend()">{{ d.organization.subscription.locked || d.organization.subscription.status === 'trial' ? 'Activate' : 'Extend' }}</button>
        </div>
      </app-modal>
    }

    @if (planForm(); as pf) {
      <app-modal [title]="pf.id ? 'Edit plan' : 'New plan'" (closed)="planForm.set(null)">
        <div class="form-grid">
          <div class="field"><label class="req" for="pn">Name</label><input id="pn" class="input" maxlength="80" [(ngModel)]="pf.name" /></div>
          <div class="field"><label class="req" for="pc">Code</label><input id="pc" class="input" maxlength="40" placeholder="standard-yearly-inr" [(ngModel)]="pf.code" /></div>
          <div class="field"><label class="req" for="pp">Price</label><input id="pp" class="input" type="number" min="0" [(ngModel)]="pf.price" /></div>
          <div class="field"><label class="req" for="pcur">Currency</label><input id="pcur" class="input" maxlength="10" [(ngModel)]="pf.currency" /></div>
          <div class="field"><label class="req" for="pi">Billed every (months)</label><input id="pi" class="input" type="number" min="1" max="120" [(ngModel)]="pf.interval_months" /></div>
          <div class="field"><label for="pu">Max users (empty = unlimited)</label><input id="pu" class="input" type="number" min="1" [(ngModel)]="pf.max_users" /></div>
          <div class="field span-all"><label for="pd">Description</label><input id="pd" class="input" maxlength="300" [(ngModel)]="pf.description" /></div>
          <div class="field"><label for="ps">Sort order</label><input id="ps" class="input" type="number" min="0" [(ngModel)]="pf.sort" /></div>
          <label class="checkbox"><input type="checkbox" [(ngModel)]="pf.is_active" /> Offered to clients</label>
        </div>
        <div modal-footer>
          <button type="button" class="btn btn--ghost" (click)="planForm.set(null)">Cancel</button>
          <button type="button" class="btn" (click)="savePlan(pf)" [disabled]="saving()">Save plan</button>
        </div>
      </app-modal>
    }
  `,
  styles: `
    .toolbar { gap: 8px; flex-wrap: wrap; justify-content: flex-start; }
    .toolbar .input { max-width: 320px; }
    .toolbar .select { max-width: 200px; }
    .note { color: var(--warning); }
    .stack { display: flex; flex-direction: column; gap: 16px; }
    .small { font-size: 12px; }
    .detail-head { display: flex; gap: 8px; align-items: center; margin-bottom: 8px; }
    h3 { font-size: 14px; margin: 18px 0 8px; }
    .users { margin: 0; padding-left: 18px; font-size: 13px; }
    .cur { max-width: 80px; }
    .footer { display: flex; gap: 8px; width: 100%; align-items: center; }
    .spacer { flex: 1; }
    .danger { color: var(--danger); }
  `,
})
export class PlatformAdmin implements OnInit {
  private readonly api = inject(ApiService);
  private readonly toast = inject(ToastService);
  private readonly confirm = inject(ConfirmService);
  protected readonly auth = inject(AuthStore);

  protected readonly labels = SUBSCRIPTION_LABELS;
  protected readonly tones = SUBSCRIPTION_TONES;
  protected readonly today = new Date().toISOString().slice(0, 10);
  protected readonly webhookUrl = new URL(`${this.api.baseUrl}/webhooks/payments/razorpay`, location.origin).href;

  protected readonly tab = signal<Tab>('orgs');
  protected readonly orgs = signal<Paginated<PlatformOrganization> | null>(null);
  protected readonly loadingOrgs = signal(true);
  protected readonly plans = signal<Plan[]>([]);
  protected readonly settings = signal<PlatformSettings | null>(null);
  protected readonly gateways = signal<PlatformSettingsResponse['gateways']>([]);
  protected readonly detail = signal<OrgDetail | null>(null);
  protected readonly planForm = signal<Partial<Plan> | null>(null);
  protected readonly saving = signal(false);

  protected search = '';
  protected filter = '';
  protected mode: PeriodMode = 'months';
  protected ext: { plan_id: number | null; months: number | null; until: string; amount: number | null; currency: string; reference: string; note: string } = this.blankExt();

  protected readonly gatewayReady = computed(() => !!this.gateways().find((g) => g.id === this.settings()?.gateway)?.configured);
  protected readonly gatewayLabel = computed(() => this.gateways().find((g) => g.id === this.settings()?.gateway)?.label ?? 'Gateway');

  ngOnInit(): void {
    this.loadOrgs(1);
    this.api.get<Plan[]>('platform/plans').subscribe((p) => this.plans.set(p));
    this.api.get<PlatformSettingsResponse>('platform/settings').subscribe((r) => this.applySettings(r));
  }

  protected price(p: Plan): string {
    return planPrice(p.price, p.currency, p.interval_months);
  }

  private blankExt() {
    return { plan_id: null, months: 12, until: '', amount: null, currency: '', reference: '', note: '' };
  }

  private applySettings(r: PlatformSettingsResponse): void {
    this.settings.set({ ...r.settings });
    this.gateways.set(r.gateways);
  }

  protected loadOrgs(page: number): void {
    this.loadingOrgs.set(true);
    this.api.list<PlatformOrganization>('platform/organizations', { page, search: this.search, filter: this.filter }).subscribe({
      next: (p) => {
        this.orgs.set(p);
        this.loadingOrgs.set(false);
      },
      error: (e) => {
        this.loadingOrgs.set(false);
        this.toast.error(errorMessage(e));
      },
    });
  }

  protected openOrg(o: PlatformOrganization): void {
    this.mode = 'months';
    this.ext = { ...this.blankExt(), currency: o.currency };
    this.api.get<OrgDetail>(`platform/organizations/${o.id}`).subscribe({
      next: (d) => this.detail.set(d),
      error: (e) => this.toast.error(errorMessage(e)),
    });
  }

  protected onPlanPicked(id: number | null): void {
    const plan = this.plans().find((p) => p.id === id);
    if (!plan) return;
    this.ext.months = plan.interval_months;
    this.ext.currency = plan.currency;
    this.ext.amount = Number(plan.price);
    this.mode = 'months';
  }

  protected canExtend(): boolean {
    if (this.mode === 'months') return !!this.ext.months && this.ext.months > 0;
    if (this.mode === 'until') return !!this.ext.until;
    return true;
  }

  private afterOrgChange(d: OrgDetail, message: string): void {
    this.saving.set(false);
    this.detail.set(d);
    this.toast.success(message);
    this.loadOrgs(this.orgs()?.current_page ?? 1);
    if (d.organization.id === this.auth.organization()?.id) this.auth.refresh();
  }

  protected extend(d: OrgDetail): void {
    const body: Record<string, unknown> = {
      amount: this.ext.amount,
      currency: this.ext.currency || null,
      reference: this.ext.reference || null,
      note: this.ext.note || null,
    };
    if (this.ext.plan_id) body['plan_id'] = this.ext.plan_id;
    if (this.mode === 'months') body['months'] = this.ext.months;
    else if (this.mode === 'until') body['until'] = this.ext.until;
    else body['no_end'] = true;

    this.saving.set(true);
    this.api.post<OrgDetail>(`platform/organizations/${d.organization.id}/extend`, body).subscribe({
      next: (r) => {
        this.ext = { ...this.blankExt(), currency: r.organization.currency };
        const s = r.organization.subscription;
        this.afterOrgChange(r, s.ends_at ? `Active until ${new Date(s.ends_at).toLocaleDateString()}.` : 'Active with no end date.');
      },
      error: (e) => {
        this.saving.set(false);
        this.toast.error(errorMessage(e));
      },
    });
  }

  protected async setStatus(d: OrgDetail, status: 'active' | 'suspended'): Promise<void> {
    if (status === 'suspended' && !(await this.confirm.ask(`Suspend ${d.organization.name}?`, 'They can still sign in and view their data, but cannot add or change anything until you unsuspend them.', { confirmText: 'Suspend' }))) return;
    this.saving.set(true);
    this.api.post<OrgDetail>(`platform/organizations/${d.organization.id}/status`, { status }).subscribe({
      next: (r) => this.afterOrgChange(r, status === 'suspended' ? 'Organization suspended.' : 'Organization unsuspended.'),
      error: (e) => {
        this.saving.set(false);
        this.toast.error(errorMessage(e));
      },
    });
  }

  protected editPlan(p: Plan | null): void {
    this.planForm.set(p ? { ...p } : blankPlan());
  }

  protected savePlan(p: Partial<Plan>): void {
    this.saving.set(true);
    const req = p.id ? this.api.put<Plan>(`platform/plans/${p.id}`, p) : this.api.post<Plan>('platform/plans', p);
    req.subscribe({
      next: (saved) => {
        this.saving.set(false);
        this.planForm.set(null);
        this.plans.update((list) => (p.id ? list.map((x) => (x.id === saved.id ? saved : x)) : [...list, saved]));
        this.toast.success('Plan saved.');
      },
      error: (e) => {
        this.saving.set(false);
        this.toast.error(errorMessage(e));
      },
    });
  }

  protected async deletePlan(p: Plan): Promise<void> {
    if (!(await this.confirm.ask(`Delete ${p.name}?`, 'A plan that is in use is switched off instead of deleted.', { confirmText: 'Delete' }))) return;
    this.api.delete<{ message?: string; plan?: Plan } | null>(`platform/plans/${p.id}`).subscribe({
      next: (r) => {
        if (r?.plan) {
          this.plans.update((list) => list.map((x) => (x.id === p.id ? r.plan! : x)));
          this.toast.show(r.message ?? 'Plan switched off.');
        } else {
          this.plans.update((list) => list.filter((x) => x.id !== p.id));
          this.toast.success('Plan deleted.');
        }
      },
      error: (e) => this.toast.error(errorMessage(e)),
    });
  }

  protected saveSettings(s: PlatformSettings): void {
    this.saving.set(true);
    this.api.put<PlatformSettingsResponse>('platform/settings', s).subscribe({
      next: (r) => {
        this.saving.set(false);
        this.applySettings(r);
        this.auth.refresh();
        this.toast.success(r.settings.online_payments ? (r.online_ready ? 'Saved. Online payment is on.' : 'Saved. Online payment is on, but gateway keys are missing.') : 'Saved. Online payment is off; activate clients manually.');
      },
      error: (e) => {
        this.saving.set(false);
        this.toast.error(errorMessage(e));
      },
    });
  }
}
