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
        Schema::create('wordpress_subscriptions', function (Blueprint $table) {
            $table->id();
            // users.id is a plain signed int in this database (not
            // bigint unsigned, despite `$table->id()` in the original users
            // migration - the live schema has drifted from it), so anything
            // else here fails with an incompatible-types FK error.
            $table->integer('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            // Identifiers from the WordPress/payment side. These, not the
            // local row id, are what a repeated webhook/sync call looks up
            // by - that's what makes provisioning idempotent.
            $table->string('external_customer_id')->index();
            $table->string('external_subscription_id')->unique();
            $table->string('external_payment_reference')->nullable();

            $table->string('plan');
            $table->string('status')->default('active'); // active|canceled|expired|past_due
            $table->string('payment_status')->default('paid'); // paid|failed|pending

            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wordpress_subscriptions');
    }
};
