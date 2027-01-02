<?php
/** Pure producer unit checks. These do not replace authenticated application tests. */
declare(strict_types=1);

namespace Illuminate\Validation {
    final class ValidationException extends \RuntimeException {
        public static function withMessages(array $messages): self { return new self(json_encode($messages)); }
        public function status(int $status): self { return $this; }
    }
}
namespace {
    use FireflyIII\Solvant\{History,Export,Evidence,Schema04,MinorUnits};
    $root = dirname(__DIR__,2);
    foreach (['Solvant/History','Solvant/Clearing','Solvant/Finance','Solvant/Export','Solvant/Evidence','Solvant/Schema04','Solvant/MinorUnits','Terms','PaymentLinks'] as $name) require $root.'/app/'.$name.'.php';
    function expect(bool $ok, string $label): void { if (!$ok) throw new \RuntimeException($label); }
    function rejects(callable $fn, string $label): void {
        try { $fn(); } catch (\Illuminate\Validation\ValidationException $e) { return; }
        throw new \RuntimeException('Expected rejection: '.$label);
    }
    $wireDirectory = $argv[1] ?? '/wire';
    function config(string $key): mixed { global $wireDirectory; return $key === 'solvant.wire_directory' ? $wireDirectory : null; }
    expect(hash_file('sha256',$wireDirectory.'/Snapshot-04.schema.json') === Schema04::SCHEMA_SHA,'pinned schema');
    expect(hash_file('sha256',$wireDirectory.'/Contract-05.md') === Schema04::CONTRACT_SHA,'pinned contract');
    $schema = json_decode(file_get_contents($wireDirectory.'/Snapshot-04.schema.json'),true,flags:JSON_THROW_ON_ERROR);
    expect(History::instant('2027-01-01T01:00:00+01:00') === '2027-01-01T00:00:00.000000Z','offset normalization');
    rejects(fn()=>History::instant('2027-02-30T12:00:00Z'),'invalid civil date');
    rejects(fn()=>History::instant('2027-01-01T12:00:00.0000001Z'),'unsupported precision is rejected, never rounded');
    expect(MinorUnits::cents('123.450000000000') === 12345,'exact native cents');
    rejects(fn()=>MinorUnits::cents('0.009'),'fractional cent');
    rejects(fn()=>\FireflyIII\PaymentLinks::wall('2027-03-28T02:30','Europe/Berlin'),'DST gap');
    rejects(fn()=>\FireflyIII\PaymentLinks::wall('2027-10-31T02:30','Europe/Berlin'),'DST fold');
    expect(\FireflyIII\PaymentLinks::wall('2027-01-01T01:00','Europe/Berlin') === strtotime('2027-01-01T00:00:00Z'),'ordinary local time');

    $native = [
        'accounts'=>[['id'=>1,'name'=>'Harbor','type'=>'Asset account','role'=>null,'currency'=>'USD'],['id'=>2,'name'=>'Merchant','type'=>'Expense account','role'=>null]],
        'positions'=>[['account'=>1,'date'=>'2026-12-30','cents'=>10000,'confirmed'=>true,'source'=>'manual','reference'=>'synthetic statement','payments'=>[]]],
        'journals'=>[['id'=>11,'group'=>1,'type'=>'Withdrawal','date'=>'2026-12-31','name'=>'Supplies','currency'=>'USD',
            'legs'=>[['account'=>1,'cents'=>-100],['account'=>2,'cents'=>100]],'reconciled'=>false,'any_reconciled'=>true,'budgets'=>[],'bill'=>null]],
        'bills'=>[],'allocations'=>[],'income'=>[],'income_matches'=>[],'income_distinct'=>[],
        'observations'=>[['id'=>1,'reference'=>'uncertain','account'=>1,'name'=>'Unconfirmed purchase','date'=>'2026-12-31','cents'=>-30,
            'status'=>'ambiguous','pending_reference'=>null,'journal'=>null,'created_journal'=>false,'splits'=>[],'links'=>[],
            'question'=>'Did the bank post this debit?','income_review_evidence'=>'absent']],
        'status_evidence'=>[],
    ];
    $build = static fn($n)=>(new Export())->build($n,1,'2026-12-31T23:59:59.999999Z',['zone'=>'Etc/UTC','reference'=>'synthetic unit records']);
    $doc = $build($native);
    $error = Schema04::error(json_decode(json_encode($doc)),$schema,$schema,'$');
    expect($error === null,'Wire shape: '.($error ?? ''));
    expect($doc['resources'][0]['value'] === 9900,'actual native movement applied once after source closing');
    expect($doc['operations'][1]['status'] === 'unresolved','unconfirmed does not become zero or posted');
    expect($doc['accounting']['journals'][0]['anyReconciled'] === true,'partial reconciliation preserved');
    expect($doc['accounting']['billJournalOrder'] === [],'only bill-tagged withdrawals ordered');
    $unknown = $native; $unknown['positions'] = [];
    expect(is_array($build($unknown)['resources'][0]['value']),'no zero-based invented opening');
    $duplicate = $native; $duplicate['journals'][] = $native['journals'][0];
    rejects(fn()=>$build($duplicate),'duplicate native identity');
    $future = $native; $future['journals'][0]['date'] = '2027-01-02';
    rejects(fn()=>$build($future),'future journal not represented as a completed past posting');

    $bill = ['id'=>7,'date'=>'2026-12-31','min'=>100,'max'=>100];
    $allocation = ['id'=>3,'journal'=>11,'bill'=>7,'date'=>'2026-12-31','cents'=>100];
    $deadline = ['id'=>1,'kind'=>'deadline','bill'=>7,'due_at'=>'2026-12-31T12:00:00Z','boundary'=>'open','result'=>'met'];
    $receipt = ['id'=>2,'kind'=>'recognition','allocation'=>3,'allocation_image'=>$allocation,'response'=>'accepted','recognized_at'=>'2026-12-31T13:00:00+01:00'];
    rejects(fn()=>Evidence::consistent([$deadline,$receipt],[$bill],[$allocation]),'recognition at exclusive cutoff');
    $deadline['boundary'] = 'closed';
    Evidence::consistent([$deadline,$receipt],[$bill],[$allocation]);
    $deadline['boundary'] = 'open'; $receipt['recognized_at'] = '2026-12-31T11:59:59.999999Z';
    Evidence::consistent([$deadline,$receipt],[$bill],[$allocation]);
    $receipt['recognized_at'] = 'unknown';
    Evidence::consistent([$deadline,$receipt],[$bill],[$allocation]);
    $changed = $allocation; $changed['cents'] = 99;
    Evidence::consistent([$deadline,$receipt],[$bill],[$changed]);
    if (isset($argv[2])) file_put_contents($argv[2],json_encode($doc,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
    echo "Pure producer checks passed; authenticated native application checks remain separate.\n";
}
