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
    | by claiming its name - see WordPressSubscriptionSyncController::syncPayment().
    |
    | Currency: CAD, verified (not assumed) by cross-checking real historical
    | Stripe charges on this account against the prices given - a $225.00 CAD
    | charge and a $5988.00 CAD charge exactly match monthly_pro and
    | annual_elite below. Amounts are Stripe minor units (cents - CAD uses the
    | standard 2-decimal/x100 convention, confirmed by those same charges).
    |
    | "Popular" is deliberately absent - confirm its real duration and price
    | before adding it.
    |
    */
    'plans' => [
        'monthly_starter' => ['duration_days' => 30, 'amount' => 12900, 'currency' => 'cad'],
        'monthly_pro' => ['duration_days' => 30, 'amount' => 22500, 'currency' => 'cad'],
        'monthly_elite' => ['duration_days' => 30, 'amount' => 49900, 'currency' => 'cad'],
        'annual_starter' => ['duration_days' => 365, 'amount' => 154800, 'currency' => 'cad'],
        'annual_pro' => ['duration_days' => 365, 'amount' => 270000, 'currency' => 'cad'],
        'annual_elite' => ['duration_days' => 365, 'amount' => 598800, 'currency' => 'cad'],
        // 'popular' => ['duration_days' => null, 'amount' => null, 'currency' => null],
        // intentionally absent - confirm the real duration AND price before adding
    ],

];
