/** Subscription of an organization (sent on every organization as `subscription`). */
export type SubscriptionStatus = 'trial' | 'active' | 'grace' | 'expired' | 'suspended';

export interface SubscriptionState {
  status: SubscriptionStatus;
  /** Read only: viewing works, adding or changing records does not. */
  locked: boolean;
  plan: { id: number; name: string; max_users: number | null } | null;
  /** null = no end date. */
  ends_at: string | null;
  days_left: number | null;
  grace_ends_at: string | null;
  online_payments: boolean;
  support_contact: string;
}

export interface Plan {
  id: number;
  code: string;
  name: string;
  description?: string | null;
  price: string | number;
  currency: string;
  interval_months: number;
  max_users?: number | null;
  is_active: boolean;
  sort?: number;
}

export interface SubscriptionPayment {
  id: number;
  plan_id?: number | null;
  plan?: { id: number; name: string } | null;
  source: 'manual' | 'online';
  gateway?: string | null;
  gateway_payment_id?: string | null;
  status: 'created' | 'paid' | 'failed';
  amount: string | number;
  currency?: string | null;
  months?: number | null;
  period_start?: string | null;
  period_end?: string | null;
  reference?: string | null;
  note?: string | null;
  paid_at?: string | null;
  created_at?: string;
  creator?: { id: number; name: string } | null;
}

export interface SubscriptionInfo {
  subscription: SubscriptionState;
  plans: Plan[];
  history: SubscriptionPayment[];
}

export interface CheckoutResponse {
  payment_id: number;
  gateway: string;
  /** Hosted-page gateways send redirect_url; Razorpay sends its checkout options. */
  checkout: { redirect_url?: string } & Record<string, unknown>;
}

export interface PlatformOrganization {
  id: number;
  name: string;
  phone?: string | null;
  email?: string | null;
  country?: string | null;
  currency: string;
  plan_id?: number | null;
  plan?: { id: number; name: string } | null;
  subscription_status: string;
  subscription_ends_at?: string | null;
  subscription_note?: string | null;
  created_at: string;
  users_count?: number;
  users_max_last_login_at?: string | null;
  subscription: SubscriptionState;
}

export interface PlatformSettings {
  online_payments: boolean;
  gateway: string;
  trial_days: number;
  grace_days: number;
  support_contact: string;
}

export interface PlatformSettingsResponse {
  settings: PlatformSettings;
  gateways: { id: string; label: string; configured: boolean }[];
  online_ready: boolean;
}

export const SUBSCRIPTION_LABELS: Record<SubscriptionStatus, string> = {
  trial: 'Free trial',
  active: 'Active',
  grace: 'Renewal due',
  expired: 'Expired',
  suspended: 'Suspended',
};

export const SUBSCRIPTION_TONES: Record<SubscriptionStatus, string> = {
  trial: 'info',
  active: 'success',
  grace: 'warning',
  expired: 'danger',
  suspended: 'danger',
};
