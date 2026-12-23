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
     * deposits: one row per credited external deposit. UNIQUE (provider,
     * provider_reference) blocks a second credit even when the provider
     * sends the same deposit under a different event ID.
     *
     * webhook_events: the inbox. One row per authenticated delivery, with
     * its processing outcome, so every webhook is traceable.
     */
    public function up(): void
    {
        Schema::create('deposits', function (Blueprint $table) {
            $table->foreignUuid('transaction_id')->primary()->constrained()->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('provider_reference', 100);
            $table->foreignUuid('wallet_id')->index()->constrained()->restrictOnDelete();
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['provider', 'provider_reference']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE deposits
                ADD CONSTRAINT deposits_amount_positive_check CHECK (amount > 0),
                ADD CONSTRAINT deposits_currency_check CHECK (currency = 'NGN')
            SQL);

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('provider', 30);
            $table->string('event_id', 100);
            $table->string('event_type', 100);
            $table->jsonb('payload');
            $table->char('payload_hash', 64);
            $table->string('status', 20)->default('received');
            $table->string('outcome_reason', 255)->nullable();
            $table->foreignUuid('deposit_transaction_id')->nullable()->index()
                ->constrained('deposits', 'transaction_id')->restrictOnDelete();
            $table->unsignedInteger('delivery_count')->default(1);
            $table->string('correlation_id', 100)->nullable();
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'event_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE webhook_events
                ADD CONSTRAINT webhook_events_status_check
                    CHECK (status IN ('received', 'processed', 'duplicate', 'rejected', 'ignored'))
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('deposits');
    }
};
