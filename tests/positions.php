<?php

declare(strict_types=1);

use FireflyIII\Financial\Positions;

require 'vendor/autoload.php';
assert(class_exists(Positions::class), 'Snapshot position adapter missing');
$accounts = [['id'=>1,'name'=>'Bank','active'=>true,'account_type_id'=>1], ['id'=>2,'name'=>'Food','active'=>true,'account_type_id'=>2]];
$books = [['id'=>4,'transaction_type_id'=>1,'description'=>'meal','date'=>'2026-01-01 10:00:00'], ['id'=>5,'transaction_type_id'=>1,'description'=>'meal','date'=>'2026-01-02 10:00:00']];
$legs = [];
foreach ([4,5] as $journal) {
    foreach ([1=>'-20.01',2=>'20.01'] as $account=>$amount) {
        $legs[] = ['id'=>count($legs)+1,'transaction_journal_id'=>$journal,'account_id'=>$account,'transaction_currency_id'=>3,'amount'=>$amount];
    }
}
$out = ['as_of'=>'2026-01-01','through'=>'2026-01-02','currency'=>'USD','scale'=>2,'review'=>[]];
$posted = Positions::describe($accounts, $books, $legs, [1=>'Asset account',2=>'Expense account'], [1=>'Withdrawal'], 3, $out);
assert($out['accounts'][0]['balance'] === -2001);
assert($out['accounts'][0]['movement_ids'] === [4]);
assert($posted[4]['amount'] === 2001 && $posted[4]['reflected'] && !$posted[5]['reflected']);
assert($posted[4]['source_id'] === 1 && $posted[4]['destination_id'] === 2);
assert(count($out['future_movements']) === 1);
assert($out['accounts'][0]['reconciliation_cutoff'] === null);
assert(Positions::minor('0.009',2) === null);
assert(Positions::minor('90071992547409.93',2) === 9007199254740993);
print "Position checks passed\n";
