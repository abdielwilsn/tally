<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Financial records: rows may be inserted, never updated, deleted or truncated.
     *
     * @var list<literal-string>
     */
    private array $appendOnlyTables = ['transactions', 'ledger_entries', 'transfers', 'deposits'];

    /**
     * Records that may be updated (within the guards below) but never deleted or truncated.
     *
     * @var list<literal-string>
     */
    private array $undeletableTables = ['customers', 'wallets', 'ledger_accounts', 'webhook_events', 'notifications'];

    /**
     * Run the migrations.
     *
     * These guarantees hold even for code paths that bypass the application,
     * such as a manual SQL session or a bug in a future feature.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reject_financial_record_change() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% on % is not allowed: financial records cannot be modified or removed',
                    TG_OP, TG_TABLE_NAME
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

            CREATE OR REPLACE FUNCTION guard_ledger_account_insert() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.balance <> 0 THEN
                    RAISE EXCEPTION 'Ledger account % must open with a zero balance', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION guard_ledger_account_update() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.kind IS DISTINCT FROM OLD.kind
                    OR NEW.wallet_id IS DISTINCT FROM OLD.wallet_id
                    OR NEW.system_code IS DISTINCT FROM OLD.system_code
                    OR NEW.currency IS DISTINCT FROM OLD.currency
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'Only the balance of ledger account % may change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION guard_wallet_update() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.customer_id IS DISTINCT FROM OLD.customer_id
                    OR NEW.currency IS DISTINCT FROM OLD.currency
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'Ownership and currency of wallet % cannot change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            -- Runs at COMMIT (deferred): every transaction needs at least two
            -- entries whose debits and credits both equal the transaction amount.
            CREATE OR REPLACE FUNCTION assert_transaction_balanced() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                target_transaction_id uuid;
                transaction_amount bigint;
                entry_count integer;
                total_debits bigint;
                total_credits bigint;
            BEGIN
                IF TG_TABLE_NAME = 'transactions' THEN
                    target_transaction_id := NEW.id;
                ELSE
                    target_transaction_id := NEW.transaction_id;
                END IF;

                SELECT amount INTO transaction_amount
                FROM transactions WHERE id = target_transaction_id;

                SELECT count(*),
                       coalesce(sum(amount) FILTER (WHERE direction = 'debit'), 0),
                       coalesce(sum(amount) FILTER (WHERE direction = 'credit'), 0)
                INTO entry_count, total_debits, total_credits
                FROM ledger_entries WHERE transaction_id = target_transaction_id;

                IF entry_count < 2
                    OR total_debits <> total_credits
                    OR total_debits <> transaction_amount THEN
                    RAISE EXCEPTION 'Transaction % is unbalanced: % entries, debits %, credits %, amount %',
                        target_transaction_id, entry_count, total_debits, total_credits, transaction_amount
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END;
            $$;

            CREATE TRIGGER ledger_accounts_open_at_zero
                BEFORE INSERT ON ledger_accounts
                FOR EACH ROW EXECUTE FUNCTION guard_ledger_account_insert();

            CREATE TRIGGER ledger_accounts_only_balance_changes
                BEFORE UPDATE ON ledger_accounts
                FOR EACH ROW EXECUTE FUNCTION guard_ledger_account_update();

            CREATE TRIGGER wallets_identity_is_fixed
                BEFORE UPDATE ON wallets
                FOR EACH ROW EXECUTE FUNCTION guard_wallet_update();

            CREATE CONSTRAINT TRIGGER transactions_must_balance
                AFTER INSERT ON transactions
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION assert_transaction_balanced();

            CREATE CONSTRAINT TRIGGER ledger_entries_must_balance
                AFTER INSERT ON ledger_entries
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION assert_transaction_balanced();
            SQL);

        foreach ($this->appendOnlyTables as $table) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$table}_append_only
                    BEFORE UPDATE OR DELETE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION reject_financial_record_change();
                CREATE TRIGGER {$table}_no_truncate
                    BEFORE TRUNCATE ON {$table}
                    FOR EACH STATEMENT EXECUTE FUNCTION reject_financial_record_change();
                SQL);
        }

        foreach ($this->undeletableTables as $table) {
            DB::unprepared(<<<SQL
                CREATE TRIGGER {$table}_no_delete
                    BEFORE DELETE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION reject_financial_record_change();
                CREATE TRIGGER {$table}_no_truncate
                    BEFORE TRUNCATE ON {$table}
                    FOR EACH STATEMENT EXECUTE FUNCTION reject_financial_record_change();
                SQL);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach ($this->appendOnlyTables as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only ON {$table}; DROP TRIGGER IF EXISTS {$table}_no_truncate ON {$table};");
        }

        foreach ($this->undeletableTables as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete ON {$table}; DROP TRIGGER IF EXISTS {$table}_no_truncate ON {$table};");
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS ledger_entries_must_balance ON ledger_entries;
            DROP TRIGGER IF EXISTS transactions_must_balance ON transactions;
            DROP TRIGGER IF EXISTS wallets_identity_is_fixed ON wallets;
            DROP TRIGGER IF EXISTS ledger_accounts_only_balance_changes ON ledger_accounts;
            DROP TRIGGER IF EXISTS ledger_accounts_open_at_zero ON ledger_accounts;
            DROP FUNCTION IF EXISTS assert_transaction_balanced();
            DROP FUNCTION IF EXISTS guard_wallet_update();
            DROP FUNCTION IF EXISTS guard_ledger_account_update();
            DROP FUNCTION IF EXISTS guard_ledger_account_insert();
            DROP FUNCTION IF EXISTS reject_financial_record_change();
            SQL);
    }
};
