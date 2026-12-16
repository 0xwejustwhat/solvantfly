# Household history (PostgreSQL)

Run `php artisan migrate` after the facts migration. `2026_12_17_000002` locks all eight sources against writes for the bootstrap copy and trigger installation in one transaction. Allow time and disk space for the copy. Existing rows form revision **0**; there is no reconstruction before installation. Other database drivers skip this migration and do not support this API.

Authorize the group first. Pin once, then reuse the integer for every table, including the latest read:

```php
use FireflyIII\Financial\History;

$pin = History::current($group);             // int; initially 0
$available = History::revisions($group);     // ascending list<int>, including 0
$accounts = History::rows($group, $pin, 'accounts');
$entries = History::rows($group, $pin, 'transactions');
```

`rows` returns associative native rows ordered by id, including soft-deleted records and native decimal strings. Filter `deleted_at` and apply effective-date rules at the pinned revision. Unsupported tables and negative or future revisions throw `InvalidArgumentException`. Reads never create revisions. The helper does not validate membership or group existence.

| Sources | Household ownership |
| --- | --- |
| `accounts`, `transaction_journals`, `budgets`, `sf_facts` | `user_group_id` |
| `account_meta` | account |
| `transactions`, `budget_transaction_journal` | transaction journal |
| `budget_limits` | budget |

Unassigned rows are excluded. Parent reassignment moves dependent rows between histories. Native writers must maintain valid same-household references. No receipts, lookup tables, preferences, other pivots or configuration are versioned. Do not mix live inputs into a pinned read and claim historical coverage for them.

## Write boundary and limits

Firefly remains the writer. PostgreSQL AFTER row triggers capture inserts, changed updates and deletes (including cascades) regardless of caller. Each affected household advances once per database transaction, not per request. Separate autocommits remain independently readable even if nobody read between them. Repeated changes within one transaction expose only the final image after commit. Identical updates are skipped; timestamp-only changes or changes later undone by another statement can still advance history. Rollbacks undo counters and versions. Within a writing transaction its own revision remains provisional until commit.

`sf_history_heads` uses the full transaction ID and a transactional counter. Writers coordinate on the household row; for expected-revision writes lock `user_groups` for update **before** checking the revision and keep the lock through commit. Retry whole transactions on deadlocks or serialization failures. `sf_history_versions` holds changed row images on half-open revision intervals, not a second posting or balance system. Reconstruction uses the current native composite type: review column changes for compatibility before upgrading.

No capture for TRUNCATE, disabled triggers or DDL. Keep the schema search path trusted and stable. History retains sensitive deleted data, including after household removal; never reuse group IDs. Restrict access, protect backups and plan erasure/retention separately. Storage and revision enumeration grow without pruning. Rolling this migration back drops all history, not native data.

## Integration check

On a **fresh disposable**, unseeded PostgreSQL database with Firefly migrations through `2026_12_17_000001` only, run `HISTORY_FIXTURE=history-test php tests/history.php` from the application root. Require the explicit `History OK` marker. The test inserts synthetic records, installs history on populated tables, checks two sessions, and drops/reinstalls history. Discard the database afterward.
