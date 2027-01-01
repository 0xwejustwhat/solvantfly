<?php
/** Native source mapping checks; application recording is exercised separately. */
declare(strict_types=1);
require __DIR__.'/contract.php';

use FireflyIII\Solvant\{Export,Schema04};

$native['journals'] = [];
$native['positions'][0]['date'] = '2026-12-31';
$native['positions'][0]['reference'] = 'Synthetic posted bank';
foreach ([3=>60000,4=>30000] as $account=>$amount) {
    $native['accounts'][] = ['id'=>$account,'name'=>'Synthetic loan '.$account,'type'=>'Loan','role'=>null,'currency'=>'USD'];
    $native['positions'][] = ['account'=>$account,'date'=>'2026-12-31','cents'=>$amount,'confirmed'=>true,'source'=>'manual','reference'=>'Synthetic loan statement','payments'=>[],'payer'=>1];
}
foreach ([7=>6000,8=>7000,9=>30,10=>1000] as $bill=>$amount) $native['bills'][] = [
    'id'=>$bill,'name'=>'Synthetic bill '.$bill,'currency'=>'USD','active'=>true,'date'=>'2027-01-05','end'=>null,
    'repeat'=>'monthly','skip'=>0,'min'=>$amount,'max'=>$amount,'partial'=>false,'free'=>null,'consequence'=>null,'account'=>1];
foreach (['coupled-a','coupled-b'] as $i=>$reference) {
    $o = $native['observations'][0]; $o['id'] = $i+2; $o['reference'] = $reference; $o['cents'] = -1;
    $native['observations'][] = $o;
}
$writes = json_decode(file_get_contents(__DIR__.'/financial_writes.json'),true,flags:JSON_THROW_ON_ERROR)['changes'];
$native['financial_records'] = array_map(static fn($v)=>['id'=>$v['key'],'kind'=>$v['kind'],'version'=>1,'reference'=>$v['reference'],'facts'=>$v['facts'],'lineage'=>[]],$writes);
foreach ($native['financial_records'] as &$row) $row['anchors'] = \FireflyIII\Solvant\Finance::anchors($row,$native);
unset($row);
$doc = $build($native);
$error = Schema04::error(json_decode(json_encode($doc)),$schema,$schema,'$');
expect($error === null,'Native finance wire shape: '.($error ?? ''));
$ops = array_column($doc['operations'],null,'id');
$claims = array_column($doc['claims'],null,'id');
expect($ops[Export::id('fulfill',7)]['target'] === Export::id('account',1),'actual payable uses native bank');
expect($ops[Export::id('fulfill',7)]['amount'] === 6000 && $ops[Export::id('fulfill',8)]['amount'] === 7000,'competing full bills preserve their distinct amounts');
expect(count(array_filter($doc['terms'],static fn($t)=>$t['kind'] === 'access' && $t['params']['partialPayments'] === 'forbidden')) === 2,'both rights explicitly full-only');
expect($claims[Export::id('bill',9)]['operation'] === Export::id('observation','uncertain'),'unresolved debit is the one bill attempt');
expect(in_array(Export::id('observation','uncertain'),$doc['resources'][0]['excludes'],true),'explicit source-backed exclusion');
expect(count($doc['fundingLinks']) === 1 && $doc['fundingLinks'][0]['principalIncluded'] === false,'funding is not added as cash or principal');
expect($doc['resources'][0]['value'] === 10000,'no future funding or payment posted by producer');
$mixed = $native;
$mixed['positions'][1]['contract'] = ['debt'=>['id'=>'bridge']];
$mixed['arrangements'] = ['reserve'=>0,'creditors'=>[],'routes'=>[],'income'=>[],'spending'=>[],'reconciliations'=>[],'evidence'=>[],
    'bills'=>[['id'=>'heat','native'=>7,'amount_cents'=>6000,'due_date'=>'2027-01-05','account_id'=>1,'required'=>true]],
    'funding_links'=>[['id'=>'conditional-funding','debt_id'=>'bridge','bill_id'=>'heat','occurrence_date'=>'2027-01-05',
        'amount_cents'=>3000,'settlement_date'=>null,'state'=>'planned','permission'=>'conditional','principal_included'=>false]]];
$merged = $build($mixed);
Schema04::validate($merged);
expect(count($merged['fundingLinks']) === 1 && count($merged['claims']) === count($doc['claims']),'typed overlap must not double funding or debt');
$mixed['arrangements']['funding_links'][0]['amount_cents']--;
rejects(fn()=>$build($mixed),'conflicting funding correction');
$policies = array_column($doc['policies'],null,'id');
expect($policies[Export::id('policy','two-use-limit')]['maxUses'] === 2,'two independent uses retained');
expect($policies[Export::id('policy','repay-right')]['repeat'] === true,'repeatability separate from amount permission');
expect(count(array_unique(array_column($doc['policies'],'kind'))) === 9,'all P1–P8 policy families translated');

$bad = $native;
foreach ($bad['financial_records'] as &$row) if ($row['id'] === 'repay-right') $row['facts']['terms']['increment'] = 0;
unset($row);
rejects(fn()=>$build($bad),'zero increment rejected by shape before division');
$bad = $native;
foreach ($bad['financial_records'] as &$row) if ($row['id'] === 'two-use-limit') $row['facts']['terms']['operations'] = ['arbitrary-wire-id'];
unset($row);
rejects(fn()=>$build($bad),'wire aliases cannot replace native references');
$bad = $native;
foreach ($bad['financial_records'] as &$row) if ($row['id'] === 'conditional-funding') $row['facts']['prerequisites'] = ['missing'];
unset($row);
rejects(fn()=>$build($bad),'funding prerequisite references debt schedule');
$bad = $native;
foreach ($bad['financial_records'] as &$row) if ($row['id'] === 'loan-a') $row['facts']['outstanding_cents'] = 59999;
unset($row);
rejects(fn()=>$build($bad),'typed principal cannot conflict with confirmed native position');
$bad = $native;
$extra = $bad['financial_records'][2];
$extra['id'] = 'duplicate-right';
// Locate the right rather than rely on source record order.
foreach ($bad['financial_records'] as $row) if ($row['kind'] === 'payment_right') { $extra = $row; $extra['id'] = 'duplicate-right'; break; }
$bad['financial_records'][] = $extra;
rejects(fn()=>$build($bad),'duplicated direct grants');

$corrected = $native;
foreach ($corrected['financial_records'] as &$row) if ($row['id'] === 'two-use-limit') {
    $row['lineage'][] = ['version'=>1,'reference'=>$row['reference']]; $row['version'] = 2;
    $row['reference'] = 'Corrected synthetic one-use allowance'; $row['facts']['terms']['maxUses'] = 1;
}
unset($row);
$changed = $build($corrected);
expect(count(array_filter($changed['sources'],static fn($s)=>isset($s['supersedes']))) === 1,'correction has source lineage');
expect($changed['resources'] === $doc['resources'],'permission correction does not change posted balances');
$reordered = $native; $reordered['financial_records'] = array_reverse($reordered['financial_records']);
$other = $build($reordered);
foreach (['resources','operations','claims','policies'] as $collection) {
    $a = array_column($doc[$collection],null,'id'); $b = array_column($other[$collection],null,'id'); ksort($a); ksort($b);
    expect($a == $b,'record order cannot alter '.$collection);
}
// Actual payable face governs deadline conflict even if native expectation differs.
$deadlineFace = ['id'=>7,'date'=>'2026-12-31','min'=>90,'max'=>120];
$latePortion = ['id'=>3,'journal'=>11,'bill'=>7,'date'=>'2026-12-31','cents'=>100];
$lateVerdict = ['id'=>1,'kind'=>'deadline','bill'=>7,'due_at'=>'2026-12-31T12:00:00Z','boundary'=>'open','result'=>'met'];
$lateReceipt = ['id'=>2,'kind'=>'recognition','allocation'=>3,'allocation_image'=>$latePortion,'response'=>'accepted','recognized_at'=>'2026-12-31T12:00:00Z'];
rejects(fn()=>\FireflyIII\Solvant\Evidence::consistent([$lateVerdict,$lateReceipt],[$deadlineFace],[$latePortion],
    [['kind'=>'payable','facts'=>['bill'=>7,'binding'=>'actual','face_cents'=>100]]]),'actual face overrides expectation in deadline contradiction check');

// Two direct one-cent submissions at the same instant are distinct uses.
$used = $native;
foreach ($used['financial_records'] as &$row) {
    if ($row['id'] === 'settle-loan-a') foreach (['u1','u2'] as $event) $row['facts']['terms']['events'][] = [
        'event'=>$event,'parent'=>['debt_payment'=>'loan-a'],'stage'=>'submit','at'=>'2026-12-31T12:01:00Z','amount'=>1,'allocation'=>[]];
    if ($row['id'] === 'repay-right') foreach (['u1','u2'] as $event) $row['facts']['terms']['uses'][] = [
        'event'=>$event,'operation'=>['debt_payment'=>'loan-a'],'at'=>'2026-12-31T12:01:00Z','gross'=>1];
}
unset($row);
$build($used);
$oneUse = $used;
foreach ($oneUse['financial_records'] as &$row) if ($row['id'] === 'two-use-limit') $row['facts']['terms']['maxUses'] = 1;
unset($row);
rejects(fn()=>$build($oneUse),'two one-cent submissions exceed a one-use control');
$notRepeatable = $used;
foreach ($notRepeatable['financial_records'] as &$row) if ($row['id'] === 'repay-right') $row['facts']['terms']['repeat'] = false;
unset($row);
rejects(fn()=>$build($notRepeatable),'partial permission does not imply repetition');

// A changed reported source cannot silently renew an old inclusion assertion.
$stale = $native;
foreach ($stale['financial_records'] as &$row) if ($row['id'] === 'bank-basis') $row['anchors'] = [
    'position'=>$native['positions'][0],'observations'=>['uncertain'=>$native['observations'][0]]];
unset($row);
$stale['positions'][0]['cents'] = 10001;
$staleDoc = $build($stale);
expect(empty($staleDoc['resources'][0]['excludes']),'stale inclusion is not inherited');
expect(count(array_filter($staleDoc['gaps'],static fn($g)=>$g['field'] === 'nativeFinancialEvidence.bank-basis')) === 1,'stale source explicitly disclosed');

if (isset($argv[2])) file_put_contents($argv[2],json_encode($doc,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
echo "Native financial source checks passed; these are not an application demonstration.\n";
