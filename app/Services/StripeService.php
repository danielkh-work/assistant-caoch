<?php

namespace App\Services;

use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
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
     * @throws SignatureVerificationException when the signature is invalid
     */
    public function constructWebhookEvent(string $payload, string $sigHeader): Event
    {
        return Webhook::constructEvent(
            $payload,
            $sigHeader,
            config('services.stripe.webhook_secret')
        );
    }
}
