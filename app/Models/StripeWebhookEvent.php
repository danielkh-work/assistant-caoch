<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per processed Stripe event id - the idempotency ledger for
 * StripeWebhookController. Existence of a row means "do not process this
 * event again," checked before touching any subscription/user state.
 */
class StripeWebhookEvent extends Model
{
    protected $fillable = [
        'stripe_event_id',
        'type',
        'stripe_created_at',
    ];

    protected $casts = [
        'stripe_created_at' => 'datetime',
    ];
}
