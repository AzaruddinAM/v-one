<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** php artisan saas:super-admin you@example.com   (or a phone number; add --remove to take it away) */
class MakeSuperAdmin extends Command
{
    protected $signature = 'saas:super-admin {login : Email or phone of an existing user} {--remove}';

    protected $description = 'Give (or take away) super admin access: manage every organization and its subscription';

    public function handle(): int
    {
        $login = trim((string) $this->argument('login'));
        $user = str_contains($login, '@') ? $this->byEmail($login) : $this->byPhone($login);
        if (! $user) {
            $this->error("No single user found for $login.");

            return self::FAILURE;
        }
        $user->forceFill(['is_super_admin' => ! $this->option('remove')])->save();
        $this->info($user->name.' ('.($user->email ?: $user->phone).') is '.($this->option('remove') ? 'no longer' : 'now').' a super admin.');

        return self::SUCCESS;
    }

    private function byEmail(string $email): ?User
    {
        $matches = User::whereRaw('lower(email) = ?', [strtolower($email)])->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function byPhone(string $raw): ?User
    {
        $phone = User::normalizePhone($raw);
        $user = User::where('phone', $phone)->first();
        if (! $user) {
            // Typed without the country code: accept it when exactly one login ends with those digits.
            $matches = User::where('phone', 'like', '%'.ltrim($phone, '+'))->limit(2)->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
        }

        return $user;
    }
}
