<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processed_events', function (Blueprint $table) {
            $table->uuid('event_id')->primary();
            $table->foreignId('account_id')->constrained('trading_accounts');
            $table->string('event_type', 32);
            $table->bigInteger('position_id')->nullable();
            $table->timestampTz('occurred_at', 6);
            $table->timestampTz('applied_at', 6)->nullable();
        });

        Schema::create('pending_events', function (Blueprint $table) {
            $table->foreignUuid('event_id')->primary()->constrained('processed_events', 'event_id');
            $table->foreignId('account_id')->constrained('trading_accounts');
            $table->bigInteger('position_id');
            $table->jsonb('payload');
            $table->text('rejection_reason')->nullable();
            $table->index(['account_id', 'position_id']);
        });

        // Existing opening credits were already included in the balances before this migration.
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION guard_account_finances() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.balance <> 0 THEN
                        RAISE EXCEPTION 'Use an opening ledger entry' USING ERRCODE = '23514';
                    END IF;
                ELSIF NEW.balance IS DISTINCT FROM OLD.balance AND pg_trigger_depth() = 1 THEN
                    RAISE EXCEPTION 'Only ledger entries change balances' USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' AND NEW.currency IS DISTINCT FROM OLD.currency
                   AND EXISTS (SELECT 1 FROM ledger_entries WHERE account_id = OLD.id) THEN
                    RAISE EXCEPTION 'Cannot change a funded account currency' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER protect_account_finances BEFORE INSERT OR UPDATE OF balance, currency
                ON trading_accounts FOR EACH ROW EXECUTE FUNCTION guard_account_finances();

            CREATE FUNCTION post_ledger_amount() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE trading_accounts
                SET balance = balance + NEW.amount, updated_at = CURRENT_TIMESTAMP
                WHERE id = NEW.account_id;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER post_ledger_amount AFTER INSERT ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION post_ledger_amount();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER post_ledger_amount ON ledger_entries;
            DROP FUNCTION post_ledger_amount();
            DROP TRIGGER protect_account_finances ON trading_accounts;
            DROP FUNCTION guard_account_finances();
            SQL);
        Schema::dropIfExists('pending_events');
        Schema::dropIfExists('processed_events');
    }
};
