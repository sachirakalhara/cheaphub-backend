<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Lets the admin ticket list put tickets with a new customer reply on top
     * and show them as unread until an admin opens them.
     */
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('last_customer_activity_at')->nullable()->after('status')->index();
            $table->boolean('admin_unread')->default(false)->after('last_customer_activity_at');
        });

        // Existing tickets: last customer activity = their latest own comment,
        // or when the ticket was opened. They all start as read, so the admin
        // list isn't flooded with "new" tickets on the first day.
        DB::statement('
            UPDATE tickets SET last_customer_activity_at = COALESCE(
                (SELECT MAX(comments.created_at) FROM comments
                  WHERE comments.ticket_id = tickets.id
                    AND comments.user_id = tickets.customer_id),
                tickets.created_at
            )
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['last_customer_activity_at']);
            $table->dropColumn(['last_customer_activity_at', 'admin_unread']);
        });
    }
};
