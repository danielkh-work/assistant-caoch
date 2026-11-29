<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lives on the Head Coach account (the billing owner) only - subordinate
     * accounts never have this set directly; SubscriptionEligibilityService
     * resolves the billing owner and reads it from there.
     *
     * Not in User::$fillable by design - see SubscriptionAdminController,
     * the only writer, which uses User::setSubscriptionOverride() instead of
     * mass assignment.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('subscription_access_override')->default(false)->after('external_customer_id');
            // Signed int, not unsignedBigInteger/foreignId: users.id in this
            // database is a plain signed int despite the original migration's
            // $table->id() (schema has drifted from its own history - see the
            // Phase 3 fix for wordpress_subscriptions.user_id for the same issue).
            $table->integer('subscription_override_updated_by')->nullable()->after('subscription_access_override');
            $table->timestamp('subscription_override_updated_at')->nullable()->after('subscription_override_updated_by');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreign('subscription_override_updated_by')
                ->references('id')->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['subscription_override_updated_by']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'subscription_access_override',
                'subscription_override_updated_by',
                'subscription_override_updated_at',
            ]);
        });
    }
};
