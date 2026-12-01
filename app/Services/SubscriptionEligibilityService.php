<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\User;

/**
 * Centralized "does this user currently have subscription access" check,
 * backed entirely by the local database (webhook-synced), never a live
 * Stripe call per request - see section 8/Phase 4 of the integration spec.
 *
 * Wired into EnsureSubscriptionIsActive on protected dashboard routes and
 * into AuthController::login() (see Phase 4 spec section 5).
 *
 * Phase 4 resolved both decisions this class previously flagged as
 * unconfirmed:
 *  1. Entitlement inheritance for subordinate roles: confirmed - an
 *     assistant_coach/qb/performance_coach is eligible exactly when their
 *     Head Coach (the billing owner) is eligible.
 *  2. Legacy migration policy: confirmed - the unconditional grandfather
 *     clause for accounts with zero wordpress_subscriptions rows is REMOVED.
 *     An existing Head Coach with no verified subscription is only eligible
 *     via an explicit Super Admin override. See the Phase 4 rollout report
 *     for the list of existing accounts this affects before enforcement
 *     reaches production.
 *
 * Phase 5 adds: a billing owner whose own account is not 'approved'
 * (suspended/rejected/pending) can never grant subordinate access, override
 * included - a suspended Head Coach cannot keep their team running through
 * the override, or through a subscription that happens to still be paid.
 * This is a separate gate from EnsureUserIsActive (which only checks the
 * requesting user's OWN status) - it exists specifically because a
 * subordinate's own status can still be 'approved' even after their Head
 * Coach is suspended.
 */
class SubscriptionEligibilityService
{
    public function isEligible(User $user): bool
    {
        // Super Admin's own panel/account must never be blocked by this
        // check - it is the thing that manages everyone else's eligibility.
        if ($user->hasRole('super_admin')) {
            return true;
        }

        $billingOwner = $this->billingOwner($user);

        if ($billingOwner->status !== 'approved') {
            return false;
        }

        if ($billingOwner->subscription_access_override) {
            return true;
        }

        $subscriptions = $billingOwner->wordpressSubscriptions;

        // Never grant access - grace period included - to a billing owner
        // who has never once had a successfully paid subscription row.
        // last_paid_through_at (not the current, mutable payment_status) is
        // the historical signal: it is set once a payment succeeds and is
        // never cleared by a later failed renewal or cancellation.
        // Disputed and refunded payments are excluded: somebody who charged
        // their only payment back HAS paid once, and must not get a grace
        // period out of it.
        $everPaid = $subscriptions->contains(
            fn ($subscription) => $subscription->last_paid_through_at !== null
                && ! $subscription->isDisputeBlocking()
                && $subscription->status !== 'refunded'
        );
        if (! $everPaid) {
            return false;
        }

        if ($subscriptions->contains(fn ($subscription) => $subscription->isActive())) {
            return true;
        }

        return $this->withinGracePeriod($subscriptions);
    }

    /**
     * Anchored on last_paid_through_at - the most recent period end that was
     * actually paid for, which only ever moves forward on a successful
     * renewal (see WordPressUserProvisioningService::resolveLastPaidThroughAt()).
     * A failed renewal attempt or a webhook retry never touches it, so
     * neither can reset or extend this window.
     */
    private function withinGracePeriod($subscriptions): bool
    {
        $graceDays = SystemSetting::getInt('subscription_grace_period_days', 0);

        if ($graceDays <= 0) {
            return false;
        }

        $latestPaidThrough = $subscriptions
            ->filter(fn ($subscription) => $subscription->last_paid_through_at !== null
                && ! $subscription->isDisputeBlocking()
                && $subscription->status !== 'refunded')
            ->max('last_paid_through_at');

        if (! $latestPaidThrough) {
            return false;
        }

        return now()->lessThanOrEqualTo($latestPaidThrough->copy()->addDays($graceDays));
    }

    /**
     * Uses the DB-stored head_coach_id relationship only - never anything
     * client-supplied - so a subordinate account cannot influence whose
     * eligibility it inherits.
     */
    private function billingOwner(User $user): User
    {
        if ($user->role === 'head_coach' || ! $user->head_coach_id) {
            return $user;
        }

        return User::find($user->head_coach_id) ?? $user;
    }
}
