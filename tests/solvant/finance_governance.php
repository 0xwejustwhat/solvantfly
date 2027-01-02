<?php
/** Parent-owned runtime: php tests/solvant/finance_governance.php /root/pair05/wire */
declare(strict_types=1);
require __DIR__.'/finance.php';

use FireflyIII\Solvant\{FinanceGovernance,Export};

$change = static function (array $n, string $key, callable $edit): array {
    foreach ($n['financial_records'] as &$row) if ($row['id'] === $key) $row = $edit($row);
    unset($row);
    return $n;
};
$rowFor = static fn(array $n,string $key)=>array_column($n['financial_records'],null,'id')[$key];
$lock = ['id'=>'retained','kind'=>'lock','version'=>1,'reference'=>'Synthetic commitment retains its grant',
    'facts'=>['subject'=>['debt_payment'=>'loan-a'],'policy'=>'repay-right'],'lineage'=>[]];
$locked = $native; $locked['financial_records'][] = $lock;
$build($locked);
$correction = $change($native,'repay-right',static function ($r) { $r['facts']['terms']['minimum'] = 2; return $r; });
FinanceGovernance::transition($native,$correction);
$rewrite = $change($locked,'repay-right',static function ($r) { $r['facts']['terms']['minimum'] = 2; return $r; });
rejects(fn()=>FinanceGovernance::transition($locked,$rewrite),'locked terms cannot be repriced as a correction');
$unlock = $change($rewrite,'retained',static function ($r) { $r['facts']['policy'] = 'two-use-limit'; return $r; });
rejects(fn()=>FinanceGovernance::transition($locked,$unlock),'same-batch lock reassignment cannot bypass retention');
$history = $used; $history['financial_records'][] = $lock;
FinanceGovernance::transition($locked,$history);
$build($history);
expect($rowFor($locked,'repay-right')['facts']['terms']['uses'] === [],'input locked evidence remains unchanged');

// A real future policy version has a new identity and retains its predecessor.
$next = $rowFor($native,'repay-right'); $next['id'] = 'repay-renewal';
$next['facts']['amends'] = 'repay-right';
$next['facts']['terms']['start'] = '2027-02-01T00:00:00Z';
$next['facts']['terms']['end'] = '2027-03-01T00:00:00Z';
$next['facts']['terms']['minimum'] = 2;
$renewed = $locked; $renewed['financial_records'][] = $next;
FinanceGovernance::transition($locked,$renewed,'2026-12-31T23:59:59Z');
$renewedDoc = $build($renewed);
expect(isset(array_column($renewedDoc['policies'],null,'id')[Export::id('policy','repay-right')]),'retained policy is exported with successor');
$overlap = $change($renewed,'repay-renewal',static function ($r) { $r['facts']['terms']['start'] = '2027-01-31T00:00:00Z'; return $r; });
rejects(fn()=>$build($overlap),'successor cannot overlap the predecessor');
rejects(fn()=>FinanceGovernance::transition($locked,$renewed,'2027-02-01T00:00:00Z'),'amendment cannot retroactively begin at acceptance');
$foreign = $change($renewed,'repay-renewal',static function ($r) { $r['facts']['terms']['operations'] = [['debt_payment'=>'loan-b']]; return $r; });
rejects(fn()=>$build($foreign),'successor cannot switch financial subject');
$reverse = $renewed; $reverse['financial_records'] = array_reverse($reverse['financial_records']);
$a = array_column($build($reverse)['policies'],null,'id'); $b = array_column($renewedDoc['policies'],null,'id'); ksort($a); ksort($b);
expect($a == $b,'policy version governance is independent of record order');

// Accepted account edits append versions and explicit attempts, never fabricate a debit.
$instruction = $rowFor($native,'automatic-bill');
$edit = ['property'=>'account','account'=>1,'edited_at'=>'2026-12-31T13:00:00Z',
    'attempt'=>['outcome'=>'failed','requested_cents'=>1000]];
$facts = FinanceGovernance::amendment($edit,$instruction,$edit['edited_at']);
expect($facts['terms']['versions'][0] === $instruction['facts']['terms']['versions'][0] && count($facts['terms']['versions']) === 2,'property amendment retains the effective prior version');
$amended = $change($native,'automatic-bill',static function ($r) use ($facts) { $r['facts'] = $facts; return $r; });
$amendedDoc = $build($amended);
expect($amendedDoc['resources'] === $doc['resources'],'recorded failed property amendment does not move cash');
$unpermitted = $edit; $unpermitted['account'] = 3;
rejects(fn()=>FinanceGovernance::amendment($unpermitted,$instruction,$edit['edited_at']),'edit cannot choose an unpermitted account');
$late = $edit; $late['edited_at'] = '2027-01-05T12:00:01Z';
rejects(fn()=>FinanceGovernance::amendment($late,$instruction,$late['edited_at']),'edit cutoff enforced');
$missingAttempt = $amended;
$missingAttempt = $change($missingAttempt,'automatic-bill',static function ($r) { $r['facts']['terms']['editAttempts'] = []; return $r; });
rejects(fn()=>$build($missingAttempt),'effective collect edit needs complete attempt evidence');
$badVersion = $change($amended,'automatic-bill',static function ($r) { $r['facts']['terms']['editAttempts'][0]['version'] = 1; return $r; });
rejects(fn()=>$build($badVersion),'edit attempt identifies its operative version');
$future = $instruction; $future['facts']['terms']['editDelaySeconds'] = 60;
// Establish a valid delayed initial version too.
$future['facts']['terms']['versions'][0]['effective'] = '2026-12-31T12:01:00Z';
$futureEdit = $edit; unset($futureEdit['attempt']);
$pending = FinanceGovernance::amendment($futureEdit,$future,$futureEdit['edited_at']);
expect($pending['terms']['versions'][1]['effective'] === '2026-12-31T13:01:00.000000Z','accepted edit retains its actual effective delay');

$wrongPool = $change($native,'two-facilities',static function ($r) { $r['facts']['terms']['facilities'][0]['settlement'] = ['policy'=>'settle-loan-b']; return $r; });
rejects(fn()=>$build($wrongPool),'pool cannot borrow another facility settlement history');
$lag = $change($native,'two-facilities',static function ($r) { $r['facts']['terms']['facilities'][0]['unrestored'] = 1; return $r; });
rejects(fn()=>$build($lag),'unrestored capacity must reconcile to recorded allocations');
$waiver = $change($native,'reserve-rule',static function ($r) { $r['facts']['terms']['waiver'] = ['event'=>'waive','actor'=>['household'=>true],'at'=>'2026-12-31T13:00:00Z']; return $r; });
rejects(fn()=>$build($waiver),'atEnd protection cannot be waived');
$inquiry = $change($native,'paid-disclosure',static function ($r) { $r['facts']['terms']['exercise'] = ['event'=>'ask','actor'=>['household'=>true],'at'=>'2026-12-31T13:00:00Z']; return $r; });
rejects(fn()=>$build($inquiry),'inquiry exercise requires its recorded complete debit');

// Grant history may span several operations; each P2 ledger reconciles its own members.
$multi = $change($used,'repay-right',static function ($r) {
    $r['facts']['terms']['operations'][] = ['debt_payment'=>'loan-b'];
    $r['facts']['terms']['uses'][] = ['event'=>'b1','operation'=>['debt_payment'=>'loan-b'],'at'=>'2026-12-31T12:02:00Z','gross'=>1]; return $r;
});
$multi = $change($multi,'settle-loan-b',static function ($r) {
    $r['facts']['terms']['events'][] = ['event'=>'b1','parent'=>['debt_payment'=>'loan-b'],'stage'=>'submit','at'=>'2026-12-31T12:02:00Z','amount'=>1,'allocation'=>[]]; return $r;
});
rejects(fn()=>$build($multi),'A grant must have exactly one operation');
// Keep separate grants even when the settlement histories share an account.
$multi = $change($multi,'repay-right',static function ($r) {
    array_pop($r['facts']['terms']['operations']); array_pop($r['facts']['terms']['uses']); return $r;
});
$second = array_column($multi['financial_records'],null,'id')['repay-right'];
$second['id']='repay-second';
$second['facts']['terms']['operations']=[['debt_payment'=>'loan-b']];
$second['facts']['terms']['uses']=[['event'=>'b1','operation'=>['debt_payment'=>'loan-b'],'at'=>'2026-12-31T12:02:00Z','gross'=>1]];
$multi['financial_records'][]=$second;
$build($multi);
$collision = $change($multi,'settle-loan-b',static function ($r) { $r['facts']['terms']['events'][0]['event'] = 'u1'; return $r; });
rejects(fn()=>$build($collision),'distinct P2 ledgers cannot share event identities');

// Existing schedules retain their identity and constraints when corroborated.
$schedule = ['id'=>'legacy-schedule','evidence'=>['native'],'claim'=>'claim','unit'=>'USD','mode'=>'fixed',
    'current'=>[['id'=>'one','date'=>'2027-01-05','amount'=>100,'status'=>'remaining']],
    'change'=>['status'=>'locked']];
$incoming = $schedule; $incoming['id'] = 'typed-schedule'; $incoming['evidence'] = ['typed']; unset($incoming['change']);
$out = ['schedules'=>[$schedule]];
FinanceGovernance::schedule($out,$incoming);
expect(count($out['schedules']) === 1 && $out['schedules'][0]['id'] === 'legacy-schedule' && $out['schedules'][0]['change']['status'] === 'locked','reconciliation preserves existing schedule identity and constraints');
$conflict = $incoming; $conflict['current'][0]['amount'] = 101;
rejects(function () use ($out,$conflict) { FinanceGovernance::schedule($out,$conflict); },'conflicting schedule evidence is not added as a second obligation');
// Exercise reconciliation through the actual native-to-wire path.
$legacy = $native;
$legacy['arrangements'] = ['reserve'=>0,'creditors'=>[['id'=>'existing-merchant','name'=>'Synthetic utility and lender','aliases'=>['Synthetic merchant']]],
    'routes'=>[],'funding_links'=>[],'spending'=>[],'income'=>[],'reconciliations'=>[],'evidence'=>[],
    'bills'=>[['id'=>'existing-bill','native'=>7,'name'=>'Existing bill','creditor_id'=>'existing-merchant',
        'amount_cents'=>6000,'due_date'=>'2027-01-05','recurrence'=>'once','account_id'=>1,'account_force'=>'preferred',
        'autopay'=>false,'required'=>true,'late_fee_cents'=>0,'monthly_anchor_day'=>null,
        'payment_terms'=>['mode'=>'fixed','change'=>['status'=>'locked'],
            'current_schedule'=>[['id'=>'one','date'=>'2027-01-05','amount_cents'=>6000,'status'=>'remaining']]]]]];
rejects(fn()=>$build($legacy),'same creditor name alone cannot override native creditor identity');
$legacy = $change($legacy,'merchant',static function ($r) { $r['facts']['creditor_id'] = 'existing-merchant'; return $r; });
$legacy['financial_records'][] = ['id'=>'corroborated-plan','kind'=>'schedule','version'=>1,'reference'=>'Synthetic corroborating schedule','lineage'=>[],
    'facts'=>['claim'=>['bill'=>7],'payments'=>[['key'=>'one','date'=>'2027-01-05','amount_cents'=>6000,'status'=>'remaining']]]];
$legacyDoc = $build($legacy);
$plans = array_values(array_filter($legacyDoc['schedules'],static fn($r)=>$r['claim'] === Export::id('bill',7)));
expect(count($plans) === 1 && count($plans[0]['evidence']) === 2 && $plans[0]['change']->status === 'locked','native schedule reconciliation keeps its restrictions and both sources');
$legacyParties = array_column($legacyDoc['parties'],null,'id');
expect(isset($legacyParties[Export::id('creditor','existing-merchant')]) && !isset($legacyParties[Export::id('party','merchant')]),'explicit creditor link produces one identity');
$disagree = $change($legacy,'merchant',static function ($r) { $r['facts']['aliases'] = ['Different merchant']; return $r; });
rejects(fn()=>$build($disagree),'explicit creditor reconciliation still checks source facts');

echo "Finance governance checks passed; authenticated write and revision tests remain parent-owned.\n";
