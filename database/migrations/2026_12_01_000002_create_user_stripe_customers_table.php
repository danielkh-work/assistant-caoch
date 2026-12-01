<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every Stripe customer id that belongs to one dashboard account.
     *
     * users.external_customer_id holds the first one and stays the primary
     * link, untouched - nothing is migrated out of it. This table records
     * the additional ones a returning buyer turns up with, which until now
     * produced a 409 and a manual-review ticket: someone who bought once as
     * a guest and again while signed in presents two different Stripe
     * customers for the same person.
     *
     * Deliberately records HOW each link was proven, because the rule is
     * not "same email". A link is only written when Stripe's own Customer
     * record carries the account's email; a payer-supplied receipt_email is
     * not enough, and still ends in a 409.
     */
    public function up(): void
    {
        Schema::create('user_stripe_customers', function (Blueprint $table) {
            $table->id();

            // integer, not foreignId(): users.id is INT on this database -
            // the schema drifted from its own migration history long ago,
            // and a BIGINT column here cannot carry a foreign key to it.
            $table->integer('user_id');
            $table->string('external_customer_id')->unique();

            // 'stripe_customer' - Stripe's own Customer record carried the
            // account's email. The only value written automatically.
            // 'manual' - a Super Admin linked it after review.
            $table->string('verified_via')->default('stripe_customer');

            // The payment that proved it, for audit.
            $table->string('proved_by_payment_reference')->nullable();

            $table->timestamps();

            $table->index('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_stripe_customers');
    }
};
