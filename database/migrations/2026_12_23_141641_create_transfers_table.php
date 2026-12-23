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
     * A transfer shares its primary key with its ledger transaction. The
     * (source_wallet_id, reference) pair is the idempotency key; request_hash
     * detects a reused reference with different details.
     */
    public function up(): void
    {
        Schema::create('transfers', function (Blueprint $table) {
            $table->foreignUuid('transaction_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignUuid('source_wallet_id')->constrained('wallets')->restrictOnDelete();
            $table->foreignUuid('destination_wallet_id')->index()->constrained('wallets')->restrictOnDelete();
            $table->string('reference', 100);
            $table->char('request_hash', 64);
            $table->timestampTz('created_at')->useCurrent();

            // Leading column also serves foreign-key lookups on source_wallet_id.
            $table->unique(['source_wallet_id', 'reference']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE transfers
                ADD CONSTRAINT transfers_distinct_wallets_check
                    CHECK (source_wallet_id <> destination_wallet_id)
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
