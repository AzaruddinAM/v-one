<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One extension of an organization's subscription: a manual activation or an online payment. */
class SubscriptionPayment extends Model
{
    protected $fillable = [
        'organization_id', 'plan_id', 'source', 'gateway', 'gateway_order_id', 'gateway_payment_id', 'status',
        'amount', 'currency', 'months', 'period_start', 'period_end', 'reference', 'note', 'created_by', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'months' => 'integer',
            'period_start' => 'datetime', 'period_end' => 'datetime', 'paid_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
