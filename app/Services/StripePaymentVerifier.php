<?php

namespace App\Services;

use Stripe\PaymentIntent;

/**
 * The PaymentIntent-mode counterpart to StripeSubscriptionResolver: turns a
 * real, freshly-retrieved Stripe PaymentIntent into the independently
 * verified facts WordPressUserProvisioningService needs - whether it
 * actually succeeded, who paid, and how much. Never trusts anything the
 * registration payload claims about the payment itself.
 *
 * Unlike a Subscription, a bare PaymentIntent carries no plan/duration
 * information at all - that's WooCommerce's own concept (which product was
 * bought), not Stripe's. The caller (WordPressUserProvisioningService) is
 * responsible for turning a WordPress-supplied plan key into a duration via
 * config('subscription_plans.durations') - this class only answers "was this
 * payment real."
 */
class StripePaymentVerifier
{
    /**
     * @return array{succeeded: bool, amount: int, currency: string, customer_id: ?string, payer_email: ?string}
     */
    public function verify(PaymentIntent $paymentIntent): array
    {
        return [
            'succeeded' => $paymentIntent->status === 'succeeded',
            'amount' => (int) $paymentIntent->amount,
            'currency' => strtolower((string) $paymentIntent->currency),
            'customer_id' => $this->customerId($paymentIntent),
            // Fallback identity signal for when no Stripe Customer was
            // attached to this PaymentIntent at all (e.g. true guest
            // checkout) - receipt_email first, then the charge's own
            // billing details.
            'payer_email' => $paymentIntent->receipt_email
                ?? $paymentIntent->latest_charge?->billing_details?->email
                ?? null,
        ];
    }

    private function customerId(PaymentIntent $paymentIntent): ?string
    {
        if (! $paymentIntent->customer) {
            return null;
        }

        return is_string($paymentIntent->customer) ? $paymentIntent->customer : $paymentIntent->customer->id;
    }
}
