<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A subscription purchased through the WordPress frontend, synced in by
 * WordPressUserProvisioningService. Deliberately separate from
 * SubscriptionPlan/PackageSubscription, which are the existing in-app
 * (manual, no live Stripe) plan-picker tables - this one is keyed by the
 * external customer/subscription ids so repeated sync calls stay idempotent.
 */
class WordPressSubscription extends Model
{
    use HasFactory;

    // Eloquent's snake_case guess for "WordPressSubscription" is
    // word_press_subscriptions (every capital starts a new word) - not the
    // table name from the migration.
    protected $table = 'wordpress_subscriptions';

    protected $fillable = [
        'user_id',
        'external_customer_id',
        'external_subscription_id',
        'external_payment_reference',
        'plan',
        'status',
        'payment_status',
        'disputed_at',
        'dispute_status',
        'granted_days',
        'starts_at',
        'expires_at',
        'stripe_event_created_at',
        'last_paid_through_at',
        'plan_key',
        'payment_type',
        'payment_amount',
        'payment_currency',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'stripe_event_created_at' => 'datetime',
        'last_paid_through_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        // A payment under chargeback grants nothing from the moment the
        // dispute opens, whatever its own status column still says. Checked
        // here as well as in the entitlement replay so that any caller
        // reading a single row gets the same answer.
        if ($this->isDisputeBlocking()) {
            return false;
        }

        return $this->status === 'active'
            && $this->payment_status === 'paid'
            && (! $this->expires_at || $this->expires_at->isFuture());
    }

    /** Is a chargeback currently holding this payment's access back? */
    public function isDisputeBlocking(): bool
    {
        return $this->dispute_status !== null
            && in_array(
                $this->dispute_status,
                \App\Services\SubscriptionEntitlementCalculator::BLOCKING_DISPUTE_STATES,
                true
            );
    }
}
