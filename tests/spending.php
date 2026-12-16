<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;

require 'vendor/autoload.php';
if (is_file('app/Financial/Spending.php')) { require_once 'app/Financial/Spending.php'; }

// Standalone revision fixture. No current database reads allowed during rendering.
final class History
{
    public static function rows(int $group, int $revision, string $table): array
    {
        assert(7 === $group && 3 === $revision);
        return match ($table) {
            'budgets' => [['id'=>1, 'name'=>'Groceries']],
            'budget_limits' => array_map(static fn ($n) => [
                'budget_id'=>1, 'id'=>$n, 'transaction_currency_id'=>3, 'amount'=>'100.0000',
                'start_date'=>sprintf('2026-01-%02d', 7*$n-6), 'end_date'=>sprintf('2026-01-%02d', 7*$n),
            ], [1,2]),
            'budget_transaction_journal' => array_map(static fn ($id) => ['budget_id'=>1,'transaction_journal_id'=>$id], [1,2,2,3,4]),
        };
    }
}

$group = new UserGroup();
$group->id = 7;
$books = [];
foreach ([[1,9,2000,'Withdrawal'],[2,9,6000,'Withdrawal'],[1,2,1200,'Transfer'],[1,2,500,'Withdrawal']] as [$src,$dst,$amount,$type]) {
    $id = count($books)+1;
    $books[$id] = ['id'=>$id,'source_id'=>$src,'destination_id'=>$dst,'amount'=>$amount,'type'=>$type,'date'=>'2026-01-02','description'=>'test'];
}
function snapshot(array $books, array $facts = [], string $day = '2026-01-05'): array
{
    global $group;
    $out = ['accounts'=>[['id'=>1,'balance'=>500],['id'=>2,'balance'=>-6000]],'currency_id'=>3,'currency'=>'USD','scale'=>2];
    Spending::render($group, $facts, $books, $day, '2026-01-14', 3, $out);
    return $out;
}
assert(class_exists(Spending::class), 'Missing spending adapter');
assert(snapshot($books)['spending_periods'][0]['remaining'] === 2000);
foreach ([0,10000] as $corrected) {
    $modified = $books;
    $modified[2]['amount'] = $corrected;
    [$old,$new] = snapshot($modified, [], '2026-01-08')['spending_periods'];
    assert($old['remaining'] === 0 && $old['variance'] === $corrected-8000 && $new['remaining'] === 10000);
}
print "Spending checks passed\n";
