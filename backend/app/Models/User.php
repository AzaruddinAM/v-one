<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['admin', 'accountant', 'staff'];

    protected $fillable = ['organization_id', 'name', 'phone', 'email', 'password', 'role', 'is_active', 'last_login_at'];

    protected $hidden = ['password', 'remember_token', 'is_super_admin'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'is_super_admin' => 'boolean',
        ];
    }

    /** Sent to the app so it can show the Super admin screen. */
    protected $appends = ['super_admin'];

    protected function superAdmin(): Attribute
    {
        return Attribute::get(fn () => $this->isSuperAdmin());
    }

    /** Runs the v-one platform: sees every organization and can extend subscriptions. */
    public function isSuperAdmin(): bool
    {
        if ($this->is_super_admin) {
            return true;
        }
        if ($this->email && in_array(strtolower($this->email), config('saas.super_admin_emails', []), true)) {
            return true;
        }
        $phones = array_map(fn ($p) => self::normalizePhone($p), config('saas.super_admin_phones', []));

        return $this->phone && in_array($this->phone, $phones, true);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Normalise a phone number: keep digits and a leading "+". */
    public static function normalizePhone(?string $phone): string
    {
        $phone = trim((string) $phone);
        $plus = str_starts_with($phone, '+') ? '+' : '';

        return $plus.preg_replace('/\D+/', '', $phone);
    }
}
