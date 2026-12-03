<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PlatformSetting::flush();
        config(['saas.razorpay' => ['key_id' => 'rzp_test_x', 'key_secret' => 'secret', 'webhook_secret' => 'whsec']]);
    }

    private function superAdmin(): User
    {
        $u = $this->createOrgUser();
        $u->forceFill(['is_super_admin' => true])->save();
        Sanctum::actingAs($u);

        return $u;
    }

    private function expire(Organization $org, int $daysAgo = 30): void
    {
        $org->forceFill(['subscription_status' => 'active', 'subscription_ends_at' => now()->subDays($daysAgo)])->save();
    }

    #[Test]
    public function existing_organizations_stay_active_with_no_end_date(): void
    {
        $user = $this->signIn();
        $this->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('organization.subscription.status', 'active')
            ->assertJsonPath('organization.subscription.locked', false)
            ->assertJsonPath('organization.subscription.ends_at', null)
            ->assertJsonPath('super_admin', false);
        $this->postJson('/api/contacts', ['type' => 'customer', 'name' => 'Ravi'])->assertCreated();
        $this->assertSame(3, Plan::count()); // seeded plans
    }

    #[Test]
    public function new_signups_get_a_trial(): void
    {
        PlatformSetting::put(['trial_days' => 10]);
        $res = $this->postJson('/api/auth/register', [
            'name' => 'A', 'organization_name' => 'New Co', 'phone' => '9876511111', 'email' => 'new@example.com',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ])->assertCreated();
        $res->assertJsonPath('user.organization.subscription.status', 'trial')
            ->assertJsonPath('user.organization.subscription.days_left', 11);
    }

    #[Test]
    public function an_expired_organization_is_read_only_after_the_grace_days(): void
    {
        $user = $this->signIn();
        PlatformSetting::put(['grace_days' => 7]);

        $this->expire($user->organization, 3); // inside grace: still works, with a warning
        $this->getJson('/api/organization')->assertJsonPath('subscription.status', 'grace');
        $this->postJson('/api/contacts', ['type' => 'customer', 'name' => 'Ravi'])->assertCreated();

        $this->expire($user->organization, 30);
        $this->getJson('/api/contacts')->assertOk(); // can still view
        $this->getJson('/api/reports/dashboard')->assertOk();
        $this->postJson('/api/contacts', ['type' => 'customer', 'name' => 'Sita'])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_locked');
        $this->getJson('/api/subscription')->assertOk()->assertJsonPath('subscription.status', 'expired');
        $this->putJson('/api/auth/profile', ['name' => 'Still me'])->assertOk(); // account basics still work
    }

    #[Test]
    public function a_suspended_organization_is_read_only(): void
    {
        $user = $this->signIn();
        $user->organization->forceFill(['subscription_status' => 'suspended'])->save();
        $this->postJson('/api/contacts', ['type' => 'customer', 'name' => 'Ravi'])->assertStatus(402);
    }

    #[Test]
    public function only_super_admins_can_use_the_platform_api(): void
    {
        $this->signIn();
        $this->getJson('/api/platform/organizations')->assertForbidden();
        $this->putJson('/api/platform/settings', ['online_payments' => true])->assertForbidden();
    }

    #[Test]
    public function super_admin_access_can_come_from_the_env_list(): void
    {
        $u = $this->createOrgUser();
        $u->update(['phone' => '+919000000001']);
        config(['saas.super_admin_phones' => ['90000 00001', '+91 90000 00001']]);
        Sanctum::actingAs($u);
        $this->getJson('/api/platform/organizations')->assertOk();
    }

    #[Test]
    public function super_admin_extends_an_expired_client_manually(): void
    {
        $client = $this->createOrgUser();
        $this->expire($client->organization, 40);
        $this->superAdmin();
        $plan = Plan::where('code', 'standard-yearly-inr')->first();

        $res = $this->postJson("/api/platform/organizations/{$client->organization_id}/extend", [
            'plan_id' => $plan->id, 'months' => 12, 'amount' => 4990, 'reference' => 'UPI 123',
        ])->assertOk();
        $res->assertJsonPath('organization.subscription.status', 'active')
            ->assertJsonPath('organization.subscription.plan.name', $plan->name);

        $org = $client->organization->fresh();
        $this->assertTrue($org->subscription_ends_at->between(now()->addMonths(12)->startOfDay(), now()->addMonths(12)->endOfDay()));
        $this->assertDatabaseHas('subscription_payments', ['organization_id' => $org->id, 'source' => 'manual', 'reference' => 'UPI 123', 'status' => 'paid']);

        // Extending again adds on top of the remaining time.
        $this->postJson("/api/platform/organizations/{$org->id}/extend", ['months' => 1])->assertOk();
        $this->assertTrue($org->fresh()->subscription_ends_at->greaterThan(now()->addMonths(13)->subDay()));

        // A fixed date, then no end date.
        $this->postJson("/api/platform/organizations/{$org->id}/extend", ['until' => now()->addDays(5)->toDateString()])->assertOk();
        $this->assertSame(now()->addDays(5)->toDateString(), $org->fresh()->subscription_ends_at->toDateString());
        $this->postJson("/api/platform/organizations/{$org->id}/extend", ['no_end' => true])->assertOk();
        $this->assertNull($org->fresh()->subscription_ends_at);

        $this->postJson("/api/platform/organizations/{$org->id}/status", ['status' => 'suspended', 'note' => 'unpaid'])
            ->assertJsonPath('organization.subscription.status', 'suspended');
        $this->getJson('/api/platform/organizations?filter=suspended')->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.subscription_note', 'unpaid')->assertJsonPath('data.0.users_count', 1);
    }

    #[Test]
    public function super_admin_manages_plans_and_settings(): void
    {
        $this->superAdmin();
        $id = $this->postJson('/api/platform/plans', ['code' => 'pro-aed', 'name' => 'Pro', 'price' => 99, 'currency' => 'aed', 'interval_months' => 1, 'is_active' => true])
            ->assertCreated()->assertJsonPath('currency', 'AED')->json('id');
        $this->putJson("/api/platform/plans/$id", ['code' => 'pro-aed', 'name' => 'Pro+', 'price' => 120, 'currency' => 'AED', 'interval_months' => 1])
            ->assertOk()->assertJsonPath('name', 'Pro+');
        $this->deleteJson("/api/platform/plans/$id")->assertNoContent();

        $this->getJson('/api/platform/settings')->assertJsonPath('settings.online_payments', false)
            ->assertJsonPath('gateways.0.id', 'razorpay');
        $this->putJson('/api/platform/settings', ['online_payments' => true, 'grace_days' => 3, 'support_contact' => 'WhatsApp 90000'])
            ->assertOk()->assertJsonPath('settings.online_payments', true)->assertJsonPath('online_ready', true);
    }

    #[Test]
    public function checkout_is_refused_while_online_payments_are_off(): void
    {
        $this->signIn();
        $plan = Plan::where('currency', 'INR')->first();
        $this->postJson('/api/subscription/checkout', ['plan_id' => $plan->id])->assertStatus(422);
        $this->getJson('/api/subscription')->assertJsonPath('subscription.online_payments', false);
    }

    #[Test]
    public function a_razorpay_payment_activates_the_organization(): void
    {
        PlatformSetting::put(['online_payments' => true]);
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_ABC', 'amount' => 499000, 'currency' => 'INR'])]);
        $user = $this->signIn();
        $this->expire($user->organization, 40);
        $plan = Plan::where('code', 'standard-yearly-inr')->first();

        $res = $this->postJson('/api/subscription/checkout', ['plan_id' => $plan->id])->assertOk()
            ->assertJsonPath('gateway', 'razorpay')->assertJsonPath('checkout.order_id', 'order_ABC')
            ->assertJsonPath('checkout.amount', 499000);
        Http::assertSent(fn ($r) => $r['amount'] === 499000 && $r['currency'] === 'INR');
        $paymentId = $res->json('payment_id');

        $this->postJson('/api/subscription/verify', ['payment_id' => $paymentId, 'payload' => ['razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'forged']])
            ->assertStatus(422);

        $sig = hash_hmac('sha256', 'order_ABC|pay_1', 'secret');
        $this->postJson('/api/subscription/verify', ['payment_id' => $paymentId, 'payload' => ['razorpay_order_id' => 'order_ABC', 'razorpay_payment_id' => 'pay_1', 'razorpay_signature' => $sig]])
            ->assertOk()->assertJsonPath('subscription.status', 'active');
        $end = $user->organization->fresh()->subscription_ends_at;
        $this->assertSame(now()->addMonths(12)->toDateString(), $end->toDateString());

        // The webhook for the same order doesn't extend a second time.
        $body = json_encode(['event' => 'order.paid', 'payload' => ['order' => ['entity' => ['id' => 'order_ABC']], 'payment' => ['entity' => ['id' => 'pay_1']]]]);
        $this->call('POST', '/api/webhooks/payments/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec')], $body)->assertOk();
        $this->assertEquals($end, $user->organization->fresh()->subscription_ends_at);
        $this->assertSame(1, SubscriptionPayment::where('status', 'paid')->count());
    }

    #[Test]
    public function the_webhook_activates_when_the_browser_never_came_back(): void
    {
        $user = $this->createOrgUser();
        $this->expire($user->organization, 40);
        $payment = SubscriptionPayment::create([
            'organization_id' => $user->organization_id, 'source' => 'online', 'gateway' => 'razorpay', 'gateway_order_id' => 'order_XYZ',
            'status' => 'created', 'amount' => 499, 'currency' => 'INR', 'months' => 1,
        ]);
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_9', 'order_id' => 'order_XYZ']]]]);

        $this->call('POST', '/api/webhooks/payments/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => 'bad'], $body)->assertStatus(400);
        $this->call('POST', '/api/webhooks/payments/razorpay', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec')], $body)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('pay_9', $payment->fresh()->gateway_payment_id);
        $this->assertFalse($user->organization->fresh()->subscription['locked']);
    }

    #[Test]
    public function a_plan_can_limit_active_users(): void
    {
        $user = $this->signIn();
        $plan = Plan::create(['code' => 'solo', 'name' => 'Solo', 'price' => 1, 'currency' => 'INR', 'interval_months' => 1, 'max_users' => 1]);
        $user->organization->forceFill(['plan_id' => $plan->id])->save();
        $this->postJson('/api/users', ['name' => 'B', 'phone' => '9876522222', 'role' => 'staff', 'password' => 'Secret123'])
            ->assertStatus(422);
    }

    #[Test]
    public function the_super_admin_command_grants_access(): void
    {
        $u = $this->createOrgUser();
        $u->update(['phone' => '+919000000002']);
        $this->artisan('saas:super-admin', ['login' => '90000 00002'])->assertSuccessful();
        $this->assertTrue($u->fresh()->isSuperAdmin());

        $e = $this->createOrgUser();
        $e->update(['email' => 'Owner@Example.com']);
        $this->artisan('saas:super-admin', ['login' => 'owner@example.com'])->assertSuccessful();
        $this->assertTrue($e->fresh()->isSuperAdmin());
    }

    #[Test]
    public function super_admin_access_can_come_from_an_email_list(): void
    {
        $u = $this->createOrgUser();
        $u->update(['email' => 'Boss@VelouraOne.in']);
        config(['saas.super_admin_emails' => ['boss@velouraone.in']]);
        Sanctum::actingAs($u);
        $this->getJson('/api/platform/organizations')->assertOk();
    }
}
