<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Idempotency ledger for one-time-payment provisioning - see the migration's
 * class doc. Claimed via insertOrIgnore before a payment's effect is applied.
 */
class ProcessedStripePayment extends Model
{
    protected $table = 'processed_stripe_payments';

    protected $fillable = ['external_payment_reference', 'user_id'];
}
