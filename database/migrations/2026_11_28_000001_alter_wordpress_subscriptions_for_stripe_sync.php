<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // user_id becomes nullable: a Stripe webhook can arrive before the
        // WordPress registration API call for the same subscription (events
        // are not guaranteed to be ordered). The webhook upserts this row
        // with the subscription's real state and no user yet; the
        // registration call later finds it by external_subscription_id and
        // fills in user_id. Dropping/re-adding the FK is required because
        // MySQL won't let you just MODIFY a column that has one.
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        DB::statement('ALTER TABLE wordpress_subscriptions MODIFY user_id INT NULL');

        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            // The Stripe event's own `created` timestamp for whichever event
            // last wrote this row - lets out-of-order webhook delivery be
            // detected and ignored instead of a stale event clobbering a
            // newer subscription state.
            $table->timestamp('stripe_event_created_at')->nullable()->after('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->dropColumn('stripe_event_created_at');
            $table->dropForeign(['user_id']);
        });

        DB::statement('ALTER TABLE wordpress_subscriptions MODIFY user_id INT NOT NULL');

        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
