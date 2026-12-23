<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CREATE/DROP INDEX CONCURRENTLY cannot run inside a transaction block.
     *
     * @var bool
     */
    public $withinTransaction = false;

    /**
     * Run the migrations.
     *
     * Transaction history reads one account's entries newest first:
     *   WHERE ledger_account_id = ? [AND id < cursor] ORDER BY id DESC LIMIT n
     * An index on (ledger_account_id, id) answers that directly: PostgreSQL
     * jumps to the account, reads the index backwards from the cursor and
     * stops after n rows, with no sort and no rows from other accounts.
     * See docs/performance.md for the before and after plans.
     *
     * It replaces the single-column index, whose job (including the foreign
     * key lookups on ledger_account_id) it does as its leading column.
     * CONCURRENTLY builds it without blocking writes to the ledger.
     */
    public function up(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS ledger_entries_account_history_index ON ledger_entries (ledger_account_id, id)');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS ledger_entries_ledger_account_id_index');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS ledger_entries_ledger_account_id_index ON ledger_entries (ledger_account_id)');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS ledger_entries_account_history_index');
    }
};
