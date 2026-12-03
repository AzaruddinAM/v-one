<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\PlatformSetting;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Subscription rules for an organization.
 *
 * subscription_status is trial | active | suspended and subscription_ends_at is the
 * last moment of the paid (or trial) period; null means no end date. After the end
 * date there are `grace_days` of warnings, then the organization becomes read only:
 * it can still sign in, view and export, but cannot add or change anything.
 */
class Subscriptions
{
    public const STATUSES = ['trial', 'active', 'suspended'];

    public function __construct(private readonly Gateways $gateways) {}

    public function state(Organization $org): array
    {
        $status = $org->subscription_status ?: 'active';
        $ends = $org->subscription_ends_at;
        $grace = max(0, (int) PlatformSetting::get('grace_days', 7));
        $graceEnds = $ends?->copy()->addDays($grace);
        $state = $status;
        $locked = false;

        if ($status === 'suspended') {
            $locked = true;
        } elseif ($ends && $ends->isPast()) {
            $locked = $graceEnds->isPast();
            $state = $locked ? 'expired' : 'grace';
        }

        return [
            'status' => $state, // trial | active | grace | expired | suspended
            'locked' => $locked,
            'plan' => $org->plan_id ? $org->plan?->only(['id', 'name', 'max_users']) : null,
            'ends_at' => $ends?->toIso8601String(),
            'days_left' => $ends && $ends->isFuture() ? (int) ceil(now()->diffInMinutes($ends, true) / 1440) : null,
            'grace_ends_at' => $state === 'grace' ? $graceEnds->toIso8601String() : null,
            'online_payments' => $this->gateways->onlineEnabled(),
            'support_contact' => (string) PlatformSetting::get('support_contact', ''),
        ];
    }

    public function isLocked(Organization $org): bool
    {
        return $this->state($org)['locked'];
    }

    /** New sign-ups start on a free trial (0 trial days = active with no end date). */
    public function startTrial(Organization $org): void
    {
        $days = (int) PlatformSetting::get('trial_days', 14);
        $org->forceFill($days > 0
            ? ['subscription_status' => 'trial', 'subscription_ends_at' => now()->addDays($days)->endOfDay()]
            : ['subscription_status' => 'active', 'subscription_ends_at' => null])->save();
    }

    /** Where a new period starts: from the current end date if it is still ahead, else from now. */
    private function periodStart(Organization $org): CarbonInterface
    {
        $ends = $org->subscription_ends_at;

        return $ends && $ends->isFuture() ? $ends->copy() : now();
    }

    /**
     * Manually activate or extend (super admin). Options: months, or until (Y-m-d),
     * or no_end; plus plan_id, amount, currency, reference, note.
     */
    public function extend(Organization $org, array $o, ?User $by = null): SubscriptionPayment
    {
        return DB::transaction(function () use ($org, $o, $by) {
            $start = $this->periodStart($org);
            $end = match (true) {
                ! empty($o['no_end']) => null,
                ! empty($o['until']) => Carbon::parse($o['until'])->endOfDay(),
                default => $start->copy()->addMonthsNoOverflow((int) $o['months'])->endOfDay(),
            };

            $org->forceFill([
                'subscription_status' => 'active',
                'subscription_ends_at' => $end,
                'plan_id' => array_key_exists('plan_id', $o) ? $o['plan_id'] : $org->plan_id,
            ])->save();

            return SubscriptionPayment::create([
                'organization_id' => $org->id, 'plan_id' => $org->plan_id, 'source' => 'manual', 'status' => 'paid',
                'amount' => $o['amount'] ?? 0, 'currency' => $o['currency'] ?? $org->currency,
                'months' => empty($o['no_end']) && empty($o['until']) ? (int) $o['months'] : null,
                'period_start' => $start, 'period_end' => $end,
                'reference' => $o['reference'] ?? null, 'note' => $o['note'] ?? null,
                'created_by' => $by?->id, 'paid_at' => now(),
            ]);
        });
    }

    /** An online payment succeeded: extend by the plan's months. Safe to call twice (browser + webhook). */
    public function markPaid(SubscriptionPayment $payment, ?string $gatewayPaymentId): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment, $gatewayPaymentId) {
            $payment = SubscriptionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->status === 'paid') {
                return $payment;
            }
            $org = Organization::whereKey($payment->organization_id)->lockForUpdate()->firstOrFail();
            $start = $this->periodStart($org);
            $end = $start->copy()->addMonthsNoOverflow((int) $payment->months)->endOfDay();

            $org->forceFill(['subscription_status' => 'active', 'subscription_ends_at' => $end, 'plan_id' => $payment->plan_id])->save();
            $payment->update([
                'status' => 'paid', 'gateway_payment_id' => $gatewayPaymentId ?: $payment->gateway_payment_id,
                'period_start' => $start, 'period_end' => $end, 'paid_at' => now(),
            ]);

            return $payment;
        });
    }
}
