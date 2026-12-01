<?php

namespace App\Services;

use App\Models\PaymentDispute;
use App\Models\User;
use App\Models\WordPressSubscription;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies Stripe chargeback events to a customer's access.
 *
 * The rule is simple to state and easy to get wrong: a payment under
 * dispute grants nothing from the moment the chargeback opens, and starts
 * granting again only if the merchant wins. Getting it wrong in the
 * generous direction means somebody keeps a season's access they have
 * taken their money back for; getting it wrong in the strict direction
 * locks out a paying customer over a dispute that was later dropped.
 *
 * Entitlement is never adjusted by arithmetic here. Every change marks
 * payments valid or invalid and then asks
 * SubscriptionEntitlementCalculator to replay the lot, because the stored
 * expiry dates are cumulative and cannot be edited in isolation.
 */
class StripeDisputeHandler
{
    public function __construct(private SubscriptionEntitlementCalculator $calculator)
    {
    }

    /**
     * @param \Stripe\Dispute|object $dispute      The event's dispute object.
     * @param string                 $eventType    e.g. charge.dispute.created
     * @param Carbon                 $eventCreated Stripe's event timestamp.
     */
    public function handle(object $dispute, string $eventType, Carbon $eventCreated): void
    {
        $paymentIntentId = $this->paymentIntentId($dispute);

        if (! $paymentIntentId) {
            Log::warning('Stripe dispute: no payment_intent on the dispute; cannot identify the payment.', [
                'dispute_id' => $dispute->id ?? null,
                'event_type' => $eventType,
            ]);

            return;
        }

        DB::transaction(function () use ($dispute, $eventType, $eventCreated, $paymentIntentId) {
            $subscription = WordPressSubscription::where('external_payment_reference', $paymentIntentId)
                ->lockForUpdate()
                ->first();

            $record = PaymentDispute::where('stripe_dispute_id', $dispute->id)->lockForUpdate()->first();

            // Out-of-order protection. Stripe does not promise delivery
            // order, so an older event arriving after a newer one must be
            // acknowledged and ignored rather than allowed to reopen a
            // dispute that has already closed.
            if ($record && $record->stripe_event_created_at
                && $record->stripe_event_created_at->greaterThan($eventCreated)) {
                Log::info('Stripe dispute: ignoring an event older than the state already recorded.', [
                    'dispute_id' => $dispute->id,
                    'event_type' => $eventType,
                ]);

                return;
            }

            $status = $this->resolveStatus($dispute, $eventType, $record);

            $record = PaymentDispute::updateOrCreate(
                ['stripe_dispute_id' => $dispute->id],
                array_filter([
                    'external_payment_reference' => $paymentIntentId,
                    'user_id' => $subscription?->user_id,
                    'status' => $status,
                    'reason' => $dispute->reason ?? null,
                    'amount' => isset($dispute->amount) ? (int) $dispute->amount : null,
                    'currency' => isset($dispute->currency) ? strtolower((string) $dispute->currency) : null,
                    'stripe_event_created_at' => $eventCreated,
                    'opened_at' => $record?->opened_at ?? $eventCreated,
                    'closed_at' => $this->closedAt($eventType, $status, $record, $eventCreated),
                    'funds_withdrawn_at' => $eventType === 'charge.dispute.funds_withdrawn'
                        ? $eventCreated
                        : $record?->funds_withdrawn_at,
                    'funds_reinstated_at' => $eventType === 'charge.dispute.funds_reinstated'
                        ? $eventCreated
                        : $record?->funds_reinstated_at,
                ], static fn ($value) => $value !== null)
            );

            if (! $subscription) {
                // The dispute is still recorded - support needs to see it -
                // but there is no local payment to suspend. A chargeback
                // against something we never provisioned is worth a look.
                Log::warning('Stripe dispute: no local subscription row for the disputed payment.', [
                    'dispute_id' => $dispute->id,
                    'external_payment_reference' => $paymentIntentId,
                ]);

                return;
            }

            $subscription->dispute_status = $status;
            $subscription->disputed_at = $subscription->disputed_at ?? $eventCreated;
            $subscription->save();

            $user = User::find($subscription->user_id);

            if (! $user) {
                return;
            }

            // One call, whichever way the dispute went. Replaying from the
            // payments that are currently valid both removes a disputed
            // payment's days and restores exactly its own window if it is
            // won - never extending anyone's expiry, which is what adding
            // the duration back "from today" would do.
            $paidThrough = $this->calculator->recalculateFor($user);

            Log::info('Stripe dispute applied.', [
                'dispute_id' => $dispute->id,
                'event_type' => $eventType,
                'status' => $status,
                'user_id' => $user->id,
                'external_payment_reference' => $paymentIntentId,
                'entitlement_valid' => $this->calculator->hasValidPayment($user),
                'paid_through' => $paidThrough?->toDateTimeString(),
            ]);
        });
    }

    /**
     * What this event means for the dispute's state.
     *
     * funds_withdrawn is not a Stripe dispute status, but it is a state we
     * must not lose: the money is gone while the dispute is still open, so
     * access stops even though Stripe still calls it under_review.
     * funds_reinstated is the mirror - it only ever follows a win, so the
     * Stripe status on the object is what counts.
     */
    private function resolveStatus(object $dispute, string $eventType, ?PaymentDispute $record): string
    {
        $stripeStatus = (string) ($dispute->status ?? '');

        if ($eventType === 'charge.dispute.funds_withdrawn') {
            // Unless Stripe has already settled it, in which case the
            // settled status is the more meaningful one.
            return in_array($stripeStatus, [PaymentDispute::STATUS_WON, PaymentDispute::STATUS_LOST], true)
                ? $stripeStatus
                : PaymentDispute::STATUS_FUNDS_WITHDRAWN;
        }

        if ($stripeStatus !== '') {
            return $stripeStatus;
        }

        return $record?->status ?? PaymentDispute::STATUS_NEEDS_RESPONSE;
    }

    private function closedAt(string $eventType, string $status, ?PaymentDispute $record, Carbon $eventCreated): ?Carbon
    {
        if ($record?->closed_at) {
            return $record->closed_at;
        }

        $settled = in_array($status, [
            PaymentDispute::STATUS_WON,
            PaymentDispute::STATUS_LOST,
            PaymentDispute::STATUS_WARNING_CLOSED,
        ], true);

        return ($eventType === 'charge.dispute.closed' || $settled) ? $eventCreated : null;
    }

    private function paymentIntentId(object $dispute): ?string
    {
        if (isset($dispute->payment_intent) && $dispute->payment_intent) {
            return is_string($dispute->payment_intent)
                ? $dispute->payment_intent
                : ($dispute->payment_intent->id ?? null);
        }

        return null;
    }
}
