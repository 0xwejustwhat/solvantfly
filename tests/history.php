<?php

declare(strict_types=1);

use FireflyIII\Financial\History;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(var_export([$expected, $actual], true));
    }
}

if ('history-test' !== getenv('HISTORY_FIXTURE') || 'pgsql' !== DB::connection()->getDriverName()) {
    throw new RuntimeException('Only run on a fresh disposable PostgreSQL fixture');
}

DB::unprepared(<<<'SQL'
    INSERT INTO user_groups (id,title) VALUES (1,'one'),(2,'two');
    INSERT INTO users (id,user_group_id,email,password) VALUES (1,1,'test@example.invalid','x');
    INSERT INTO account_types (id,type) VALUES (1,'Asset account');
    INSERT INTO transaction_types (id,type) VALUES (1,'Deposit');
    INSERT INTO accounts (id,user_id,user_group_id,name,account_type_id) VALUES (1,1,1,'asset',1);
    INSERT INTO account_meta (account_id,name,data) VALUES (1,'currency_id','1');
    INSERT INTO transaction_journals (id,user_id,user_group_id,description,date,tag_count,transaction_type_id)
        VALUES (1,1,1,'opening','2026-01-01',0,1);
    INSERT INTO transactions (account_id,transaction_journal_id,amount) VALUES (1,1,1234567.890123456789);
    INSERT INTO budgets (id,user_id,user_group_id,name) VALUES (1,1,1,'food');
    INSERT INTO budget_limits (budget_id,start_date,amount) VALUES (1,'2026-01-01',10);
    INSERT INTO budget_transaction_journal (budget_id,transaction_journal_id) VALUES (1,1);
    INSERT INTO sf_facts (user_group_id,kind,ref,data) VALUES (1,'test','a','{}');
    SQL);

$migration = require glob('database/migrations/2026_12_17_000002*.php')[0];
DB::transaction(fn () => $migration->up());
same(0, History::current(1));
$tables = ['accounts','account_meta','transaction_journals','transactions','budgets','budget_limits','budget_transaction_journal','sf_facts'];
foreach ($tables as $table) {
    $before[$table] = [(array) DB::table($table)->first()];
    same($before[$table], History::rows(1, 0, $table));
    same([], History::rows(2, 0, $table));
}
DB::transaction(static function (): void {
    DB::update('UPDATE transactions SET amount = 11');
    DB::update('UPDATE transactions SET amount = 12');
    DB::update("UPDATE sf_facts SET data = '[]'");
    same(1, History::current(1));
});
DB::update('UPDATE transactions SET amount = 13');
DB::update('UPDATE transactions SET deleted_at = now()');
DB::delete('DELETE FROM transaction_journals');
same([0,1,2,3,4], History::revisions(1));
same(12, (int) History::rows(1, 1, 'transactions')[0]['amount']);
same('[]', History::rows(1, 1, 'sf_facts')[0]['data']);
same(13, (int) History::rows(1, 2, 'transactions')[0]['amount']);
same(null, History::rows(1, 2, 'transactions')[0]['deleted_at']);
same(true, null !== History::rows(1, 3, 'transactions')[0]['deleted_at']);
foreach (['transactions','transaction_journals','budget_transaction_journal'] as $table) {
    same([], History::rows(1, 4, $table));
}
DB::beginTransaction();
DB::delete('DELETE FROM accounts');
DB::rollBack();
same(4, History::current(1));
same([0], History::revisions(2));
DB::update('UPDATE accounts SET user_group_id = 2');
same([], History::rows(1, 5, 'account_meta'));
same($before['account_meta'], History::rows(2, 1, 'account_meta'));
foreach ($tables as $table) {
    same($before[$table], History::rows(1, 0, $table));
}
foreach ([[6,'accounts'],[-1,'accounts'],[0,'users']] as [$revision,$table]) {
    try {
        History::rows(1, $revision, $table);
        throw new RuntimeException('Invalid pin or table accepted');
    } catch (InvalidArgumentException) {
    }
}
// Independent native writer, with the first session observing committed pins only.
config(['database.connections.history_peer' => config('database.connections.'.DB::getDefaultConnection())]);
$peer = DB::connection('history_peer');
$peer->beginTransaction();
$peer->update("UPDATE budgets SET name = 'pending'");
same(5, History::current(1));
same('food', History::rows(1, 5, 'budgets')[0]['name']);
DB::statement("SET lock_timeout = '500ms'");
DB::update("UPDATE accounts SET name = 'independent'");
same(2, History::current(2));
try {
    DB::update("UPDATE sf_facts SET data = 'blocked'");
    throw new RuntimeException('Same household was not serialized');
} catch (Illuminate\Database\QueryException $error) {
    same('55P03', $error->getCode());
}
$peer->commit();
same(6, History::current(1));
same('pending', History::rows(1, 6, 'budgets')[0]['name']);
same('food', History::rows(1, 5, 'budgets')[0]['name']);
DB::update('UPDATE budgets SET name = name');
same(6, History::current(1));
DB::insert("INSERT INTO sf_facts (user_group_id,kind,ref,data) VALUES (1,'test','b','{}')");
same(2, count(History::rows(1, 7, 'sf_facts')));
DB::transaction(fn () => $migration->down());
DB::transaction(fn () => $migration->up());
same(0, History::current(2));
same($before['account_meta'], History::rows(2, 0, 'account_meta'));
echo "History OK\n";
