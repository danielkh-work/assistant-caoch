<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persists the most recent verified *paid* period end, independent of
     * the row's current status/payment_status - which a later failed
     * renewal or cancellation legitimately overwrites. Without this, the
     * grace-period calculation (SubscriptionEligibilityService) would lose
     * the only signal it needs the moment a subscription stops being
     * currently active, which is exactly when grace period is supposed to
     * apply.
     */
    public function up(): void
    {
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->timestamp('last_paid_through_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('wordpress_subscriptions', function (Blueprint $table) {
            $table->dropColumn('last_paid_through_at');
        });
    }
};
