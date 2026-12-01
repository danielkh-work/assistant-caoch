<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Makes a payment's entitlement recomputable, and records its dispute
     * state.
     *
     * `expires_at` on each row is CUMULATIVE: extendFromCurrentAccess()
     * builds it from max(last_paid_through_at) + duration, so an early
     * renewal's date already contains the previous payment's days. That is
     * fine until a payment has to be taken back. Revoking the earlier one
     * leaves the later row's date untouched, and the customer keeps time
     * they were refunded for - which is exactly what the existing refund
     * path does today.
     *
     * Storing how many days each payment actually granted lets the
     * entitlement be replayed from the payments that are still valid, so
     * removing one removes precisely its own days and no more - and putting
     * it back (a dispute won) restores precisely its own window, without
     * shifting the expiry forward.
     *
     * granted_days is backfilled from each row's plan_key against the
     * configured plan durations, which is exactly where the number came
     * from in the first place.
     */
    public function up(): void
    {
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->unsignedSmallInteger('granted_days')->nullable()->after('plan_key');
            $table->string('dispute_status')->nullable()->after('payment_status');
            $table->timestamp('disputed_at')->nullable()->after('dispute_status');
        });

        foreach ((array) config('subscription_plans.plans') as $key => $plan) {
            if (empty($plan['duration_days'])) {
                continue;
            }

            DB::table('wordpress_subscriptions')
                ->where('plan_key', $key)
                ->whereNull('granted_days')
                ->update(['granted_days' => (int) $plan['duration_days']]);
        }
    }

    public function down(): void
    {
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['granted_days', 'dispute_status', 'disputed_at']);
        });
    }
};
