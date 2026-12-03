<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** php artisan saas:super-admin 9876543210        (add --remove to take it away) */
class MakeSuperAdmin extends Command
{
    protected $signature = 'saas:super-admin {phone : Login phone of an existing user} {--remove}';

    protected $description = 'Give (or take away) super admin access: manage every organization and its subscription';

    public function handle(): int
    {
        $phone = User::normalizePhone($this->argument('phone'));
        $user = User::where('phone', $phone)->first();
        if (! $user) {
            // Typed without the country code: accept it when exactly one login ends with those digits.
            $matches = User::where('phone', 'like', '%'.ltrim($phone, '+'))->limit(2)->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
        }
        if (! $user) {
            $this->error("No user with phone $phone.");

            return self::FAILURE;
        }
        $user->forceFill(['is_super_admin' => ! $this->option('remove')])->save();
        $this->info($user->name.' ('.$user->phone.') is '.($this->option('remove') ? 'no longer' : 'now').' a super admin.');

        return self::SUCCESS;
    }
}
