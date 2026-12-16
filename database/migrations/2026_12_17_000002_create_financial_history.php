<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    // Child => [owning table, foreign key]. Other sources own their group directly.
    private const SOURCES = [
        'accounts' => null,
        'transaction_journals' => null,
        'budgets' => null,
        'sf_facts' => null,
        'account_meta' => ['accounts', 'account_id'],
        'transactions' => ['transaction_journals', 'transaction_journal_id'],
        'budget_transaction_journal' => ['transaction_journals', 'transaction_journal_id'],
        'budget_limits' => ['budgets', 'budget_id'],
    ];

    public function up(): void
    {
        if ('pgsql' !== DB::connection()->getDriverName()) {
            return;
        }

        // Laravel runs this migration in one PostgreSQL transaction. Fence all
        // writers before seeding so no write falls between copy and trigger.
        DB::statement('LOCK TABLE '.implode(', ', array_keys(self::SOURCES)).' IN SHARE ROW EXCLUSIVE MODE');
        DB::unprepared(<<<'SQL'
            CREATE TABLE sf_history_heads (
                group_id bigint PRIMARY KEY,
                revision bigint NOT NULL,
                writer bigint NOT NULL
            );
            CREATE TABLE sf_history_versions (
                group_id bigint NOT NULL,
                source text NOT NULL,
                row_id bigint NOT NULL,
                since bigint NOT NULL,
                until bigint,
                image jsonb NOT NULL,
                PRIMARY KEY (group_id, source, row_id, since)
            );
            CREATE UNIQUE INDEX sf_history_open ON sf_history_versions (source, row_id) WHERE until IS NULL;

            CREATE FUNCTION sf_history_tick(g bigint) RETURNS bigint LANGUAGE plpgsql AS $$
            DECLARE rev bigint;
            BEGIN
                SELECT revision INTO rev FROM sf_history_heads WHERE group_id = g AND writer = txid_current();
                IF FOUND THEN RETURN rev; END IF;

                -- Coordinate with expected-revision checks holding the household lock.
                PERFORM 1 FROM user_groups WHERE id = g FOR NO KEY UPDATE;
                INSERT INTO sf_history_heads AS h VALUES (g, 1, txid_current())
                ON CONFLICT (group_id) DO UPDATE SET revision = h.revision + 1, writer = excluded.writer
                RETURNING revision INTO rev;
                RETURN rev;
            END $$;

            CREATE FUNCTION sf_history_record(src text, rid bigint, g bigint, payload jsonb)
            RETURNS void LANGUAGE plpgsql AS $$
            DECLARE previous bigint; rev bigint;
            BEGIN
                -- The open version retains ownership even after a cascading parent delete.
                SELECT group_id INTO previous FROM sf_history_versions
                    WHERE source = src AND row_id = rid AND until IS NULL;
                IF previous IS NOT NULL THEN
                    rev := sf_history_tick(previous);
                    UPDATE sf_history_versions SET until = rev
                        WHERE source = src AND row_id = rid AND until IS NULL AND since < rev;
                    IF NOT FOUND THEN
                        DELETE FROM sf_history_versions WHERE source = src AND row_id = rid AND since = rev AND group_id = previous;
                    END IF;
                END IF;
                IF g IS NOT NULL THEN
                    INSERT INTO sf_history_versions VALUES (g, src, rid, sf_history_tick(g), NULL, payload);
                END IF;
            END $$;

            CREATE FUNCTION sf_history_capture() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE g bigint; payload jsonb; child record; i integer;
            BEGIN
                IF TG_OP = 'DELETE' OR (TG_OP = 'UPDATE' AND OLD.id <> NEW.id) THEN
                    PERFORM sf_history_record(TG_TABLE_NAME, OLD.id, NULL, NULL);
                    IF TG_OP = 'DELETE' THEN RETURN NULL; END IF;
                END IF;
                payload := to_jsonb(NEW);
                IF TG_OP = 'UPDATE' AND payload = to_jsonb(OLD) THEN RETURN NULL; END IF;
                -- Firefly repairs display order on native account GETs. No financial fact changed.
                IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'accounts'
                   AND payload - 'order' - 'updated_at' = to_jsonb(OLD) - 'order' - 'updated_at'
                THEN RETURN NULL; END IF;
                IF TG_ARGV[0] = 'child' THEN
                    -- Serialize child capture against concurrent parent reassignment.
                    EXECUTE format('SELECT user_group_id FROM %I WHERE id = $1 FOR SHARE', TG_ARGV[1])
                        INTO g USING (payload ->> TG_ARGV[2])::bigint;
                ELSE
                    g := NEW.user_group_id;
                END IF;
                PERFORM sf_history_record(TG_TABLE_NAME, NEW.id, g, payload);

                IF TG_ARGV[0] = 'parent' AND TG_OP = 'UPDATE' THEN
                    IF OLD.user_group_id IS DISTINCT FROM g THEN
                        FOR i IN 1..TG_NARGS-1 BY 2 LOOP
                            FOR child IN EXECUTE format('SELECT c.id, to_jsonb(c) AS image FROM %I c WHERE %I = $1 FOR SHARE',
                                                       TG_ARGV[i], TG_ARGV[i+1]) USING NEW.id LOOP
                                PERFORM sf_history_record(TG_ARGV[i], child.id, g, child.image);
                            END LOOP;
                        END LOOP;
                    END IF;
                END IF;
                RETURN NULL;
            END $$;
            SQL);

        foreach (self::SOURCES as $table => $owner) {
            $from = "{$table} t";
            $group = 't.user_group_id';
            $args = ['parent'];
            if (null !== $owner) {
                [$parent, $key] = $owner;
                $from .= " JOIN {$parent} p ON p.id = t.{$key}";
                $group = 'p.user_group_id';
                $args = ['child', $parent, $key];
            } else {
                foreach (self::SOURCES as $child => $link) {
                    if (null !== $link && $link[0] === $table) {
                        array_push($args, $child, $link[1]);
                    }
                }
            }
            DB::statement("INSERT INTO sf_history_versions SELECT {$group}, '{$table}', t.id, 0, NULL, to_jsonb(t) FROM {$from} WHERE {$group} IS NOT NULL");
            $arguments = implode("', '", $args);
            DB::statement("CREATE TRIGGER sf_capture AFTER INSERT OR UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION sf_history_capture('{$arguments}')");
        }
    }

    public function down(): void
    {
        if ('pgsql' !== DB::connection()->getDriverName()) {
            return;
        }
        foreach (array_keys(self::SOURCES) as $table) {
            DB::statement("DROP TRIGGER sf_capture ON {$table}");
        }
        DB::unprepared(<<<'SQL'
            DROP FUNCTION sf_history_capture();
            DROP FUNCTION sf_history_record(text, bigint, bigint, jsonb);
            DROP FUNCTION sf_history_tick(bigint);
            DROP TABLE sf_history_versions, sf_history_heads;
            SQL);
    }
};
