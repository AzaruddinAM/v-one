<?php

namespace App\Services\Billing;

use App\Models\Organization;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * A payment provider for subscription fees. Razorpay is built in; another provider
 * (Stripe, Telr, PayTabs…) only needs this interface and a line in config/saas.php.
 */
interface PaymentGateway
{
    public function id(): string;

    public function label(): string;

    /** Keys are present in .env, so payments can be taken. */
    public function isConfigured(): bool;

    /**
     * Create the order with the provider, store its id in $payment->gateway_order_id and
     * return what the browser needs: either {"redirect_url": "..."} for a hosted page,
     * or the provider's own checkout options (see subscription-settings.ts).
     */
    public function checkout(SubscriptionPayment $payment, Organization $org, User $user): array;

    /** Check what the browser sent back after paying. Returns the provider's payment id, or null when invalid. */
    public function verify(SubscriptionPayment $payment, array $payload): ?string;

    /**
     * Read a server-to-server notification. Returns ['order_id' => ..., 'payment_id' => ...]
     * when it confirms a payment, null when the event can be ignored. Aborts on a bad signature.
     */
    public function webhook(Request $request): ?array;
}
