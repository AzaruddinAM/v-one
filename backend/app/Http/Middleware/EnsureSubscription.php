<?php

namespace App\Http\Middleware;

use App\Services\Billing\Subscriptions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When an organization's subscription has run out (after the grace days) or it is
 * suspended, it becomes read only: viewing, reports and exports still work, but
 * anything that adds or changes data answers 402 until the subscription is renewed.
 */
class EnsureSubscription
{
    /** Always allowed, so people can sign out, fix their profile and pay. */
    private const ALWAYS = ['api/auth/*', 'api/subscription', 'api/subscription/*', 'api/platform/*'];

    public function __construct(private readonly Subscriptions $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $request->isMethodSafe() || $request->is(...self::ALWAYS) || $user->isSuperAdmin()) {
            return $next($request);
        }
        $org = $user->organization;
        if ($org && $this->subscriptions->isLocked($org)) {
            $suspended = $org->subscription_status === 'suspended';

            return response()->json([
                'message' => $suspended
                    ? 'This organization is suspended. Your data is safe and can still be viewed. Please contact support.'
                    : 'Your subscription has ended. Your data is safe and can still be viewed. Renew in Settings → Subscription to add or change records.',
                'code' => 'subscription_locked',
            ], 402);
        }

        return $next($request);
    }
}
