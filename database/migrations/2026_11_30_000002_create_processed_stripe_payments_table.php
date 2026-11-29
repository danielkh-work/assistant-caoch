<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotency ledger for one-time-payment provisioning, mirroring
     * stripe_webhook_events' insertOrIgnore claim pattern: a PaymentIntent id
     * is claimed here before its effect (extending a subscription's expiry)
     * is applied, so the same payment - arriving via the registration API,
     * a webhook, or both, in either order, retried any number of times -
     * can only ever extend access once.
     */
    public function up(): void
    {
        Schema::create('processed_stripe_payments', function (Blueprint $table) {
            $table->id();
            $table->string('external_payment_reference')->unique();
            // Signed int, not unsignedBigInteger/foreignId - see the
            // schema-drift note on wordpress_subscriptions.user_id.
            $table->integer('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processed_stripe_payments');
    }
};
