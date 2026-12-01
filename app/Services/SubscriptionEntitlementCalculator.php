<?php

namespace App\Services;

use App\Models\PaymentDispute;
use App\Models\User;
use App\Models\WordPressSubscription;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * How much access a Head Coach has actually paid for, given everything
 * that has happened to their payments.
 *
 * Replays the valid payments in order rather than reading a stored date,
 * and that distinction is the whole point. `expires_at` on each row is
 * cumulative - extendFromCurrentAccess() builds it from
 * max(last_paid_through_at) + duration - so an early renewal's date
 * already contains the previous payment's days. Take one payment away and
 * the stored dates lie: the refund path today clears the refunded row and
 * leaves the next row still carrying the refunded days, so the customer
 * keeps access they were given their money back for.
 *
 * Replaying from each payment's own granted_days removes exactly the days
 * the revoked payment granted, and puts back exactly those days if it is
 * ever restored - without shifting anyone's expiry forward, which is what
 * naively "re-adding the duration from today" would do.
 */
class SubscriptionEntitlementCalculator
{
    /**
     * Dispute states in which a payment grants nothing.
     *
     * Everything up to and including 'lost' suspends access: the money is
     * contested or gone. Only a dispute the merchant actually won lets the
     * payment count again.
     */
    public const BLOCKING_DISPUTE_STATES = [
        PaymentDispute::STATUS_WARNING_NEEDS_RESPONSE,
        PaymentDispute::STATUS_WARNING_UNDER_REVIEW,
        PaymentDispute::STATUS_NEEDS_RESPONSE,
        PaymentDispute::STATUS_UNDER_REVIEW,
        PaymentDispute::STATUS_LOST,
        PaymentDispute::STATUS_FUNDS_WITHDRAWN,
    ];

    /**
     * The date a user's paid access runs out, from valid payments only.
     *
     * Null when nothing valid remains - which is different from "expired",
     * and the caller needs that difference: an expired entitlement may get
     * a grace period, a revoked one must not.
     */
    public function paidThrough(User $user): ?Carbon
    {
        return $this->replay($this->validRowsFor($user->id));
    }

    /**
     * Has this user ever held a payment that is still valid?
     *
     * Deliberately not "have they ever paid": a customer whose only payment
     * was charged back has paid, and must not be inside a grace period
     * because of it.
     */
    public function hasValidPayment(User $user): bool
    {
        return $this->validRowsFor($user->id)->isNotEmpty();
    }

    /**
     * Recompute and persist every row's dates for one user.
     *
     * Called after anything that changes which payments are valid - a
     * refund, a dispute opening, a dispute won. Rewrites each valid row's
     * expires_at/last_paid_through_at to what the replay says they should
     * be, so the stored values and the computed entitlement cannot drift
     * apart, and so SubscriptionEligibilityService (which reads the stored
     * columns) sees the truth.
     */
    public function recalculateFor(User $user): ?Carbon
    {
        $all = WordPressSubscription::where('user_id', $user->id)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $paidThrough = null;

        foreach ($all as $row) {
            if (! $this->isValid($row)) {
                // Contributes nothing, and must not leave a
                // last_paid_through_at behind for the grace-period check to
                // find - that is how a revoked payment would still buy time.
                $row->last_paid_through_at = null;

                if ($row->expires_at === null || $row->expires_at->isFuture()) {
                    $row->expires_at = now();
                }

                $row->save();

                continue;
            }

            $start = $row->starts_at ? Carbon::parse($row->starts_at) : Carbon::parse($row->created_at);
            $base = ($paidThrough && $paidThrough->greaterThan($start)) ? $paidThrough->copy() : $start->copy();

            $paidThrough = $base->addDays($this->grantedDays($row));

            $row->expires_at = $paidThrough;
            $row->last_paid_through_at = $paidThrough;
            $row->save();
        }

        return $paidThrough;
    }

    /**
     * @param Collection<int, WordPressSubscription> $rows
     */
    private function replay(Collection $rows): ?Carbon
    {
        $paidThrough = null;

        foreach ($rows as $row) {
            $start = $row->starts_at ? Carbon::parse($row->starts_at) : Carbon::parse($row->created_at);
            $base = ($paidThrough && $paidThrough->greaterThan($start)) ? $paidThrough->copy() : $start->copy();

            $paidThrough = $base->addDays($this->grantedDays($row));
        }

        return $paidThrough;
    }

    /**
     * @return Collection<int, WordPressSubscription>
     */
    private function validRowsFor(int $userId): Collection
    {
        return WordPressSubscription::where('user_id', $userId)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (WordPressSubscription $row) => $this->isValid($row))
            ->values();
    }

    /**
     * A payment counts when it was actually paid, has not been refunded,
     * and is not currently taken back by a chargeback.
     */
    public function isValid(WordPressSubscription $row): bool
    {
        if ($row->payment_status !== 'paid' || $row->status === 'refunded') {
            return false;
        }

        if ($row->dispute_status !== null
            && in_array($row->dispute_status, self::BLOCKING_DISPUTE_STATES, true)) {
            return false;
        }

        return true;
    }

    /**
     * How many days this payment granted.
     *
     * granted_days is written at provisioning time and backfilled from
     * plan_key. The fallbacks only matter for rows that predate both, and
     * they are deliberately conservative - an unknown plan grants nothing
     * rather than an invented number.
     */
    private function grantedDays(WordPressSubscription $row): int
    {
        if ($row->granted_days) {
            return (int) $row->granted_days;
        }

        $plan = config('subscription_plans.plans')[$row->plan_key] ?? null;

        if ($plan && ! empty($plan['duration_days'])) {
            return (int) $plan['duration_days'];
        }

        return 0;
    }
}
