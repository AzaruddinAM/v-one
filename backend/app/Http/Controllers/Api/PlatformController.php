<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Services\Billing\Gateways;
use App\Services\Billing\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Super admin: every client organization, their subscriptions, plans and global billing settings. */
class PlatformController extends Controller
{
    public function __construct(private readonly Subscriptions $subscriptions, private readonly Gateways $gateways) {}

    public function organizations(Request $request)
    {
        $q = Organization::query()
            ->select(['id', 'name', 'phone', 'email', 'country', 'currency', 'plan_id', 'subscription_status', 'subscription_ends_at', 'subscription_note', 'created_at'])
            ->with('plan:id,name,max_users')->withCount('users')->withMax('users', 'last_login_at');

        if ($s = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('phone', 'like', "%$s%")->orWhere('email', 'like', "%$s%")
                ->orWhereHas('users', fn ($u) => $u->where('phone', 'like', "%$s%")->orWhere('name', 'like', "%$s%")));
        }
        match ($request->query('filter')) {
            'trial' => $q->where('subscription_status', 'trial'),
            'suspended' => $q->where('subscription_status', 'suspended'),
            'expiring' => $q->where('subscription_status', '!=', 'suspended')->whereBetween('subscription_ends_at', [now(), now()->addDays(15)]),
            'expired' => $q->where('subscription_status', '!=', 'suspended')->where('subscription_ends_at', '<', now()),
            default => null,
        };

        $page = $q->orderByDesc('id')->paginate(min(100, (int) $request->query('per_page', 50)));
        $page->getCollection()->each->makeVisible('subscription_note');

        return $page;
    }

    public function organization(int $id)
    {
        $org = Organization::with('plan')->findOrFail($id)->makeVisible('subscription_note');

        return [
            'organization' => $org->only(['id', 'name', 'phone', 'email', 'address', 'city', 'state', 'country', 'currency', 'gstin', 'tax_regime', 'plan_id', 'subscription_status', 'subscription_ends_at', 'subscription_note', 'created_at', 'subscription']),
            'users' => $org->users()->orderByRaw("role = 'admin' desc")->get(['id', 'name', 'phone', 'email', 'role', 'is_active', 'last_login_at']),
            'payments' => $org->subscriptionPayments()->with(['plan:id,name', 'creator:id,name'])->latest()->limit(100)->get(),
        ];
    }

    public function extend(Request $request, int $id)
    {
        $org = Organization::findOrFail($id);
        $data = $request->validate([
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'months' => ['required_without_all:until,no_end', 'nullable', 'integer', 'between:1,120'],
            'until' => ['nullable', 'date', 'after_or_equal:today'],
            'no_end' => ['sometimes', 'boolean'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['nullable', 'string', 'max:10'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $this->subscriptions->extend($org, $data, $request->user());

        return $this->organization($id);
    }

    public function status(Request $request, int $id)
    {
        $org = Organization::findOrFail($id);
        $data = $request->validate([
            'status' => ['required', Rule::in(Subscriptions::STATUSES)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $org->forceFill(['subscription_status' => $data['status']] + (array_key_exists('note', $data) ? ['subscription_note' => $data['note']] : []))->save();

        return $this->organization($id);
    }

    public function plans()
    {
        return Plan::orderBy('sort')->orderBy('price')->get();
    }

    private function planRules(?Plan $plan = null): array
    {
        return [
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/', Rule::unique('plans', 'code')->ignore($plan?->id)],
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'string', 'max:10'],
            'interval_months' => ['required', 'integer', 'between:1,120'],
            'max_users' => ['nullable', 'integer', 'between:1,10000'],
            'is_active' => ['boolean'],
            'sort' => ['nullable', 'integer', 'between:0,1000'],
        ];
    }

    public function storePlan(Request $request)
    {
        $request->merge(['currency' => strtoupper((string) $request->input('currency'))]);

        return response()->json(Plan::create($request->validate($this->planRules())), 201);
    }

    public function updatePlan(Request $request, Plan $plan)
    {
        $request->merge(['currency' => strtoupper((string) $request->input('currency'))]);
        $plan->update($request->validate($this->planRules($plan)));

        return $plan;
    }

    public function destroyPlan(Plan $plan)
    {
        // Plans in use (or with payment history) are switched off instead of deleted.
        if (Organization::where('plan_id', $plan->id)->exists() || \App\Models\SubscriptionPayment::where('plan_id', $plan->id)->exists()) {
            $plan->update(['is_active' => false]);

            return response()->json(['message' => 'This plan is in use, so it was switched off instead of deleted.', 'plan' => $plan]);
        }
        $plan->delete();

        return response()->noContent();
    }

    public function settings()
    {
        return ['settings' => PlatformSetting::all_(), 'gateways' => $this->gateways->list(), 'online_ready' => $this->gateways->onlineEnabled()];
    }

    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'online_payments' => ['sometimes', 'boolean'],
            'gateway' => ['sometimes', Rule::in(array_keys(config('saas.gateways', [])))],
            'trial_days' => ['sometimes', 'integer', 'between:0,365'],
            'grace_days' => ['sometimes', 'integer', 'between:0,90'],
            'support_contact' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);
        PlatformSetting::put($data);

        return $this->settings();
    }
}
