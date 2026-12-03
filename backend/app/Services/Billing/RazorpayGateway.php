<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Razorpay Standard Checkout: the server creates an order, the browser opens
 * checkout.js, and the result is confirmed by its HMAC signature (and by the
 * order.paid / payment.captured webhook as a backup).
 */
class RazorpayGateway implements PaymentGateway
{
    private const API = 'https://api.razorpay.com/v1';

    public function id(): string
    {
        return 'razorpay';
    }

    public function label(): string
    {
        return 'Razorpay';
    }

    private function cfg(string $key): ?string
    {
        return config("saas.razorpay.$key") ?: null;
    }

    public function isConfigured(): bool
    {
        return (bool) ($this->cfg('key_id') && $this->cfg('key_secret'));
    }

    public function checkout(SubscriptionPayment $payment, Organization $org, User $user): array
    {
        $amount = (int) round(((float) $payment->amount) * 100); // paise / fils
        $order = Http::withBasicAuth($this->cfg('key_id'), $this->cfg('key_secret'))
            ->acceptJson()->timeout(20)
            ->post(self::API.'/orders', [
                'amount' => $amount,
                'currency' => $payment->currency,
                'receipt' => 'sub_'.$payment->id,
                'notes' => ['organization_id' => (string) $org->id, 'subscription_payment_id' => (string) $payment->id],
            ])->throw()->json();

        $payment->update(['gateway_order_id' => $order['id']]);

        return [
            'key' => $this->cfg('key_id'),
            'order_id' => $order['id'],
            'amount' => $amount,
            'currency' => $payment->currency,
            'name' => config('app.name'),
            'description' => $payment->plan?->name ?? 'Subscription',
            'prefill' => array_filter(['name' => $user->name, 'contact' => $user->phone, 'email' => $user->email ?: $org->email]),
        ];
    }

    public function verify(SubscriptionPayment $payment, array $payload): ?string
    {
        $paymentId = (string) ($payload['razorpay_payment_id'] ?? '');
        $signature = (string) ($payload['razorpay_signature'] ?? '');
        if (! $paymentId || ! $signature || ! $payment->gateway_order_id) {
            return null;
        }
        // Use the order id we stored, never the one the browser sends back.
        $expected = hash_hmac('sha256', $payment->gateway_order_id.'|'.$paymentId, (string) $this->cfg('key_secret'));

        return hash_equals($expected, $signature) ? $paymentId : null;
    }

    public function webhook(Request $request): ?array
    {
        $secret = $this->cfg('webhook_secret');
        abort_unless($secret, 400, 'Webhook secret not configured.');
        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        abort_unless(hash_equals($expected, (string) $request->header('X-Razorpay-Signature')), 400, 'Invalid signature.');

        $event = $request->input('event');
        $paymentEntity = $request->input('payload.payment.entity', []);
        if ($event === 'order.paid') {
            return ['order_id' => $request->input('payload.order.entity.id'), 'payment_id' => $paymentEntity['id'] ?? null];
        }
        if ($event === 'payment.captured' && ! empty($paymentEntity['order_id'])) {
            return ['order_id' => $paymentEntity['order_id'], 'payment_id' => $paymentEntity['id'] ?? null];
        }

        return null;
    }
}
