<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Services\Billing\Gateways;
use App\Services\Billing\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/** Settings → Subscription: an organization sees its plan and, when switched on, pays online. */
class SubscriptionController extends Controller
{
    public function __construct(private readonly Subscriptions $subscriptions, private readonly Gateways $gateways) {}

    private function plansFor(Organization $org)
    {
        $plans = Plan::where('is_active', true)->orderBy('sort')->orderBy('price')->get();
        $own = $plans->where('currency', $org->currency)->values();

        return $own->isNotEmpty() ? $own : $plans;
    }

    public function show(Request $request)
    {
        $org = $request->user()->organization;

        return [
            'subscription' => $this->subscriptions->state($org),
            'plans' => $this->plansFor($org),
            'history' => $org->subscriptionPayments()->with('plan:id,name')->where('status', 'paid')
                ->latest('paid_at')->limit(50)
                ->get(['id', 'plan_id', 'source', 'gateway', 'gateway_payment_id', 'amount', 'currency', 'months', 'period_start', 'period_end', 'reference', 'paid_at']),
        ];
    }

    public function checkout(Request $request)
    {
        $data = $request->validate(['plan_id' => ['required', 'integer']]);
        $org = $request->user()->organization;
        abort_unless($this->gateways->onlineEnabled(), 422, 'Online payment is not available right now. Please contact us to renew.');
        $plan = $this->plansFor($org)->firstWhere('id', $data['plan_id']);
        abort_unless($plan && (float) $plan->price > 0, 422, 'Please choose a valid plan.');

        $gateway = $this->gateways->active();
        $payment = SubscriptionPayment::create([
            'organization_id' => $org->id, 'plan_id' => $plan->id, 'source' => 'online', 'gateway' => $gateway->id(),
            'status' => 'created', 'amount' => $plan->price, 'currency' => $plan->currency, 'months' => $plan->interval_months,
            'created_by' => $request->user()->id,
        ]);

        try {
            $checkout = $gateway->checkout($payment->setRelation('plan', $plan), $org, $request->user());
        } catch (\Throwable $e) {
            Log::warning('Subscription checkout failed', ['payment' => $payment->id, 'error' => $e->getMessage()]);
            $payment->update(['status' => 'failed', 'note' => 'Could not start checkout']);
            abort(502, 'Could not reach the payment gateway. Please try again in a minute.');
        }

        return ['payment_id' => $payment->id, 'gateway' => $gateway->id(), 'checkout' => $checkout];
    }

    public function verify(Request $request)
    {
        $data = $request->validate(['payment_id' => ['required', 'integer'], 'payload' => ['required', 'array']]);
        $org = $request->user()->organization;
        $payment = $org->subscriptionPayments()->where('source', 'online')->findOrFail($data['payment_id']);
        $gateway = $this->gateways->get((string) $payment->gateway);
        abort_unless($gateway, 422, 'Unknown payment gateway.');

        $gatewayPaymentId = $payment->status === 'paid' ? $payment->gateway_payment_id : $gateway->verify($payment, $data['payload']);
        abort_unless($gatewayPaymentId, 422, 'We could not confirm this payment. If money was taken, it will be matched automatically within a few minutes, or contact us.');
        $this->subscriptions->markPaid($payment, $gatewayPaymentId);

        return ['subscription' => $this->subscriptions->state($org->fresh()), 'organization' => $org->fresh()];
    }

    /** Server-to-server confirmation from the gateway (backup for a closed browser). */
    public function webhook(Request $request, string $gateway)
    {
        $g = $this->gateways->get($gateway);
        abort_unless($g, 404);
        $result = $g->webhook($request);
        if ($result && ! empty($result['order_id'])) {
            $payment = SubscriptionPayment::where('gateway', $g->id())->where('gateway_order_id', $result['order_id'])->first();
            if ($payment) {
                $this->subscriptions->markPaid($payment, $result['payment_id'] ?? null);
            }
        }

        return response()->json(['ok' => true]);
    }
}
