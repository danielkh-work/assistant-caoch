<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StripeWebhookEvent;
use App\Services\StripeDisputeHandler;
use App\Services\StripePaymentVerifier;
use App\Services\StripeService;
use App\Services\StripeSubscriptionResolver;
use App\Services\WordPressUserProvisioningService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Throwable;

/**
 * Stripe's own webhook, authenticated purely by Stripe's signature - no
 * relation to VerifyWordPressSyncSecret (that's a different trust channel:
 * WordPress calling us, not Stripe calling us).
 *
 * Handles initial purchases, renewals, updates, failed payments and
 * cancellations via the subset of subscription/invoice events that change
 * what this integration cares about (see $relevantEvents). Anything else is
 * acknowledged and ignored, not an error - Stripe sends many event types we
 * have no opinion on.
 */
class StripeWebhookController extends Controller
{
    private const RELEVANT_EVENTS = [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'invoice.payment_succeeded',
        // 'invoice.paid' fires alongside invoice.payment_succeeded for a paid
        // subscription invoice - confirmed by inspecting the real staging
        // webhook endpoint's configured events (Phase 6), which sends both.
        // Handled identically: either one triggers the same independent
        // re-fetch-and-sync, and the per-event idempotency ledger means
        // receiving both for the same invoice is still processed safely.
        'invoice.paid',
        'invoice.payment_failed',
        'checkout.session.completed',
        // WooCommerce Stripe Gateway's actual event shape (no WooCommerce
        // Subscriptions plugin - see StripePaymentVerifier's class doc).
        // Reconciliation only, not a provisioning path - see process().
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'charge.refunded',
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.closed',
        'charge.dispute.funds_withdrawn',
        'charge.dispute.funds_reinstated',
    ];

    public function __construct(
        private StripeService $stripe,
        private StripeSubscriptionResolver $resolver,
        private StripePaymentVerifier $paymentVerifier,
        private WordPressUserProvisioningService $provisioning,
        private StripeDisputeHandler $disputes,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            $event = $this->stripe->constructWebhookEvent(
                $request->getContent(),
                (string) $request->header('Stripe-Signature')
            );
        } catch (SignatureVerificationException|UnexpectedValueException $e) {
            Log::warning('Stripe webhook: invalid signature or payload.', ['error' => $e->getMessage()]);

            return response('Invalid signature', 400);
        }

        // Claim the event first, inside its own tiny transaction: the
        // unique constraint on stripe_event_id is what makes two concurrent
        // deliveries of the same event (Stripe redelivers on timeout, not
        // just failure) resolve to exactly one processing attempt.
        $claimed = StripeWebhookEvent::query()->toBase()->insertOrIgnore([
            'stripe_event_id' => $event->id,
            'type' => $event->type,
            'stripe_created_at' => Carbon::createFromTimestamp($event->created),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (! $claimed) {
            return response('Already processed', 200);
        }

        if (! in_array($event->type, self::RELEVANT_EVENTS, true)) {
            return response('Ignored', 200);
        }

        try {
            $this->process($event);
        } catch (Throwable $e) {
            // The event is already marked claimed/processed above by
            // design: a transient failure here (e.g. Stripe API hiccup on
            // the independent re-fetch) should not make Stripe redeliver
            // forever. It's logged for manual follow-up instead.
            Log::error('Stripe webhook: failed to apply event.', [
                'event_id' => $event->id,
                'type' => $event->type,
                'error' => $e->getMessage(),
            ]);
        }

        return response('OK', 200);
    }

    /**
     * Where the subscription id lives varies by event/API-version: direct on
     * customer.subscription.* events, on Invoice.subscription in older API
     * versions, or under Invoice.parent.subscription_details.subscription in
     * API versions 2023-10-16+. Not verified against a live Stripe account -
     * flagged in the integration report as something to confirm once this
     * account's actual API version is known.
     */
    private function extractSubscriptionId(string $eventType, object $object): ?string
    {
        if (str_starts_with($eventType, 'customer.subscription.')) {
            return $object->id;
        }

        $candidate = $object->subscription
            ?? $object->parent->subscription_details->subscription
            ?? null;

        if (is_string($candidate)) {
            return $candidate;
        }

        return $candidate->id ?? null;
    }

    private function process(\Stripe\Event $event): void
    {
        if ($event->type === 'charge.refunded') {
            $this->processRefund($event);

            return;
        }

        if (str_starts_with($event->type, 'charge.dispute.')) {
            // The dispute object is already Stripe-signature-verified, and
            // every field read from it is an immutable fact about this
            // event. The handler re-reads the local state under a lock and
            // guards against out-of-order delivery itself.
            $this->disputes->handle(
                $event->data->object,
                $event->type,
                Carbon::createFromTimestamp($event->created)
            );

            return;
        }

        if (str_starts_with($event->type, 'payment_intent.')) {
            $this->processPaymentIntent($event);

            return;
        }

        $this->processSubscriptionEvent($event);
    }

    private function processSubscriptionEvent(\Stripe\Event $event): void
    {
        $object = $event->data->object;
        $subscriptionId = $this->extractSubscriptionId($event->type, $object);

        if (! $subscriptionId) {
            Log::warning('Stripe webhook: could not find a subscription id on this event.', [
                'event_id' => $event->id,
                'type' => $event->type,
            ]);

            return;
        }

        // Independently re-fetch from Stripe rather than trusting the
        // webhook payload's own embedded fields - the payload only proves
        // "Stripe sent us something signed," not that it's the current
        // state (a later event can already have superseded it by the time
        // this one is processed).
        $subscription = $this->stripe->retrieveSubscription($subscriptionId);
        $snapshot = $this->resolver->resolve($subscription);

        $this->provisioning->syncSubscriptionFromWebhook(
            externalCustomerId: is_string($subscription->customer) ? $subscription->customer : $subscription->customer->id,
            externalSubscriptionId: $subscription->id,
            snapshot: $snapshot,
            stripeEventCreatedAt: Carbon::createFromTimestamp($event->created),
        );
    }

    /**
     * Reconciliation only - see StripePaymentVerifier's class doc for why a
     * bare PaymentIntent can never grant access on its own (no plan key).
     */
    private function processPaymentIntent(\Stripe\Event $event): void
    {
        $paymentIntentId = $event->data->object->id;

        $paymentIntent = $this->stripe->retrievePaymentIntent($paymentIntentId);
        $verifiedPayment = $this->paymentVerifier->verify($paymentIntent);

        if ($verifiedPayment['succeeded']) {
            $this->provisioning->recordPaymentForReconciliation($paymentIntentId, $verifiedPayment);
        }
    }

    /**
     * Unlike a fresh payment, a refund always targets a payment that was
     * already provisioned (via the registration API call), so this can
     * safely act alone - see WordPressUserProvisioningService::applyRefund().
     */
    private function processRefund(\Stripe\Event $event): void
    {
        $charge = $event->data->object;
        $paymentIntentId = is_string($charge->payment_intent) ? $charge->payment_intent : ($charge->payment_intent->id ?? null);

        if (! $paymentIntentId) {
            Log::warning('Stripe webhook: refund event with no payment_intent id.', ['event_id' => $event->id]);

            return;
        }

        // charge.refunded's own amount/amount_refunded, not re-fetched - this
        // event is already Stripe-signature-verified, and these are
        // immutable historical facts about this one charge, not a snapshot
        // that a later event could supersede (unlike a subscription's
        // current status/period).
        $isFullyRefunded = (bool) $charge->refunded || $charge->amount_refunded >= $charge->amount;

        $this->provisioning->applyRefund($paymentIntentId, $isFullyRefunded);
    }
}
