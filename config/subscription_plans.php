<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Plans (PaymentIntent / one-time-payment flow)
    |--------------------------------------------------------------------------
    |
    | WooCommerce Stripe Gateway, without WooCommerce Subscriptions, creates a
    | one-time Stripe PaymentIntent per order - never a Stripe Subscription,
    | so there is no `current_period_end` to read. The duration a payment
    | grants, and what it should cost, are WooCommerce-side facts, which
    | Stripe has no way to confirm on its own. WordPress tells us *which*
    | plan key was purchased; this map - never WordPress's own claim, and
    | never the payload alone - is what decides both how many days that
    | plan grants and what a verified payment must actually have cost to
    | count as that plan.
    |
    | A plan key not listed here, or listed with amount/currency left null,
    | is rejected (422), not guessed or allowed through unchecked. This is
    | what stops a cheap payment from activating an expensive/long plan just
    | by claiming its name - see WordPressUserProvisioningService::
    | assertPaymentMatchesPlan(). The real amounts for "monthly"/"annual"
    | are NOT yet known (no WordPress/WooCommerce access) - fill them in
    | before this can safely go live; until then both remain effectively
    | unusable by design, the same as "popular" below.
    |
    */
    'plans' => [
        'monthly' => [
            'duration_days' => (int) env('PLAN_DURATION_MONTHLY_DAYS', 30),
            'amount' => env('PLAN_AMOUNT_MONTHLY_CENTS') !== null ? (int) env('PLAN_AMOUNT_MONTHLY_CENTS') : null,
            'currency' => env('PLAN_CURRENCY_MONTHLY'),
        ],
        'annual' => [
            'duration_days' => (int) env('PLAN_DURATION_ANNUAL_DAYS', 365),
            'amount' => env('PLAN_AMOUNT_ANNUAL_CENTS') !== null ? (int) env('PLAN_AMOUNT_ANNUAL_CENTS') : null,
            'currency' => env('PLAN_CURRENCY_ANNUAL'),
        ],
        // 'popular' => ['duration_days' => null, 'amount' => null, 'currency' => null],
        // intentionally absent - confirm the real duration AND price before adding
    ],

];
