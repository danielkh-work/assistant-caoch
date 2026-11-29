<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * external_subscription_id was NOT NULL - every row had to be a Stripe
     * Subscription. A WooCommerce Stripe Gateway one-time payment has no
     * subscription id at all, so a PaymentIntent-mode row now leaves it
     * null (MySQL's unique index allows multiple nulls, so this doesn't
     * conflict with the existing constraint).
     *
     * external_payment_reference gets its own unique index - for
     * PaymentIntent-mode rows it's the only stable identifier across
     * renewals (a fresh PaymentIntent id every payment), used for
     * duplicate-payment detection rather than row identity (see
     * WordPressUserProvisioningService::provisionFromPayment()).
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE wordpress_subscriptions MODIFY external_subscription_id VARCHAR(255) NULL');

        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->unique('external_payment_reference');
            $table->string('plan_key')->nullable()->after('plan');
            $table->string('payment_type')->default('subscription')->after('plan_key'); // 'subscription' | 'payment_intent'
            $table->unsignedInteger('payment_amount')->nullable()->after('payment_type'); // smallest currency unit, verified from Stripe
            $table->string('payment_currency', 3)->nullable()->after('payment_amount');
        });
    }

    public function down(): void
    {
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['plan_key', 'payment_type', 'payment_amount', 'payment_currency']);
            $table->dropUnique(['external_payment_reference']);
        });

        DB::statement('ALTER TABLE wordpress_subscriptions MODIFY external_subscription_id VARCHAR(255) NOT NULL');
    }
};
