<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Records that a brand-new account has already been emailed its
     * password setup link.
     *
     * This is the durable half of the "send it exactly once" guarantee: a
     * replayed payment event, a retried WordPress request or a requeued job
     * can all arrive long after the original request's cache lock has gone,
     * so the fact has to live in the database, not in memory.
     *
     * Nullable, and only ever set once a mail send has actually succeeded -
     * a failed send deliberately leaves it null so a retry is still allowed.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('password_setup_notified_at')->nullable()->after('external_customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('password_setup_notified_at');
        });
    }
};
