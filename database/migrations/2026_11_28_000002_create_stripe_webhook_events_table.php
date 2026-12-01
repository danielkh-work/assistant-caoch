<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('stripe_webhook_events', function (Blueprint $table) {
            $table->id();

            // Persistent idempotency ledger: Stripe redelivers events on
            // timeout/retry, and can deliver the same event more than once
            // under normal operation, not just failure. A row here means
            // "already processed" - checked (and claimed, via the unique
            // constraint) before any subscription/user state is touched.
            $table->string('stripe_event_id')->unique();
            $table->string('type');
            $table->timestamp('stripe_created_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stripe_webhook_events');
    }
};
