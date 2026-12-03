<?php

namespace Tests\Feature;

use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmailLoginTest extends TestCase
{
    use RefreshDatabase;

    private function sendCode(string $email): ?string
    {
        $this->postJson('/api/auth/email/code', ['email' => $email])->assertOk();
        $code = null;
        Mail::assertSent(LoginCodeMail::class, function (LoginCodeMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    #[Test]
    public function a_user_signs_in_with_a_code_sent_to_their_email(): void
    {
        Mail::fake();
        $user = $this->createOrgUser();
        $user->update(['email' => 'Owner@Shop.com']);

        $code = $this->sendCode('  owner@shop.COM ');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        Mail::assertSent(LoginCodeMail::class, fn ($m) => $m->hasTo('Owner@Shop.com'));
        $this->assertNotSame($code, LoginCode::first()->code_hash, 'only a hash is stored');

        $this->postJson('/api/auth/email/verify', ['email' => 'owner@shop.com', 'code' => $code])
            ->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'organization']])
            ->assertJsonPath('user.id', $user->id);

        // A code works once.
        $this->postJson('/api/auth/email/verify', ['email' => 'owner@shop.com', 'code' => $code])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    #[Test]
    public function unknown_emails_get_the_same_answer_and_no_mail(): void
    {
        Mail::fake();
        $this->postJson('/api/auth/email/code', ['email' => 'nobody@example.com'])
            ->assertOk()->assertJsonStructure(['message']);
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_code_dies_after_five_wrong_tries_and_when_expired(): void
    {
        Mail::fake();
        $this->createOrgUser()->update(['email' => 'a@b.com']);
        $code = $this->sendCode('a@b.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/email/verify', ['email' => 'a@b.com', 'code' => $wrong])->assertUnprocessable();
        }
        $this->postJson('/api/auth/email/verify', ['email' => 'a@b.com', 'code' => $code])->assertUnprocessable();

        $this->travel(61)->seconds(); // one code a minute per inbox
        Mail::fake();
        $code = $this->sendCode('a@b.com');
        $this->travel(11)->minutes();
        $this->postJson('/api/auth/email/verify', ['email' => 'a@b.com', 'code' => $code])->assertUnprocessable();
    }

    #[Test]
    public function a_new_code_replaces_the_old_one(): void
    {
        Mail::fake();
        $this->createOrgUser()->update(['email' => 'a@b.com']);
        $first = $this->sendCode('a@b.com');
        $this->travel(61)->seconds(); // one code a minute per inbox
        Mail::fake();
        $second = $this->sendCode('a@b.com');

        if ($first !== $second) {
            $this->postJson('/api/auth/email/verify', ['email' => 'a@b.com', 'code' => $first])->assertUnprocessable();
        }
        $this->postJson('/api/auth/email/verify', ['email' => 'a@b.com', 'code' => $second])->assertOk();
    }

    #[Test]
    public function code_requests_are_rate_limited_per_email(): void
    {
        Mail::fake();
        $this->createOrgUser()->update(['email' => 'a@b.com']);
        $this->postJson('/api/auth/email/code', ['email' => 'a@b.com'])->assertOk();
        $this->postJson('/api/auth/email/code', ['email' => 'A@B.com'])->assertStatus(429);
    }

    #[Test]
    public function deactivated_users_and_shared_emails_get_no_code(): void
    {
        Mail::fake();
        $this->createOrgUser()->update(['email' => 'off@b.com', 'is_active' => false]);
        $this->createOrgUser()->update(['email' => 'shared@b.com']);
        $this->createOrgUser()->update(['email' => 'shared@b.com']);

        $this->postJson('/api/auth/email/code', ['email' => 'off@b.com'])->assertOk();
        $this->postJson('/api/auth/email/code', ['email' => 'shared@b.com'])->assertOk();
        Mail::assertNothingSent();
    }

    #[Test]
    public function email_login_is_off_until_the_server_can_send_mail(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['mail.default' => 'log']);
        $this->getJson('/api/auth/login-options')->assertOk()->assertJsonPath('email_code', false);
    }

    #[Test]
    public function password_login_still_works_for_users_without_email(): void
    {
        $this->createOrgUser()->update(['phone' => '7356035113', 'email' => null]);
        $this->postJson('/api/auth/login', ['phone' => '7356035113', 'password' => 'Secret123'])->assertOk();
    }

    #[Test]
    public function emails_must_be_unique_between_users(): void
    {
        $this->createOrgUser()->update(['email' => 'taken@b.com']);
        $this->signIn();

        $this->postJson('/api/users', [
            'name' => 'Staff', 'phone' => '9876512345', 'email' => 'Taken@B.com', 'role' => 'staff', 'password' => 'Secret123',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/users', [
            'name' => 'Staff', 'phone' => '9876512345', 'email' => 'Staff@B.com', 'role' => 'staff', 'password' => 'Secret123',
        ])->assertCreated()->assertJsonPath('email', 'staff@b.com');
    }

    #[Test]
    public function registration_needs_an_email(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'X', 'organization_name' => 'Y', 'phone' => '9876500009',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }
}
