<?php
/** Focused source-mapper regression checks; parent runs authenticated HTTP probes. */
declare(strict_types=1);
require __DIR__.'/contract.php';

use FireflyIII\Solvant\{Export,Finance,Schema04};

// Turn notices into failures, including the formerly missing journal-id notice.
set_error_handler(static function ($severity,$message,$file,$line) { throw new \ErrorException($message,0,$severity,$file,$line); });
foreach (['missing',null,'11',0,-1] as $identity) {
    $bad = $native;
    if ($identity === 'missing') unset($bad['journals'][0]['id']);
    else $bad['journals'][0]['id'] = $identity;
    rejects(fn()=>$build($bad),'invalid/missing journal identity is a validation failure');
}
$native['bills'] = [['id'=>7,'name'=>'Supplies','currency'=>'USD','active'=>true,'date'=>'2026-12-31','end'=>null,
    'repeat'=>'monthly','skip'=>0,'min'=>100,'max'=>100,'partial'=>false,'free'=>null,'consequence'=>null,'account'=>1]];
$native['observations'][0] = array_replace($native['observations'][0],[
    'reference'=>'posted','name'=>'Supplies','cents'=>-100,'status'=>'posted','journal'=>11,'question'=>null]);
$native['allocations'] = [['id'=>3,'journal'=>11,'bill'=>7,'date'=>'2026-12-31','cents'=>100]];
$native['financial_records'] = [
    ['id'=>'merchant','kind'=>'party','version'=>1,'reference'=>'Creditor identity','lineage'=>[],
        'facts'=>['name'=>'Merchant','aliases'=>[]]],
    ['id'=>'payable','kind'=>'payable','version'=>1,'reference'=>'Acknowledgment contract','lineage'=>[],
        'facts'=>['bill'=>7,'payer'=>1,'creditor'=>'merchant','face_cents'=>100,'outstanding_cents'=>100,
            'binding'=>'actual','status'=>'complete','fulfillment'=>'acknowledged','due_at'=>'2026-12-31T12:00:00Z','boundary'=>'open','attempt'=>'posted']],
    ['id'=>'basis','kind'=>'debit_basis','version'=>1,'reference'=>'Bank closing coverage','lineage'=>[],
        'facts'=>['observation'=>'posted','inclusion'=>'excluded','position_reference'=>'synthetic statement']],
];
$anchor = static function (array $n): array {
    foreach ($n['financial_records'] as &$row) $row['anchors'] = Finance::anchors($row,$n);
    unset($row); return $n;
};
$native = $anchor($native);
$doc = $build($native);
Schema04::validate($doc);
$op = Export::id('posting','11:0'); $claim = Export::id('bill',7);
expect(array_column($doc['claims'],null,'id')[$claim]['operation'] === $op,'payable uses existing posting');
expect(count($doc['operations']) === 1,'no duplicate observation or fulfillment movement');
expect($doc['operations'][0]['status'] === 'complete','bank posting remains complete while creditor debt remains');
expect($doc['resources'][0]['value'] === 10000 && $doc['resources'][0]['excludes'] === [$op],'earlier reported balance excludes one debit');
expect(empty($doc['receipts']) && empty($doc['policies']),'no invented recognition or rights');
expect($doc['terms'][0]['params']['on'] === 'acknowledged' && $doc['terms'][0]['params']['retry'] === false,'explicit acknowledgment criterion without retry');

$included = $native;
$included['positions'][0]['date'] = '2026-12-31'; $included['positions'][0]['cents'] = 9900;
$included['financial_records'][2]['facts']['inclusion'] = 'included';
$included = $anchor($included); $includedDoc = $build($included);
expect($includedDoc['resources'][0]['value'] === 9900 && $includedDoc['resources'][0]['includes'] === [$op],'included posting counted once');
expect(empty($includedDoc['resources'][0]['excludes']),'no opposite inclusion');
foreach ([$native,$included] as $n) {
    $n['financial_records'][2]['facts']['inclusion'] = $n['financial_records'][2]['facts']['inclusion'] === 'included' ? 'excluded' : 'included';
    rejects(fn()=>$build($n),'inclusion contradicting the position date');
}
$bad = $native; $bad['financial_records'][1]['facts']['outstanding_cents'] = 0;
rejects(fn()=>$build($bad),'bank completion cannot imply creditor acceptance');
$bad = $native; $bad['financial_records'][1]['facts']['fulfillment'] = 'complete';
rejects(fn()=>$build($bad),'direct posting criterion requires zero debt on completion');

$receipt = ['id'=>2,'kind'=>'recognition','reference'=>'Creditor response','allocation'=>3,
    'allocation_image'=>$native['allocations'][0],'journal_image'=>$native['journals'][0],
    'response'=>'awaiting','recognized_at'=>'unknown'];
foreach (['awaiting','rejected','unknown'] as $response) {
    $n = $native; $n['status_evidence'] = [array_replace($receipt,['response'=>$response])];
    expect($build($n)['receipts'][0]['response'] === $response,'nonacceptance stays separate from bank status');
}
$recognized = $native;
$recognized['status_evidence'] = [array_replace($receipt,['response'=>'accepted'])];
$recognized['financial_records'][1]['facts']['outstanding_cents'] = 0;
$recognizedDoc = $build($recognized);
expect($recognizedDoc['receipts'][0]['recognizedAt'] === 'unknown','accepted amount does not invent recognition time');
expect($recognizedDoc['resources'] === $doc['resources'],'recognition does not post money again');
foreach (['2026-12-31T12:00:00Z','2026-12-31T11:59:59.999999Z'] as $at) {
    $n = $recognized; $n['status_evidence'][0]['recognized_at'] = $at;
    $n['status_evidence'][] = ['id'=>4,'kind'=>'deadline','reference'=>'Deadline evidence','bill'=>7,
        'due_at'=>\FireflyIII\Solvant\History::instant('2026-12-31T12:00:00Z'),'boundary'=>'open','result'=>'met'];
    if ($at === '2026-12-31T12:00:00Z') rejects(fn()=>$build($n),'exclusive deadline rejects equality');
    else $build($n);
}

$partial = $recognized;
$partial['allocations'][0]['cents'] = 60;
$partial['status_evidence'][0]['allocation_image'] = $partial['allocations'][0];
$partial['financial_records'][1]['facts']['outstanding_cents'] = 40;
expect($build($partial)['receipts'][0]['amount'] === 60,'partial recognition preserves the outstanding portion without another movement');
foreach (['2026-12-30T23:59:59Z','2027-01-01T00:00:00Z'] as $invalidAt) {
    $bad = $recognized; $bad['status_evidence'][0]['recognized_at'] = $invalidAt;
    rejects(fn()=>$build($bad),'recognition must follow posting and precede the household cutoff');
}

// Corrections retain accounting evidence but never renew an old binding or receipt.
foreach (['amount','date','name','account','journal','allocation','receipt-anchor'] as $correction) {
    $n = $recognized;
    if ($correction === 'amount') { $n['journals'][0]['legs'][0]['cents'] = -101; $n['journals'][0]['legs'][1]['cents'] = 101; }
    if ($correction === 'date') $n['journals'][0]['date'] = '2026-12-30';
    if ($correction === 'name') $n['journals'][0]['name'] = 'Other purchase';
    if ($correction === 'account') { $n['observations'][0]['account'] = 2; }
    if ($correction === 'journal') { $n['journals'][0]['id'] = 12; $n['observations'][0]['journal'] = 12; $n['allocations'][0]['journal'] = 12; }
    if ($correction === 'allocation') $n['allocations'][0]['cents'] = 99;
    if ($correction === 'receipt-anchor') unset($n['status_evidence'][0]['journal_image']);
    // Allocation-only / legacy receipt changes make the outstanding assertion
    // contradictory; refusal is safer than silently claiming fulfillment.
    if (in_array($correction,['allocation','receipt-anchor'],true)) {
        rejects(fn()=>$build($n),'stale recognition cannot support zero outstanding'); continue;
    }
    $changed = $build($n);
    expect(!isset(array_column($changed['claims'],null,'id')[$claim]['criterion']),'corrected source cannot inherit typed fulfillment');
    if ($correction !== 'account') expect(empty($changed['receipts']),'changed journal cannot inherit recognition');
    expect(count(array_filter($changed['gaps'],static fn($g)=>$g['field'] === 'nativeFinancialEvidence.payable')) === 1,'stale attempt disclosed');
}
expect($build($recognized) === $recognizedDoc,'original source image still produces the original result');

foreach (['amount','date','name','account','duplicate-leg','ambiguous'] as $mismatch) {
    $n = $native;
    if ($mismatch === 'amount') $n['observations'][0]['cents'] = -99;
    if ($mismatch === 'date') $n['observations'][0]['date'] = '2026-12-30';
    if ($mismatch === 'name') $n['observations'][0]['name'] = 'Other';
    if ($mismatch === 'account') $n['observations'][0]['account'] = 2;
    if ($mismatch === 'duplicate-leg') $n['journals'][0]['legs'][] = $n['journals'][0]['legs'][0];
    if ($mismatch === 'ambiguous') $n['observations'][0]['status'] = 'ambiguous';
    rejects(fn()=>Export::observationOperation($n,'posted'),'new binding rejects '.$mismatch);
}
// Observed mismatch retains both source images and exactly one native posting.
$mismatch = $native; $mismatch['financial_records'] = [];
$mismatch['observations'][0]['cents'] = -99;
$misdoc = $build($mismatch);
expect(count($misdoc['operations']) === 2,'one posting plus the independent unresolved native bill effect');
expect($misdoc['accounting']['observations'][0]['cents'] === -99 && $misdoc['accounting']['journals'][0]['legs'][0]['cents'] === -100,'observed and native amounts remain distinct');
expect($misdoc['accounting']['observations'][0]['reconciliation'] === 'different','mismatch disclosed');
expect($misdoc['accounting']['observations'][0]['operation'] === $op,'mismatch evidence references the current leg without another debit');

// A fresh assertion cannot appropriate an allocation to an unrelated occurrence.
$bad = $native; $bad['allocations'][0]['date'] = '2026-11-30';
rejects(fn()=>$build($bad),'unrelated occurrence is not this direct payment');
$bad = $native; $bad['journals'][0]['bill'] = 8;
rejects(fn()=>$build($anchor($bad)),'journal tagged for another bill');
// Opaque native ID changes preserve the relationships and amounts.
$renamed = $native;
$renamed['journals'][0]['id'] = 91; $renamed['allocations'][0]['journal'] = 91;
$renamed['observations'][0]['journal'] = 91; $renamed['observations'][0]['reference'] = 'other-reference';
$renamed['financial_records'][1]['facts']['attempt'] = 'other-reference';
$renamed['financial_records'][2]['facts']['observation'] = 'other-reference';
$renamed = $anchor($renamed); $renamedDoc = $build($renamed);
expect(count($renamedDoc['operations']) === 1 && $renamedDoc['operations'][0]['amount'] === 100,'renaming preserves one debit');
expect(array_column($renamedDoc['claims'],null,'id')[$claim]['operation'] === Export::id('posting','91:0'),'renaming preserves the join');

$bad = $native;
$bad['financial_records'][] = ['id'=>'right','kind'=>'payment_right','version'=>1,'reference'=>'Cannot retry a posted debit','lineage'=>[],
    'facts'=>['bill'=>7,'from'=>'2026-12-31T00:00:00Z','until'=>'2027-01-01T00:00:00Z','floor_cents'=>0,'partial'=>'forbidden']];
rejects(fn()=>$build($bad),'binding cannot create a fresh household payment right');
$bad = $native; $bill2 = $bad['bills'][0]; $bill2['id'] = 8; $bad['bills'][] = $bill2;
$second = $bad['financial_records'][1]; $second['id'] = 'second'; $second['facts']['bill'] = 8; $bad['financial_records'][] = $second;
$bad = $anchor($bad);
rejects(fn()=>$build($bad),'one full debit cannot fulfill two bills');
$reordered = $native; $reordered['financial_records'] = array_reverse($reordered['financial_records']);
$other = $build($reordered);
foreach (['resources','operations','claims'] as $collection) expect(array_column($other[$collection],null,'id') == array_column($doc[$collection],null,'id'),'record order preserves '.$collection);
if (isset($argv[2])) file_put_contents($argv[2],json_encode($doc,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
restore_error_handler();
echo "Posted observation checks passed; authenticated application checks remain separate.\n";
