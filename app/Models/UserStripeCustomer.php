<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An additional Stripe customer id proven to belong to a dashboard account.
 *
 * See the migration for why this exists. The short version: one person can
 * reach Stripe as more than one Customer - guest checkout once, signed in
 * the next time - and refusing the second purchase is wrong, while linking
 * it on a matching email alone would let anyone attach a payment to anyone
 * else's account.
 */
class UserStripeCustomer extends Model
{
    use HasFactory;

    public const VERIFIED_VIA_STRIPE_CUSTOMER = 'stripe_customer';
    public const VERIFIED_VIA_MANUAL = 'manual';

    protected $fillable = [
        'user_id',
        'external_customer_id',
        'verified_via',
        'proved_by_payment_reference',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
