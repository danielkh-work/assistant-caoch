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
        Schema::table('users', function (Blueprint $table) {
            // The dashboard-side half of the idempotency key: lets the
            // provisioning service find "is there already a user for this
            // WordPress/payment customer" without trusting email matching
            // alone (see Pending Decision #4 - WordPress/dashboard email
            // mismatch handling is intentionally not assumed here).
            $table->string('external_customer_id')->nullable()->unique()->after('subscription_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('external_customer_id');
        });
    }
};
