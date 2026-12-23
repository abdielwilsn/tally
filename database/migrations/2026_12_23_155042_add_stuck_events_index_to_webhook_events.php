<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Supports finding events stuck in "received". Partial, so it only holds
     * the handful of undecided events, not every webhook ever received.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX webhook_events_stuck_received_at_index
                ON webhook_events (received_at)
                WHERE status = 'received'
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS webhook_events_stuck_received_at_index');
    }
};
