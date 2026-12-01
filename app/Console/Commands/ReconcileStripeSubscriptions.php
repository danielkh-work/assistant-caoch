<?php

namespace App\Console\Commands;

use App\Models\WordPressSubscription;
use App\Services\StripeService;
use App\Services\StripeSubscriptionResolver;
use App\Services\WordPressUserProvisioningService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Catches a Stripe webhook that was missed, lost, or never delivered: for
 * every subscription this app has ever tracked, re-fetches the current
 * state directly from Stripe and applies it through the same
 * syncSubscriptionFromWebhook() path the live webhook uses, so the two can
 * never disagree about what "synced" means.
 *
 * now() is passed as the event timestamp rather than something read off the
 * Stripe object - Stripe's Subscription has no single reliable "last
 * changed" field, and a live re-fetch is by definition the newest state
 * available, so it can never be out-of-order relative to whatever webhook
 * event is already recorded.
 */
class ReconcileStripeSubscriptions extends Command
{
    protected $signature = 'subscriptions:reconcile';

    protected $description = 'Re-fetch every tracked Stripe subscription directly, to catch any missed webhook event.';

    public function handle(
        StripeService $stripe,
        StripeSubscriptionResolver $resolver,
        WordPressUserProvisioningService $provisioning,
        \App\Services\StripeDisputeHandler $disputes,
        \App\Services\SubscriptionEntitlementCalculator $calculator
    ): int {
        $failures = $this->reconcileDisputes($stripe, $disputes, $calculator);

        $subscriptions = WordPressSubscription::all();
        $this->info("Reconciling {$subscriptions->count()} subscription(s) against Stripe...");

        foreach ($subscriptions as $row) {
            try {
                $subscription = $stripe->retrieveSubscription($row->external_subscription_id);
                $snapshot = $resolver->resolve($subscription);

                $provisioning->syncSubscriptionFromWebhook(
                    externalCustomerId: is_string($subscription->customer) ? $subscription->customer : $subscription->customer->id,
                    externalSubscriptionId: $subscription->id,
                    snapshot: $snapshot,
                    stripeEventCreatedAt: now(),
                    externalPaymentReference: $row->external_payment_reference,
                );
            } catch (Throwable $e) {
                $failures++;
                $this->error("Failed to reconcile {$row->external_subscription_id}: {$e->getMessage()}");
            }
        }

        $this->info("Reconciliation complete. {$failures} failure(s).");

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Re-read every dispute that is still open and re-apply it.
     *
     * A missed charge.dispute.closed is the expensive case: the webhook is
     * the only thing that would otherwise restore a customer whose dispute
     * the merchant won, so without this they stay locked out indefinitely.
     * Settled disputes are skipped - their outcome cannot change.
     */
    private function reconcileDisputes(
        StripeService $stripe,
        \App\Services\StripeDisputeHandler $disputes,
        \App\Services\SubscriptionEntitlementCalculator $calculator
    ): int {
        $open = \App\Models\PaymentDispute::whereNull('closed_at')->get();

        if ($open->isEmpty()) {
            $this->info('No open disputes to reconcile.');

            return 0;
        }

        $this->info("Reconciling {$open->count()} open dispute(s) against Stripe...");

        $failures = 0;

        foreach ($open as $record) {
            try {
                $dispute = $stripe->retrieveDispute($record->stripe_dispute_id);

                // now(), not the original event time: this is a fresh read
                // of current state and must win over anything recorded.
                $disputes->handle($dispute, 'charge.dispute.updated', now());
            } catch (Throwable $e) {
                $failures++;
                $this->error("Failed to reconcile dispute {$record->stripe_dispute_id}: {$e->getMessage()}");
            }
        }

        return $failures;
    }
}
