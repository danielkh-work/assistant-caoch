<?php

namespace App\Services;

use Carbon\Carbon;
use Stripe\Subscription;

/**
 * Turns a real Stripe Subscription object into our local vocabulary
 * (status/payment_status/plan/starts_at/expires_at). This is the one place
 * that decides what "eligible" means in Stripe's terms, used identically by
 * the webhook handler and the registration endpoint so the two entry points
 * can never disagree about the same subscription.
 */
class StripeSubscriptionResolver
{
    /**
     * @return array{status: string, payment_status: string, plan: string, starts_at: ?Carbon, expires_at: ?Carbon}
     */
    public function resolve(Subscription $subscription): array
    {
        return [
            'status' => $this->resolveStatus($subscription),
            'payment_status' => $this->resolvePaymentStatus($subscription),
            'plan' => $this->resolvePlan($subscription),
            'starts_at' => $this->toCarbon($this->currentPeriodStart($subscription)),
            'expires_at' => $this->toCarbon($this->currentPeriodEnd($subscription)),
        ];
    }

    /**
     * Verified directly against a real Stripe test-mode account (Phase 5):
     * as of API version 2026-11-18.endive, current_period_start/end are no
     * longer present on the Subscription object at all - they live on each
     * subscription item instead. The top-level fallback here is kept only in
     * case an older-pinned Stripe account ever hits this code with the
     * pre-item-level shape; every account seen so far needs the item path.
     */
    private function currentPeriodStart(Subscription $subscription): ?int
    {
        return $subscription->items->data[0]->current_period_start
            ?? $subscription->current_period_start
            ?? null;
    }

    private function currentPeriodEnd(Subscription $subscription): ?int
    {
        return $subscription->items->data[0]->current_period_end
            ?? $subscription->current_period_end
            ?? null;
    }

    private function resolveStatus(Subscription $subscription): string
    {
        return match ($subscription->status) {
            'active', 'trialing' => 'active',
            'past_due', 'unpaid', 'incomplete', 'paused' => 'past_due',
            'incomplete_expired' => 'expired',
            'canceled' => 'canceled',
            default => 'past_due',
        };
    }

    /**
     * Reflects the last invoice's own outcome, deliberately independent of
     * the subscription's active/canceled status: a subscription that simply
     * wasn't renewed (canceled, last invoice still 'paid') must keep
     * reporting 'paid' here, not 'failed' - WordPressUserProvisioningService
     * relies on this to tell "never successfully paid" apart from
     * "successfully paid, just not current anymore" (the grace-period case).
     */
    private function resolvePaymentStatus(Subscription $subscription): string
    {
        $invoiceStatus = $subscription->latest_invoice->status ?? null;

        if ($invoiceStatus === 'paid') {
            return 'paid';
        }

        if ($invoiceStatus === 'open' || $invoiceStatus === 'draft') {
            return 'pending';
        }

        if ($invoiceStatus === null) {
            // No invoice object at all (e.g. a brand-new trialing
            // subscription with nothing billed yet) - fall back to the
            // subscription's own status.
            return in_array($subscription->status, ['active', 'trialing'], true) ? 'paid' : 'failed';
        }

        return 'failed'; // invoice uncollectible/void - the last charge attempt failed
    }

    private function resolvePlan(Subscription $subscription): string
    {
        $item = $subscription->items->data[0] ?? null;

        if (! $item) {
            return 'unknown';
        }

        return $item->price->nickname ?? $item->price->id ?? 'unknown';
    }

    private function toCarbon(?int $unixTimestamp): ?Carbon
    {
        return $unixTimestamp ? Carbon::createFromTimestamp($unixTimestamp) : null;
    }
}
