<?php

namespace App\Services;

use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;
use Stripe\Subscription;
use Stripe\Customer;
use Stripe\Webhook;

/**
 * Thin wrapper around the Stripe PHP SDK. Every real network call to Stripe
 * goes through here, so tests can swap the whole class out
 * ($this->mock(StripeService::class, ...)) instead of mocking the SDK.
 */
class StripeService
{
    private StripeClient $client;

    public function __construct()
    {
        $this->client = new StripeClient(config('services.stripe.secret'));
    }

    public function retrieveSubscription(string $subscriptionId): Subscription
    {
        return $this->client->subscriptions->retrieve($subscriptionId, [
            'expand' => ['latest_invoice'],
        ]);
    }

    public function retrieveCustomer(string $customerId): Customer
    {
        return $this->client->customers->retrieve($customerId);
    }

    /**
     * WooCommerce Stripe Gateway (no WooCommerce Subscriptions) creates one
     * of these per order - never a Subscription. latest_charge is expanded
     * for the receipt_email/billing_details fallback identity check when
     * .customer isn't set (e.g. a guest checkout with no saved Stripe
     * Customer) - see StripePaymentVerifier.
     */
    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntent
    {
        return $this->client->paymentIntents->retrieve($paymentIntentId, [
            'expand' => ['latest_charge'],
        ]);
    }

    /**
     * @throws SignatureVerificationException when the signature is invalid
     */
    /**
     * Re-read a dispute from Stripe, for reconciliation.
     *
     * @throws \Stripe\Exception\ApiErrorException
     */
    public function retrieveDispute(string $disputeId): \Stripe\Dispute
    {
        return $this->client->disputes->retrieve($disputeId, []);
    }

    public function constructWebhookEvent(string $payload, string $sigHeader): Event
    {
        return Webhook::constructEvent(
            $payload,
            $sigHeader,
            config('services.stripe.webhook_secret')
        );
    }
}
