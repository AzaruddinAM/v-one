<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Global settings for the whole v-one platform (not per organization), e.g. whether
 * online subscription payments are switched on. Values are stored as JSON.
 */
class PlatformSetting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    private static ?array $cache = null;

    /** All settings, with config('saas.defaults') filling the gaps. */
    public static function all_(): array
    {
        if (self::$cache === null) {
            $stored = Schema::hasTable('platform_settings')
                ? self::query()->pluck('value', 'key')->map(fn ($v) => json_decode((string) $v, true))->all()
                : [];
            self::$cache = array_merge(config('saas.defaults'), $stored);
        }

        return self::$cache;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all_()[$key] ?? $default;
    }

    public static function put(array $values): void
    {
        foreach ($values as $key => $value) {
            self::query()->updateOrCreate(['key' => $key], ['value' => json_encode($value)]);
        }
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }
}
