<?php

namespace App\Services\Auth;

use App\Mail\LoginCodeMail;
use App\Models\LoginCode;
use App\Models\User;
use App\Services\OrgMailer;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sign in with a one-time code sent to the user's email.
 * Uses the server's own mailer (MAIL_* in .env), never an organization's SMTP.
 */
class EmailLogin
{
    public const MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public static function normalize(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    /** The server can actually deliver mail (log / array mailers only write to a file or memory). */
    public static function available(): bool
    {
        return OrgMailer::serverReady();
    }

    /** The one active user with this email, or null (none, or more than one sharing it). */
    public static function findUser(string $email): ?User
    {
        $matches = User::whereRaw('lower(email) = ?', [self::normalize($email)])->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** Emails a fresh code. Earlier unused codes stop working. Returns false when no code was sent. */
    public function send(string $email, ?string $ip = null): bool
    {
        $user = self::findUser($email);
        if (! $user || ! $user->is_active) {
            return false;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        LoginCode::where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
        $row = LoginCode::create([
            'user_id' => $user->id, 'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::MINUTES), 'ip' => $ip,
        ]);

        try {
            Mail::mailer()->to($user->email, $user->name)->send(new LoginCodeMail($code, $user->name, self::MINUTES));
        } catch (\Throwable $e) {
            $row->update(['used_at' => now()]);
            Log::warning('Sign-in code email failed: '.OrgMailer::explain($e));

            throw $e;
        }

        return true;
    }

    /** The user when the code is right; null otherwise. Each wrong guess counts against the code. */
    public function verify(string $email, string $code): ?User
    {
        $user = self::findUser($email);
        if (! $user) {
            return null;
        }
        $row = LoginCode::where('user_id', $user->id)->whereNull('used_at')->latest('id')->first();
        if (! $row || $row->expires_at->isPast() || $row->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }
        if (! Hash::check($code, $row->code_hash)) {
            $row->increment('attempts');

            return null;
        }
        $row->update(['used_at' => now()]);

        return $user;
    }
}
