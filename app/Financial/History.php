<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class History
{
    private const TABLES = [
        'accounts', 'account_meta', 'transaction_journals', 'transactions',
        'budget_limits', 'budgets', 'budget_transaction_journal', 'sf_facts',
    ];

    public static function current(int $group): int
    {
        return (int) DB::table('sf_history_heads')->useWritePdo()->where('group_id', $group)->value('revision');
    }

    /** @return list<int> */
    public static function revisions(int $group): array
    {
        // Transactional counters cannot leave holes, even on rollback.
        return range(0, self::current($group));
    }

    /** @return list<array<string, mixed>> */
    public static function rows(int $group, int $revision, string $table): array
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException('Unsupported history table');
        }
        if ($revision < 0 || $revision > self::current($group)) {
            throw new InvalidArgumentException('Unavailable household revision');
        }

        // Let PostgreSQL restore native types (especially exact decimals), not json_decode.
        $rows = DB::selectFromWriteConnection(<<<SQL
            SELECT r.* FROM sf_history_versions v
            CROSS JOIN LATERAL jsonb_populate_record(NULL::{$table}, v.image) r
            WHERE v.group_id = ? AND v.source = ? AND v.since <= ?
              AND (v.until IS NULL OR v.until > ?)
            ORDER BY v.row_id
            SQL, [$group, $table, $revision, $revision]);

        return array_map(static fn ($row): array => (array) $row, $rows);
    }
}
