<?php

namespace Tests\Unit;

use App\Services\StripePaymentVerifier;
use Stripe\PaymentIntent;
use Tests\TestCase;

class StripePaymentVerifierTest extends TestCase
{
    private function paymentIntent(array $overrides = []): PaymentIntent
    {
        return PaymentIntent::constructFrom(array_merge([
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 2500,
            'currency' => 'USD',
            'customer' => 'cus_1',
            'receipt_email' => null,
            'latest_charge' => null,
        ], $overrides));
    }

    /** @test */
    public function a_succeeded_payment_verifies_as_such_with_amount_and_currency_lowercased()
    {
        $result = (new StripePaymentVerifier())->verify($this->paymentIntent());

        $this->assertTrue($result['succeeded']);
        $this->assertEquals(2500, $result['amount']);
        $this->assertEquals('usd', $result['currency']);
        $this->assertEquals('cus_1', $result['customer_id']);
    }

    /** @test */
    public function an_incomplete_payment_does_not_verify_as_succeeded()
    {
        $result = (new StripePaymentVerifier())->verify($this->paymentIntent(['status' => 'requires_payment_method']));

        $this->assertFalse($result['succeeded']);
    }

    /** @test */
    public function no_customer_falls_back_to_receipt_email()
    {
        $result = (new StripePaymentVerifier())->verify($this->paymentIntent([
            'customer' => null,
            'receipt_email' => 'guest@example.com',
        ]));

        $this->assertNull($result['customer_id']);
        $this->assertEquals('guest@example.com', $result['payer_email']);
    }

    /** @test */
    public function no_receipt_email_falls_back_to_the_latest_charges_billing_details()
    {
        $result = (new StripePaymentVerifier())->verify($this->paymentIntent([
            'customer' => null,
            'receipt_email' => null,
            'latest_charge' => [
                'id' => 'ch_1',
                'object' => 'charge',
                'billing_details' => ['email' => 'billing@example.com'],
            ],
        ]));

        $this->assertEquals('billing@example.com', $result['payer_email']);
    }

    /** @test */
    public function no_identity_signal_at_all_resolves_to_null()
    {
        $result = (new StripePaymentVerifier())->verify($this->paymentIntent([
            'customer' => null,
            'receipt_email' => null,
            'latest_charge' => null,
        ]));

        $this->assertNull($result['customer_id']);
        $this->assertNull($result['payer_email']);
    }
}
