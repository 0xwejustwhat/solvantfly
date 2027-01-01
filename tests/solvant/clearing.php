<?php
/** Native clearing source translation. Run HTTP tests separately in the parent's runtime. */
declare(strict_types=1);
require __DIR__.'/contract.php';

use FireflyIII\Solvant\{Clearing,Export,Schema04};

$native['accounts'] = [
    ['id'=>1,'name'=>'Bank','type'=>'Asset account','role'=>null,'currency'=>'USD'],
    ['id'=>2,'name'=>'Reserve','type'=>'Asset account','role'=>null,'currency'=>'USD'],
    ['id'=>3,'name'=>'Facility principal','type'=>'Loan','role'=>null,'currency'=>'USD'],
];
$native['positions'] = [];
foreach ([1=>10000,2=>8000,3=>5000] as $id=>$cents) $native['positions'][] = [
    'account'=>$id,'date'=>'2026-12-31','cents'=>$cents,'confirmed'=>true,'source'=>'manual',
    'reference'=>'Synthetic posted position '.$id,'payments'=>[]] + ($id === 3 ? ['payer'=>1] : []);
$native['journals'] = $native['observations'] = $native['status_evidence'] = $native['bills'] = [];
foreach ([7=>['2027-01-05',6000],8=>['2027-01-01',2000],9=>['2027-01-02',1000]] as $id=>[$day,$amount]) $native['bills'][] = [
    'id'=>$id,'name'=>'Native agreement '.$id,'currency'=>'USD','active'=>true,'date'=>$day,'end'=>null,
    'repeat'=>'monthly','skip'=>0,'min'=>$amount,'max'=>$amount,'partial'=>false,'free'=>null,'consequence'=>null,'account'=>1];
$writes = json_decode(file_get_contents(__DIR__.'/clearing_writes.json'),true,flags:JSON_THROW_ON_ERROR)['changes'];
$native['financial_records'] = array_map(static fn($v)=>['id'=>$v['key'],'kind'=>$v['kind'],'version'=>1,'reference'=>$v['reference'],
    'facts'=>$v['facts'],'lineage'=>[],'anchors'=>[]],$writes);
$refresh = static function (array &$n): void {
    foreach ($n['financial_records'] as &$row) Clearing::anchor($row,$n);
    unset($row);
};
$refresh($native);
$build = static fn($n)=>(new Export())->build($n,1,'2026-12-31T23:59:59.000000Z',['zone'=>'Etc/UTC','reference'=>'Synthetic native clearing']);
$doc = $build($native);
Schema04::validate($doc);
expect($doc['householdDate'] === '2026-12-31T23:59:59Z','Exact whole-second close, no rounded fractional clock');
expect(count($doc['clearing']['invoices']) === 1 && count($doc['claims']) === 0,'Native bill maps once, no duplicate core obligation');
expect(count($doc['resources']) === 2,'Facility principal is not duplicated as a second resource');
expect($doc['clearing']['facilities'][0]['principal'] === 5000,'Principal comes from the real confirmed position');
expect($doc['clearing']['access'][0]['amount'] === 10000,'Daily gross allowance is independent of bank balance');
expect($doc['clearing']['monthly']['series'][0]['kind'] === 'receipt','Native key order is stable');
expect(count($doc['conditions'][0]['alternatives'][0]['bindings']) === 3,'Correlated reply, draw permission and invoice face remain joint');
expect($doc['clearing']['receivable']['amounts'] === [0,300],'Explicit zero receipt remains zero');
expect(count($native['bills']) === 3 && count($native['positions']) === 3,'Mapping does not mutate native records');
$initialized = $native;
$initialized['accounts'][] = ['id'=>4,'name'=>'Initial balance','type'=>'Initial balance account','role'=>null,'currency'=>'USD'];
foreach ([2=>1,11=>2] as $journal=>$account) $initialized['journals'][] = [
    'id'=>$journal,'group'=>$journal,'type'=>'Opening balance','date'=>'2026-12-31','name'=>'Opening','currency'=>'USD',
    'legs'=>[['account'=>$account,'cents'=>100],['account'=>4,'cents'=>-100]],'reconciled'=>false,'any_reconciled'=>false,'budgets'=>[],'bill'=>null];
$refresh($initialized);
$initialDoc = $build($initialized);
expect($initialDoc['clearing'] === $doc['clearing'] && $initialDoc['resources'] === $doc['resources'],'Native initialization never doubles the attested posted closing');
expect(count($initialized['journals']) === 2 && $initialDoc['accounting']['journals'] === [],'Initialization stays in native storage, not a second operative effect');
$initialized['journals'] = array_reverse($initialized['journals']);
expect(isset($build($initialized)['clearing']),'Numeric native journal order is independent of serialization order');
$ordinary = $initialized; $ordinary['journals'][0]['type'] = 'Deposit'; $refresh($ordinary);
rejects(fn()=>$build($ordinary),'Ordinary posting history is not silently discarded as initialization');
$original = json_encode($doc,JSON_THROW_ON_ERROR);

$edit = static function (array $n, string $key, callable $change): array {
    foreach ($n['financial_records'] as &$row) if ($row['id'] === $key) $change($row);
    unset($row); return $n;
};
$corrected = $edit($native,'bank-access',static function (&$r) {
    $r['lineage'][] = ['version'=>1,'reference'=>$r['reference']]; $r['version'] = 2;
    $r['reference'] = 'Corrected daily count source'; $r['facts']['daily_count'] = 1;
});
$changed = $build($corrected);
expect($doc['resources'] === $changed['resources'],'Correction does not move cash');
expect($changed['clearing']['access'][0]['count'] === 1,'Correction changes reported allowance');
expect(count(array_filter($changed['sources'],static fn($s)=>isset($s['supersedes']))) === 1,'Source supersession preserved');
expect(json_encode($build($native),JSON_THROW_ON_ERROR) === $original,'Original source image stays reproducible');

$reordered = $native;
foreach (['accounts','positions','bills','financial_records'] as $name) $reordered[$name] = array_reverse($reordered[$name]);
$other = $build($reordered);
expect($other['clearing'] === $doc['clearing'] && $other['conditions'] === $doc['conditions'],'Top-level record order cannot change clearing rights');

$bad = $native; $bad['positions'][0]['cents']--;
$stale = $build($bad);
expect(!isset($stale['clearing']) && count(array_filter($stale['gaps'],static fn($g)=>$g['field'] === 'clearing' && $g['reason'] === 'conflict')) === 1,'Changed native balance invalidates old closure without dropping legacy holdings');
rejects(fn()=>Clearing::admitted($bad['financial_records'],$bad,$stale),'Stale evidence cannot be admitted as an operative clearing write');
$refresh($bad); expect(isset($build($bad)['clearing']),'Fresh explicit close restores supported terms');
$late = (new Export())->build($native,1,'2027-01-01T23:59:59Z',['zone'=>'Etc/UTC','reference'=>'later status']);
expect(!isset($late['clearing']),'No projected re-opening at a later effective household date');
$fraction = (new Export())->build($native,1,'2026-12-31T23:59:59.000001Z',['zone'=>'Etc/UTC','reference'=>'fractional close']);
expect(!isset($fraction['clearing']),'Fractional close is not rounded into B');

foreach ([
    ['daily-close','no_holds',false],['daily-close','convention','unknown'],
    ['bank-access','account','account-31'],['bank-access','send',['missing']],
    ['bank-access','daily_count',-1],['bank-access','daily_cents',0.5],
    ['instant','calendar_days',1],['card','ceiling_cents',4999],
    ['receivable','amounts_cents',[501,0]],['offer','possible_replies',['approved']],
    ['merchant-opening','on','2027-01-06'],['merchant-invoice','wire',[]],
] as [$key,$field,$value]) {
    $bad = $edit($native,$key,static function (&$r) use ($field,$value) { $r['facts'][$field] = $value; });
    rejects(fn()=>$build($bad),'Invalid clearing '.$key.'.'.$field);
}
$zero = $edit($native,'bank-access',static function (&$r) { $r['facts']['daily_count'] = 0; });
expect($build($zero)['clearing']['access'][0]['count'] === 0,'Zero forbids positive use; it is not missing');
$twoCents = $edit($native,'bank-access',static function (&$r) { $r['facts']['daily_count'] = 2; $r['facts']['daily_cents'] = 2; });
$twoDoc = $build($twoCents);
expect($twoDoc['clearing']['access'][0]['count'] === 2 && $twoDoc['clearing']['access'][0]['amount'] === 2 &&
    $twoDoc['clearing']['policy']['repeat'] === true && $twoDoc['clearing']['policy']['partials'] === true &&
    $twoDoc['clearing']['policy']['count'] === 'eachPositiveOutgoing','Two one-cent submissions retain distinct count and gross permissions');
expect($twoDoc['resources'] === $doc['resources'],'Allowance evidence does not manufacture an executed payment');
$unlimited = $edit($native,'bank-access',static function (&$r) { unset($r['facts']['daily_count']); });
expect(!isset($build($unlimited)['clearing']['access'][0]['count']),'Absent cap is unlimited only under the affirmative B convention');
$bad = $edit($native,'provider-domain',static function (&$r) { array_pop($r['facts']['alternatives'][1]['bindings']); });
rejects(fn()=>$build($bad),'Incomplete correlated dimensions');
$bad = $edit($native,'provider-domain',static function (&$r) { $r['facts']['alternatives'][1]['signals'][] = ['on'=>'2027-01-03','value'=>'duplicate']; });
rejects(fn()=>$build($bad),'Same-day signals must be one report');
$bad = $edit($native,'provider-domain',static function (&$r) { $r['facts']['alternatives'][0]['bindings'][2]['face_cents'] = 0; });
rejects(fn()=>$build($bad),'Conditional financed face must remain positive');
$failed = $edit($native,'provider-domain',static function (&$r) {
    foreach ($r['facts']['alternatives'] as &$a) $a['bindings'][] = ['facility'=>'card','recognition_days'=>'failed'];
});
expect(count($build($failed)['conditions'][0]['alternatives'][0]['bindings']) === 4,'Failed acknowledgment retained without invented return');
$bad = $edit($native,'card',static function (&$r) { $r['facts']['draws'][] = $r['facts']['draws'][0]; });
rejects(fn()=>$build($bad),'Duplicate draw identity');
$bad = $edit($native,'card',static function (&$r) { $r['facts']['allocation']['occupy'] = ['fee']; });
rejects(fn()=>$build($bad),'Principal always occupies capacity');
$bad = $edit($native,'card',static function (&$r) { $r['facts']['billing']['periods'][] = ['statement'=>'2027-01-19','deadline'=>'2027-02-01']; });
rejects(fn()=>$build($bad),'Billing periods cannot overlap');
$bad = $native; $bad['positions'][2]['confirmed'] = false; $refresh($bad);
rejects(fn()=>$build($bad),'Unknown principal cannot become zero');
$bad = $native; $bad['cycles'] = [['id'=>83,'bill'=>7,'date'=>'2027-01-05','cents'=>1,'cancelled'=>false]]; $refresh($bad);
rejects(fn()=>$build($bad),'Native bill cycle is not erased');

// A leap-year February clamps distinct nominal days onto the same instruction slot.
$bad = $edit($native,'standing-rent',static function (&$r) { $r['facts']['month_day'] = 30; });
$bad = $edit($bad,'standing-utility',static function (&$r) { $r['facts']['month_day'] = 31; $r['facts']['priority'] = 0; });
$bad['bills'][1]['date'] = '2027-01-30'; $bad['bills'][2]['date'] = '2027-01-31'; $refresh($bad);
rejects(fn()=>$build($bad),'Clamped monthly priorities cannot collide in February');

// Compatible label checks must not pair two different labels of the SAME domain.
$joint = $edit($native,'standing-utility',static function (&$r) { $r['facts']['priority'] = 0; });
$joint = $edit($joint,'provider-domain',static function (&$r) {
    foreach ($r['facts']['alternatives'] as $i=>&$a) {
        $a['bindings'][] = ['series'=>'standing-rent','month_day'=>$i === 0 ? 1 : 2];
        $a['bindings'][] = ['series'=>'standing-utility','month_day'=>$i === 0 ? 2 : 1];
    }
});
expect(isset($build($joint)['clearing']),'Correlated swapped collection days never collide');
$collision = $edit($joint,'provider-domain',static function (&$r) { $r['facts']['alternatives'][1]['bindings'][4]['month_day'] = 2; });
rejects(fn()=>$build($collision),'An effective conditional priority collision is rejected');
$groups = $edit($native,'salary',static function (&$r) {
    $r['facts']['amount_cents'] = ['low_cents'=>3000,'high_cents'=>3500,'disclose_on'=>'2027-01-02','joint_key'=>'monthly-pool','total_cents'=>3500];
});
$groups = $edit($groups,'receivable',static function (&$r) {
    $a = ['low_cents'=>0,'high_cents'=>500,'disclose_on'=>'2027-01-04','joint_key'=>'monthly-pool','total_cents'=>3500];
    $r['facts']['amounts_cents'] = [$a,$a];
});
expect(isset($build($groups)['clearing']),'Supported monthly joint receipt total retained');
$groups = $edit($groups,'salary',static function (&$r) { $r['facts']['amount_cents']['total_cents'] = 6000; });
rejects(fn()=>$build($groups),'Inconsistent group totals rejected');

// A correction preserves the native identity even if a different account would otherwise validate.
$a = $native['financial_records'][2]; $b = $a; $b['facts']['account'] = 2;
rejects(fn()=>Clearing::sameIdentity($a,$b),'Correction cannot reassign a bank identity');
if (isset($argv[2])) file_put_contents($argv[2],json_encode($doc,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo "Native clearing mapping, corrections, evidence anchors and invalid controls passed\n";
