<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Double-entry ledger. For every account: balance = credits - debits.
     * Customer wallet accounts may never go negative; system accounts may
     * (paymentx_clearing goes negative as deposits arrive: "PaymentX owes us").
     */
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 20);
            $table->foreignUuid('wallet_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('system_code', 50)->nullable()->unique();
            $table->char('currency', 3)->default('NGN');
            $table->bigInteger('balance')->default(0);
            $table->timestampsTz();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE ledger_accounts
                ADD CONSTRAINT ledger_accounts_kind_check
                    CHECK (
                        (kind = 'customer_wallet' AND wallet_id IS NOT NULL AND system_code IS NULL)
                        OR (kind = 'system' AND wallet_id IS NULL AND system_code IS NOT NULL)
                    ),
                ADD CONSTRAINT ledger_accounts_balance_non_negative_check
                    CHECK (kind = 'system' OR balance >= 0),
                ADD CONSTRAINT ledger_accounts_currency_check
                    CHECK (currency = 'NGN')
            SQL);

        Schema::create('transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 20);
            $table->bigInteger('amount');
            $table->char('currency', 3)->default('NGN');
            $table->string('correlation_id', 100)->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE transactions
                ADD CONSTRAINT transactions_type_check
                    CHECK (type IN ('transfer', 'deposit', 'opening_balance')),
                ADD CONSTRAINT transactions_amount_positive_check
                    CHECK (amount > 0),
                ADD CONSTRAINT transactions_currency_check
                    CHECK (currency = 'NGN')
            SQL);

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('transaction_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('ledger_account_id')->index()->constrained()->restrictOnDelete();
            $table->string('direction', 6);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->timestampTz('created_at')->useCurrent();

            // Each transaction touches an account once; also serves lookups by transaction.
            $table->unique(['transaction_id', 'ledger_account_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE ledger_entries
                ADD CONSTRAINT ledger_entries_direction_check
                    CHECK (direction IN ('debit', 'credit')),
                ADD CONSTRAINT ledger_entries_amount_positive_check
                    CHECK (amount > 0)
            SQL);

        DB::table('ledger_accounts')->insert([
            ['id' => (string) Str::uuid7(), 'kind' => 'system', 'system_code' => 'paymentx_clearing', 'created_at' => now(), 'updated_at' => now()],
            ['id' => (string) Str::uuid7(), 'kind' => 'system', 'system_code' => 'opening_balance', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('ledger_accounts');
    }
};
