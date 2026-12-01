<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every chargeback Stripe has told us about, and what happened to it.
     *
     * A row per Stripe dispute, not per event: the five dispute events all
     * concern the same dispute and update this row. stripe_event_created_at
     * is what makes that safe out of order - Stripe does not guarantee
     * delivery order, and a stale `created` arriving after `closed` must
     * not reopen a settled dispute.
     */
    public function up(): void
    {
        Schema::create('payment_disputes', function (Blueprint $table) {
            $table->id();

            $table->string('stripe_dispute_id')->unique();
            $table->string('external_payment_reference')->index();

            // integer, not foreignId(): users.id is INT on this database.
            $table->integer('user_id')->nullable()->index();

            $table->string('status');
            $table->string('reason')->nullable();
            $table->unsignedInteger('amount')->nullable();
            $table->string('currency', 3)->nullable();

            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('funds_withdrawn_at')->nullable();
            $table->timestamp('funds_reinstated_at')->nullable();

            // Guards against out-of-order delivery.
            $table->timestamp('stripe_event_created_at')->nullable();

            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_disputes');
    }
};
