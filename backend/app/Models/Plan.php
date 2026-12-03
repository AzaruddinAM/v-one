<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A subscription plan sold to organizations (price per interval, optional user limit). */
class Plan extends Model
{
    protected $fillable = ['code', 'name', 'description', 'price', 'currency', 'interval_months', 'max_users', 'is_active', 'sort'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'interval_months' => 'integer', 'max_users' => 'integer', 'is_active' => 'boolean', 'sort' => 'integer'];
    }
}
