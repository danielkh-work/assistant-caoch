<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Stripe chargeback against one payment.
 *
 * One row per dispute, updated by all five dispute events. The status
 * strings are Stripe's own, plus FUNDS_WITHDRAWN, which is not a Stripe
 * dispute status but a state we care about: the money has been taken back
 * while the dispute is still open, and access must not continue.
 */
class PaymentDispute extends Model
{
    use HasFactory;

    public const STATUS_WARNING_NEEDS_RESPONSE = 'warning_needs_response';
    public const STATUS_WARNING_UNDER_REVIEW = 'warning_under_review';
    public const STATUS_WARNING_CLOSED = 'warning_closed';
    public const STATUS_NEEDS_RESPONSE = 'needs_response';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_WON = 'won';
    public const STATUS_LOST = 'lost';
    public const STATUS_FUNDS_WITHDRAWN = 'funds_withdrawn';

    protected $fillable = [
        'stripe_dispute_id',
        'external_payment_reference',
        'user_id',
        'status',
        'reason',
        'amount',
        'currency',
        'opened_at',
        'closed_at',
        'funds_withdrawn_at',
        'funds_reinstated_at',
        'stripe_event_created_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'funds_withdrawn_at' => 'datetime',
        'funds_reinstated_at' => 'datetime',
        'stripe_event_created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(WordPressSubscription::class, 'external_payment_reference', 'external_payment_reference');
    }

    /** Is this dispute currently taking the payment's access away? */
    public function isBlocking(): bool
    {
        return in_array($this->status, \App\Services\SubscriptionEntitlementCalculator::BLOCKING_DISPUTE_STATES, true);
    }

    /** Settled in the merchant's favour - the payment counts again. */
    public function isWon(): bool
    {
        return in_array($this->status, [self::STATUS_WON, self::STATUS_WARNING_CLOSED], true);
    }
}
