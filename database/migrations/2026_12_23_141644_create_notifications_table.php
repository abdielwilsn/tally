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
     * Transactional outbox. Rows are written in the same database transaction
     * as the money movement, so a committed transaction can never lose its
     * notifications. The id is stable and doubles as the provider's
     * idempotency key, which makes redelivery safe.
     */
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('transaction_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('wallet_id')->index()->constrained()->restrictOnDelete();
            $table->string('event', 50)->default('transaction.completed');
            $table->string('direction', 6);
            $table->bigInteger('amount');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->timestampsTz();

            // Leading column also serves foreign-key lookups on transaction_id.
            $table->unique(['transaction_id', 'wallet_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE notifications
                ADD CONSTRAINT notifications_direction_check CHECK (direction IN ('debit', 'credit')),
                ADD CONSTRAINT notifications_amount_positive_check CHECK (amount > 0),
                ADD CONSTRAINT notifications_status_check CHECK (status IN ('pending', 'delivered', 'failed'))
            SQL);

        // The sweeper only ever scans rows still waiting to be delivered.
        DB::statement(<<<'SQL'
            CREATE INDEX notifications_pending_next_attempt_index
                ON notifications (next_attempt_at)
                WHERE status = 'pending'
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
