<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE trading_accounts (
                id bigserial PRIMARY KEY,
                user_id bigint NOT NULL REFERENCES users(id) ON DELETE RESTRICT,
                login bigint NOT NULL UNIQUE CHECK (login > 0),
                currency varchar(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                balance numeric(24,8) NOT NULL DEFAULT 0 CHECK (balance <> 'NaN'),
                created_at timestamptz,
                updated_at timestamptz
            );
            CREATE INDEX trading_accounts_user ON trading_accounts(user_id);

            CREATE TABLE positions (
                id bigserial PRIMARY KEY,
                account_id bigint NOT NULL REFERENCES trading_accounts(id) ON DELETE RESTRICT,
                position_id bigint NOT NULL CHECK (position_id > 0),
                symbol varchar(32) NOT NULL CHECK (symbol ~ '^[A-Za-z0-9][A-Za-z0-9._+-]*$'),
                side varchar(4) NOT NULL CHECK (side IN ('buy','sell')),
                volume numeric(18,8) NOT NULL CHECK (volume > 0 AND volume <> 'NaN'),
                open_price numeric(24,8) NOT NULL CHECK (open_price > 0 AND open_price <> 'NaN'),
                close_price numeric(24,8) CHECK (close_price > 0 AND close_price <> 'NaN'),
                profit numeric(24,8) NOT NULL DEFAULT 0 CHECK (profit <> 'NaN'),
                comment text,
                opened_at timestamptz NOT NULL,
                closed_at timestamptz,
                created_at timestamptz,
                updated_at timestamptz,
                UNIQUE (account_id, position_id),
                CHECK ((closed_at IS NULL) = (close_price IS NULL)),
                CHECK (closed_at >= opened_at)
            );
            CREATE INDEX positions_open ON positions(account_id, symbol) WHERE closed_at IS NULL;

            CREATE TABLE ledger_entries (
                id bigserial PRIMARY KEY,
                account_id bigint NOT NULL REFERENCES trading_accounts(id) ON DELETE RESTRICT,
                event_id uuid UNIQUE,
                position_id bigint,
                type varchar(32) NOT NULL CHECK (type IN ('opening_balance','balance.adjusted','position.closed')),
                amount numeric(24,8) NOT NULL CHECK (amount <> 'NaN'),
                occurred_at timestamptz NOT NULL,
                comment text,
                created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (account_id, position_id) REFERENCES positions(account_id, position_id),
                CHECK ((type = 'position.closed') = (position_id IS NOT NULL)),
                UNIQUE (account_id, position_id)
            );
            CREATE UNIQUE INDEX one_opening_balance ON ledger_entries(account_id) WHERE type = 'opening_balance';
            CREATE INDEX ledger_account_time ON ledger_entries(account_id, occurred_at);

            CREATE OR REPLACE FUNCTION reject_ledger_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Ledger entries are append-only';
            END;
            $$;
            CREATE TRIGGER immutable_ledger BEFORE UPDATE OR DELETE OR TRUNCATE ON ledger_entries
                FOR EACH STATEMENT EXECUTE FUNCTION reject_ledger_change();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        DB::statement('DROP FUNCTION IF EXISTS reject_ledger_change()');
        Schema::dropIfExists('positions');
        Schema::dropIfExists('trading_accounts');
    }
};
