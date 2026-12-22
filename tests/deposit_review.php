<?php
// Run with php tests/deposit_review.php from the installed application.
require 'vendor/autoload.php';
require_once __DIR__.'/../app/Terms.php';

use FireflyIII\Terms;

$income = (object) ['id'=>1, 'account_id'=>7, 'name'=>'Service', 'repeat'=>'weekly',
    'due'=>'2026-03-01', 'end'=>null, 'cents'=>12500];
$data = ['accounts'=>[['id'=>7]], 'income'=>[$income], 'income_matches'=>[], 'income_distinct'=>[],
    'journals'=>[['id'=>9, 'type'=>'Deposit', 'currency'=>'USD', 'date'=>'2026-03-04', 'name'=>'Ref 718',
        'legs'=>[['account'=>7, 'cents'=>37499], ['account'=>8, 'cents'=>-37499]]]]];
foreach (['Ref 718', 'Service'] as $name) {
    $data['journals'][0]['name'] = $name;
    foreach ([null, '2026-03-15'] as $end) {
        $income->end = $end;
        $incomplete = false;
        $rows = Terms::depositReview($data, $incomplete);
        if (array_column($rows, 'date') !== ['2026-03-01','2026-03-08','2026-03-15'] || $incomplete !== ($end === null)) {
            throw new RuntimeException(json_encode([$rows, $incomplete]));
        }
    }
}
print "PASS: recurring deposit candidates and independent coverage\n";
