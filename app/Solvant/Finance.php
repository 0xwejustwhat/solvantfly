<?php

declare(strict_types=1);

namespace FireflyIII\Solvant;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/FinanceGovernance.php';
require_once __DIR__.'/PolicyIntegrity.php';

/** Native financial assertions. No snapshot, projected position or continuation input. */
final class Finance
{
    public static function snapshot(int $household): array
    {
        if (!Schema::hasTable('solvant_finance')) return ['financial_records'=>[]];
        $latest = [];
        foreach (DB::table('solvant_finance')->where('household',$household)->orderBy('sequence')->get() as $row) {
            $latest[$row->record_key] = json_decode($row->body,true,flags:JSON_THROW_ON_ERROR);
        }
        return ['financial_records'=>array_values($latest)];
    }

    public static function write(Request $r)
    {
        History::require(DB::transactionLevel() > 0 && $r->isJson(), 'A receipted native write is required');
        $h = $r->user()->user_group_id;
        $context = History::context($h);
        History::require($context !== null, 'Enroll status-context before recording financial assertions');
        $request = $r->json()->all();
        if (array_key_exists('changes',$request)) {
            self::fields($request,['changes']); $changes = $request['changes'];
            History::require(is_array($changes) && array_is_list($changes) && count($changes) > 0 && count($changes) <= 100,'A batch requires 1–100 native changes');
        } else $changes = [$request];
        $before = json_decode(json_encode($r->attributes->get('ledgerBefore'),JSON_THROW_ON_ERROR),true,flags:JSON_THROW_ON_ERROR);
        $candidate = $before; $writes = []; $keys = [];
        foreach ($changes as $v) {
            History::require(is_array($v),'Native change must be an object');
            self::fields($v,['key','kind','reference','replaces'],['facts','amendment']);
            self::key($v['key']);
            History::require(array_key_exists('facts',$v) !== array_key_exists('amendment',$v), 'Supply correction facts or an accepted property amendment, never both');
            if (array_key_exists('amendment',$v)) {
                History::require($v['kind'] === 'policy' && is_array($v['amendment']), 'Property amendment requires a policy command');
                $prior = array_column($before['financial_records'] ?? [],null,'id')[$v['key']] ?? null;
                $v['facts'] = FinanceGovernance::amendment($v['amendment'],$prior,$r->header('Effective-At'));
            }
            History::require(is_string($v['reference']) && trim($v['reference']) !== '', 'Source reference required');
            History::require(is_array($v['facts']) && !array_is_list($v['facts']), 'Named native facts required');
            History::require(is_int($v['replaces']) && $v['replaces'] >= 0, 'Expected prior version required, zero for a new assertion');
            History::require(!isset($keys[$v['key']]),'One correction per native key in a batch'); $keys[$v['key']] = true;
            $old = array_column($before['financial_records'] ?? [],null,'id')[$v['key']] ?? null;
            History::require(($old['version'] ?? 0) === $v['replaces'], 'Financial assertion version changed',409);
            History::require(!$old || $old['kind'] === $v['kind'], 'Correction cannot change the assertion kind');
            $row = ['id'=>$v['key'],'kind'=>$v['kind'],'version'=>$v['replaces']+1,'reference'=>$v['reference'],
                'facts'=>$v['facts'],'lineage'=>$old['lineage'] ?? [],
                'change'=>isset($v['amendment']) ? 'amendment' : ($old ? 'correction' : (isset($v['facts']['amends']) ? 'policy_version' : 'record'))];
            $row['anchors'] = self::anchors($row,$before);
            if ($old) Clearing::sameIdentity($old,$row);
            Clearing::anchor($row,$before);
            if ($old) $row['lineage'][] = ['version'=>$old['version'],'reference'=>$old['reference']];
            $candidate['financial_records'] = array_values(array_filter($candidate['financial_records'] ?? [],static fn($x)=>$x['id'] !== $row['id']));
            $candidate['financial_records'][] = $row;
            $writes[] = $row;
        }
        // Admission checks the current source image. Backdated corrections must
        // not turn already recorded later journals into future postings here.
        $validationAt = max(History::instant($r->header('Effective-At')),
            DB::table('solvant_versions')->where('household',$h)->max('effective') ?? '');
        $wire = (new Export())->build($candidate,$h,$validationAt,['zone'=>$context->zone,'reference'=>$context->reference]);
        Schema04::validate($wire);
        FinanceGovernance::transition($before,$candidate,$r->header('Effective-At'));
        Clearing::admitted($writes,$candidate,$wire);
        foreach ($writes as $row) DB::table('solvant_finance')->insert(['household'=>$h,'record_key'=>$row['id'],'version'=>$row['version'],'body'=>json_encode($row,JSON_THROW_ON_ERROR)]);
        return response()->json(['records'=>array_map(static fn($v)=>['key'=>$v['id'],'version'=>$v['version']],$writes)]);
    }

    /** Bind assertions to source images, never just a reusable bank reference. */
    public static function anchors(array $row, array $native): array
    {
        $anchors = []; $f = $row['facts'];
        $refs = match ($row['kind']) {
            'debit_basis'=>[$f['observation'] ?? null],
            'joint_domain'=>$f['observations'] ?? [],
            'payable'=>isset($f['attempt']) ? [$f['attempt']] : [],
            default=>[],
        };
        History::require(is_array($refs) && array_is_list($refs),'Observation references must be a list');
        foreach ($refs as $reference) {
            History::require(is_string($reference),'Observation reference required');
            $o = array_column($native['observations'] ?? [],null,'reference')[$reference] ?? null;
            History::require($o !== null,'Unknown native observation');
            $anchors['observations'][$reference] = $o;
            if ($o['journal'] !== null) {
                Export::observationOperation($native,$reference);
                $anchors['journals'][$o['journal']] = array_column($native['journals'] ?? [],null,'id')[$o['journal']];
            }
            if ($row['kind'] === 'debit_basis') $anchors['position'] = array_column($native['positions'] ?? [],null,'account')[$o['account']] ?? null;
        }
        if ($row['kind'] === 'payable') {
            History::require(is_int($f['bill'] ?? null),'Native bill ID required');
            $bill = array_column($native['bills'] ?? [],null,'id')[$f['bill']] ?? null;
            History::require($bill !== null,'Unknown native bill');
            $anchors['occurrence'] = $bill['date'];
        }
        return $anchors;
    }

    public static function stale(array $row, array $native): bool
    {
        foreach ($row['anchors']['observations'] ?? [] as $reference=>$image) {
            if ((array_column($native['observations'] ?? [],null,'reference')[$reference] ?? null) != $image) return true;
            // Old attached assertions without a journal image cannot establish identity.
            if ($image['journal'] !== null && !isset($row['anchors']['journals'][$image['journal']])) return true;
        }
        foreach ($row['anchors']['journals'] ?? [] as $id=>$image) {
            if ((array_column($native['journals'] ?? [],null,'id')[$id] ?? null) != $image) return true;
        }
        if (isset($row['anchors']['position'])) {
            $image = $row['anchors']['position'];
            if ((array_column($native['positions'] ?? [],null,'account')[$image['account']] ?? null) != $image) return true;
        }
        if ((in_array($row['kind'],['debit_basis','joint_domain'],true) || ($row['kind'] === 'payable' && isset($row['facts']['attempt']))) && empty($row['anchors']['observations'])) return true;
        return false;
    }

    private static function fields(array $v, array $required, array $optional = []): void
    {
        History::require(!array_diff($required,array_keys($v)) && !array_diff(array_keys($v),array_merge($required,$optional)), 'Missing or unexpected native financial fields');
    }

    private static function key(mixed $v): void
    {
        History::require(is_string($v) && (bool)preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,95}$/D',$v), 'Invalid native financial key');
    }

    private static function cents(mixed $v, bool $positive = false): void
    {
        History::require(is_int($v) && $v >= ($positive ? 1 : 0), 'Exact nonnegative minor units required');
    }

    private static function replace(array &$rows, string $id, array $row): void
    {
        foreach ($rows as $i=>$old) if ($old['id'] === $id) { $rows[$i] = $row; return; }
        $rows[] = $row;
    }

    private static function source(array $row, ?int $version = null): string
    {
        return Export::id('finance-source',$row['id'].':'.($version ?? $row['version']));
    }

    /** Reference objects refer to native identities; callers cannot supply wire aliases. */
    private static function ref(mixed $value, array $native, array $records, string $home): string
    {
        History::require(is_array($value) && count($value) === 1, 'Use a typed native reference object');
        $kind = array_key_first($value); $id = $value[$kind];
        History::require(is_int($id) || is_string($id) || is_bool($id),'Invalid native reference identity');
        if ($kind === 'household') { History::require($id === true,'Invalid household reference'); return $home; }
        if ($kind === 'external') { History::require($id === true,'Invalid external reference'); return 'external'; }
        if (in_array($kind,['account','bill','bill_payment','payable','observation'],true)) {
            History::require($kind === 'observation' ? is_string($id) : (is_int($id) && $id > 0),'Invalid native numeric identity');
            $collection = $kind === 'account' ? 'accounts' : ($kind === 'observation' ? 'observations' : 'bills');
            $field = $kind === 'observation' ? 'reference' : 'id';
            $match = array_column($native[$collection] ?? [],null,$field)[$id] ?? null;
            History::require($match !== null,'Unknown native '.$kind);
            if ($kind === 'account') History::require(in_array($match['type'],['Asset account','Loan','Debt','Mortgage'],true) && $match['currency'] === 'USD','Reference requires a USD holding');
            if ($kind === 'observation') {
                // Only attempt and debit-basis bindings opt into posted identity.
                History::require($match['journal'] === null,'Reference requires a detached observation');
                return Export::observationOperation($native,$id);
            }
            return Export::id(['bill_payment'=>'fulfill'][$kind] ?? $kind,$id);
        }
        $expected = ['debt'=>'debt','debt_payment'=>'debt','policy'=>'policy','action'=>'action','self_claim'=>'action','party'=>'party','variable'=>'joint_domain','stage'=>'stage','source'=>null];
        History::require(array_key_exists($kind,$expected) && is_string($id) && isset($records[$id]),'Unknown native financial reference');
        $record = $records[$id];
        History::require($expected[$kind] === null || $record['kind'] === $expected[$kind],'Wrong native financial reference kind');
        if ($kind === 'source') return self::source($record);
        if ($kind === 'party' && isset($record['facts']['creditor_id'])) return Export::id('creditor',$record['facts']['creditor_id']);
        return Export::id(['debt_payment'=>'debt-payment','self_claim'=>'self-claim'][$kind] ?? $kind,$id);
    }

    /** Reference-bearing slots are checked before the closed policy schema is used. */
    private static function policyFacts(mixed $v, array $native, array $records, string $home, string $field = ''): mixed
    {
        $single = ['operation','claim','component','principal','chargeTo','actor','editor','observer','inquiry','variable','draw','settlement','merchant','account','authority'];
        $many = ['operations','allowed','grantedDraws','occupyingComponents','evidence'];
        if (in_array($field,$single,true)) return self::ref($v,$native,$records,$home);
        if (in_array($field,$many,true)) {
            History::require(is_array($v) && array_is_list($v),'Native reference list required');
            return array_map(static fn($r)=>self::ref($r,$native,$records,$home),$v);
        }
        // A submission parent is a native payment; later parents are local event keys.
        if ($field === 'parent' && is_array($v)) return self::ref($v,$native,$records,$home);
        if (!is_array($v)) return $v;
        $result = [];
        foreach ($v as $key=>$child) $result[$key] = self::policyFacts($child,$native,$records,$home,is_string($key) ? $key : $field);
        return $result;
    }

    public static function project(array &$out, array $native): void
    {
        $records = array_column($native['financial_records'] ?? [],null,'id');
        if (!$records) return;
        History::require(count($records) === count($native['financial_records']), 'Duplicate native financial identity');
        FinanceGovernance::versions($records);
        $home = $out['household'];
        $ref = static fn($v)=>self::ref($v,$native,$records,$home);
        $covered = []; $attempts = [];
        foreach ($records as $row) {
            $previous = null;
            foreach (array_merge($row['lineage'],[['version'=>$row['version'],'reference'=>$row['reference']]]) as $source) {
                $id = self::source($row,$source['version']);
                $s = ['id'=>$id,'source'=>$source['reference'],'scope'=>'Native '.$row['kind'].' assertion '.$row['id']];
                if ($previous !== null) $s['supersedes'] = [$previous];
                $out['sources'][] = $s; $previous = $id;
            }
        }
        // Identity-producing records precede terms, independent of recording or array order.
        foreach (['party','payable','debt','action','debit_basis','joint_domain','payment_right','policy','funding','schedule','stage','lock','priority'] as $kind) foreach ($records as $row) {
            if ($row['kind'] !== $kind) continue;
            $f = $row['facts']; $ev = [self::source($row)];
            if (self::stale($row,$native)) {
                $gap = Export::id('stale-finance',$row['id']);
                $out['gaps'][$gap] = ['id'=>$gap,'evidence'=>$ev,'subject'=>$home,'field'=>'nativeFinancialEvidence.'.$row['id'],'reason'=>'conflict'];
                continue;
            }
            $record = static fn($id)=>['id'=>$id,'evidence'=>$ev];
            if ($kind === 'party') {
                self::fields($f,['name','aliases'],['creditor_id']);
                History::require(is_string($f['name']) && trim($f['name']) !== '' && is_array($f['aliases']) && array_is_list($f['aliases']) && count(array_filter($f['aliases'],'is_string')) === count($f['aliases']),'Invalid creditor identity');
                if (isset($f['creditor_id'])) {
                    History::require(is_string($f['creditor_id']), 'Existing creditor requires its native string ID');
                    $existing = array_column($native['arrangements']['creditors'] ?? [],null,'id')[$f['creditor_id']] ?? null;
                    $aliases = $f['aliases']; $priorAliases = $existing['aliases'] ?? []; sort($aliases); sort($priorAliases);
                    History::require($existing !== null && $existing['name'] === $f['name'] && $aliases === $priorAliases, 'Creditor reconciliation conflicts with native identity');
                    foreach ($out['parties'] as &$party) if ($party['id'] === Export::id('creditor',$f['creditor_id'])) $party['evidence'] = array_values(array_unique(array_merge($party['evidence'],$ev)));
                    unset($party);
                } else $out['parties'][] = $record(Export::id('party',$row['id']))+['role'=>'external'];
                foreach ($out['sources'] as &$source) if ($source['id'] === $ev[0]) $source['scope'] .= ': '.$f['name'];
                unset($source);
            } elseif ($kind === 'payable' || $kind === 'debt') {
                $isBill = $kind === 'payable';
                self::fields($f,[$isBill ? 'bill' : 'account','payer','creditor','face_cents','outstanding_cents','binding','status','fulfillment','due_at','boundary'],['attempt','commitment']);
                self::cents($f['face_cents'],true); self::cents($f['outstanding_cents']);
                $account = $ref(['account'=>$f['payer']]);
                $a = array_column($native['accounts'],null,'id')[$f['payer']];
                History::require($a['type'] === 'Asset account','Payment source must be a native asset');
                if ($isBill && isset($row['anchors']['occurrence'])) History::require(
                    (array_column($native['bills'],null,'id')[$f['bill']]['date'] ?? null) === $row['anchors']['occurrence'],
                    'Bill occurrence changed: correct the payable assertion explicitly');
                $claim = $isBill ? $ref(['bill'=>$f['bill']]) : Export::id('debt',$row['id']);
                History::require(!isset($covered[$claim]),'Duplicate native claim assertion'); $covered[$claim] = true;
                $balance = $isBill ? Export::id('payable',$f['bill']) : $ref(['account'=>$f['account']]);
                if (!$isBill) {
                    $position = array_column($native['positions'] ?? [],null,'account')[$f['account']] ?? null;
                    History::require($position !== null && $position['confirmed'] && $position['cents'] === $f['outstanding_cents'] && ($position['payer'] ?? null) === $f['payer'],'Typed debt needs its matching confirmed native position and payer');
                    $a = array_column($native['accounts'],null,'id')[$f['account']];
                    History::require(in_array($a['type'],['Loan','Debt','Mortgage'],true),'Debt contract requires a liability account');
                    History::require(!isset($covered[$balance]),'Duplicate debt account'); $covered[$balance] = true;
                }
                History::require(in_array($f['binding'],['actual','potential','unknown'],true) && in_array($f['status'],['open','pending','complete','terminated','unresolved'],true),'Invalid claim status');
                History::require(in_array($f['fulfillment'],['complete','acknowledged','policy'],true),'Unknown fulfillment criterion');
                History::require(in_array($f['boundary'],['open','closed','unknown'],true),'Unknown deadline boundary');
                History::require($f['fulfillment'] === 'acknowledged' || $f['status'] !== 'complete' || $f['outstanding_cents'] === 0,'Completed claim retains outstanding debt');
                $due = $f['due_at'] === 'unknown' ? 'unknown' : History::instant($f['due_at']);
                $op = $isBill ? Export::id('fulfill',$f['bill']) : Export::id('debt-payment',$row['id']);
                $attempt = $f['attempt'] ?? null;
                if (!$isBill) History::require($f['fulfillment'] === 'policy','Debt repayments require an explicit staged settlement policy');
                if ($attempt !== null) {
                    History::require($isBill && $f['fulfillment'] !== 'policy','Attempt binding is for direct bill settlement');
                    History::require(is_string($attempt),'Native observation reference required');
                    $op = Export::observationOperation($native,$attempt);
                    History::require(!isset($attempts[$op]),'One direct attempt cannot fulfill multiple payable claims');
                    $attempts[$op] = true;
                    $mapped = array_column($out['operations'],null,'id')[$op];
                    History::require($mapped['status'] === $f['status'],'Bill and observation status conflict');
                    $o = array_column($native['observations'],null,'reference')[$attempt];
                    History::require($o['account'] === $f['payer'] && $o['cents'] === -$f['face_cents'],'Bill attempt amount/source mismatch');
                    if ($o['journal'] !== null) {
                        $journal = array_column($native['journals'],null,'id')[$o['journal']];
                        History::require($journal['bill'] === null || $journal['bill'] === $f['bill'],'Attempt journal belongs to another bill');
                        $allocated = 0;
                        foreach ($native['allocations'] ?? [] as $portion) if ($portion['journal'] === $o['journal']) {
                            History::require($portion['bill'] === $f['bill'] && $portion['date'] === $row['anchors']['occurrence'],'Direct attempt has an allocation to another occurrence');
                            $allocated += $portion['cents'];
                        }
                        History::require($allocated <= $f['face_cents'],'Allocations exceed the direct attempt');
                    }
                }
                // Direct core form has one face and one occurrence. Reduced principal
                // and repeatable portions need the explicit settlement policy form.
                if ($f['fulfillment'] === 'complete') History::require(($f['status'] === 'complete' && $f['outstanding_cents'] === 0) || $f['face_cents'] === $f['outstanding_cents'],'Use a settlement policy for partially fulfilled debt');
                if ($f['fulfillment'] === 'acknowledged') {
                    History::require($attempt !== null,'Acknowledged settlement requires an evidenced native attempt');
                    $accepted = 0;
                    foreach ($out['receipts'] ?? [] as $receipt) if ($receipt['movement'] === $op && $receipt['claim'] === $claim && $receipt['response'] === 'accepted') $accepted += $receipt['amount'];
                    History::require($accepted <= $f['face_cents'],'Recognition exceeds the direct payable face');
                    History::require($f['outstanding_cents'] === $f['face_cents'] - $accepted,'Outstanding payable must match explicit creditor recognition');
                }
                if ($attempt === null) self::replace($out['operations'],$op,$record($op)+['effect'=>'decrease','target'=>$account,'property'=>'balance','controller'=>$home,'status'=>$f['status'],'amount'=>$f['face_cents'],'unit'=>'USD']);
                else $out['operations'] = array_values(array_filter($out['operations'],static fn($o)=>$o['id'] !== Export::id('fulfill',$f['bill'])));
                $c = $record($claim)+['kind'=>'obligation','bearer'=>$home,'beneficiary'=>$ref(['party'=>$f['creditor']]),'operation'=>$op,'binding'=>$f['binding'],'due'=>$due,'dueBoundary'=>$f['boundary']];
                if (isset($f['commitment'])) $c['commitment'] = $f['commitment'];
                if ($f['fulfillment'] !== 'policy') {
                    $criterion = Export::id('criterion',$row['id']); $c['criterion'] = $criterion;
                    $out['terms'][] = $record($criterion)+['kind'=>'settlement','applies'=>[$claim,$op],'params'=>['on'=>$f['fulfillment'],'mode'=>'full','holdPending'=>false,'retry'=>false]];
                    // The direct form's operation is the obligation. No second balance.
                    if ($isBill) $out['resources'] = array_values(array_filter($out['resources'],static fn($r)=>$r['id'] !== $balance));
                }
                foreach ($out['claims'] as $oldClaim) if ($oldClaim['id'] === $claim && isset($oldClaim['timeliness'])) {
                    History::require($oldClaim['due'] === $due && $oldClaim['dueBoundary'] === $f['boundary'],'Claim and creditor deadline evidence conflict');
                    $c['timeliness'] = $oldClaim['timeliness'];
                }
                self::replace($out['claims'],$claim,$c);
                if ($f['fulfillment'] === 'policy' || !$isBill) self::replace($out['resources'],$balance,$record($balance)+['owner'=>$home,'measure'=>'principal','unit'=>'USD','value'=>$f['outstanding_cents'],'basis'=>'posted']);
                foreach ($out['gaps'] as $i=>$gap) if (in_array($gap['subject'],[$claim,$balance,Export::id('fulfill',$f['bill'] ?? '')],true) && in_array($gap['field'],['value','binding','outstanding','amount'],true)) unset($out['gaps'][$i]);
                foreach ($out['accounting']['bills'] as &$b) if ($b['claim'] === $claim) {
                    History::require($b['creditor'] === null || $b['creditor'] === $c['beneficiary'], 'Typed creditor conflicts with existing contract identity; reconcile explicitly');
                    $party = $records[$f['creditor']]['facts']; $b['creditor'] = $c['beneficiary']; $b['aliases'] = $party['aliases'];
                    History::require($b['accountForce'] !== 'mandatory' || $b['source'] === $account,'Payment violates mandatory bill account');
                }
                unset($b);
                if ($isBill && !in_array($claim,array_column($out['billTerms'],'claim'),true)) {
                    $bill = array_column($native['bills'],null,'id')[$f['bill']];
                    $source = array_column($out['accounting']['bills'],null,'claim')[$claim]['source'];
                    $out['billTerms'][] = $record(Export::id('recorded-bill-terms',$f['bill']))+['claim'=>$claim,'unit'=>'USD','dueDate'=>$bill['date']]+($source === null ? [] : ['account'=>$source]);
                }
                foreach ($out['billTerms'] as $b) if ($b['claim'] === $claim && isset($b['acceptedAccounts'])) History::require(in_array($account,$b['acceptedAccounts'],true),'Payment source is outside accepted accounts');
                foreach ($out['accounting']['positions'] as &$p) if (!$isBill && $p['account'] === $balance) {
                    History::require(!$p['confirmed'] || $p['cents'] === null || $p['cents'] === $f['outstanding_cents'],'Debt assertion conflicts with confirmed position');
                    $p['debt'] = $claim;
                }
                unset($p);
            } elseif ($kind === 'action') {
                self::fields($f,['purpose','account','amount_cents','status'],['due_at']);
                self::cents($f['amount_cents'],true);
                History::require(in_array($f['purpose'],['draw','inquiry','reserve'],true),'Unsupported native action purpose');
                History::require($f['status'] === 'open' || ($f['purpose'] === 'inquiry' && $f['status'] === 'complete'),'Action records define open rights; only evidenced inquiries can be complete');
                $id = Export::id('action',$row['id']);
                $out['operations'][] = $record($id)+['effect'=>$f['purpose'] === 'draw' ? 'increase' : 'decrease','target'=>$ref(['account'=>$f['account']]),'property'=>'balance','controller'=>$home,'status'=>$f['status'],'amount'=>$f['amount_cents'],'unit'=>'USD'];
                if ($f['purpose'] === 'reserve') {
                    History::require(isset($f['due_at']),'Reserve due instant required');
                    $out['claims'][] = $record(Export::id('self-claim',$row['id']))+['kind'=>'self','bearer'=>$home,'beneficiary'=>$home,'operation'=>$id,'binding'=>'actual','due'=>History::instant($f['due_at'])];
                }
            } elseif ($kind === 'debit_basis') {
                self::fields($f,['observation','inclusion','position_reference']);
                History::require(is_string($f['observation']),'Native observation reference required');
                $op = Export::observationOperation($native,$f['observation']);
                $o = array_column($native['observations'],null,'reference')[$f['observation']];
                $p = array_column($native['positions'] ?? [],null,'account')[$o['account']] ?? null;
                History::require($o['cents'] < 0 && $p && $p['confirmed'] && is_string($p['date'] ?? null) && $p['date'] <= (new \DateTimeImmutable($out['householdDate']))->setTimezone(new \DateTimeZone($out['zone']))->format('Y-m-d') && $p['reference'] === $f['position_reference'],'Debit basis requires its confirmed reported position');
                History::require(in_array($f['inclusion'],['included','excluded','unknown'],true),'Invalid debit inclusion');
                History::require(!isset($covered[$op]),'Conflicting debit inclusion assertions'); $covered[$op] = true;
                foreach ($out['resources'] as &$resource) if ($resource['id'] === Export::id('account',$o['account'])) {
                    if ($f['inclusion'] === 'unknown') {
                        $gap = Export::id('inclusion-gap',$row['id']);
                        $out['gaps'][$gap] = ['id'=>$gap,'evidence'=>$ev,'subject'=>$resource['id'],'field'=>'inclusion.'.$op,'reason'=>'unknown'];
                    }
                    if ($o['journal'] !== null) {
                        $journal = array_column($native['journals'],null,'id')[$o['journal']];
                        $expected = $journal['date'] <= $p['date'] ? 'included' : 'excluded';
                        History::require($f['inclusion'] === $expected,'Posted debit inclusion contradicts the reported position cutoff');
                    }
                    if ($f['inclusion'] !== 'unknown') {
                        $key = $f['inclusion'] === 'included' ? 'includes' : 'excludes';
                        $opposite = $key === 'includes' ? 'excludes' : 'includes';
                        History::require(!in_array($op,$resource[$opposite] ?? [],true),'Conflicting movement inclusion');
                        if (!in_array($op,$resource[$key] ?? [],true)) $resource[$key][] = $op;
                    }
                    $resource['evidence'][] = $ev[0];
                }
                unset($resource);
            } elseif ($kind === 'joint_domain') {
                self::fields($f,['observations','outcomes'],['disclose_at']);
                History::require(is_array($f['observations']) && count($f['observations']) > 0 && count(array_unique($f['observations'])) === count($f['observations']),'Distinct observations required');
                $ops = array_map(static fn($id)=>$ref(['observation'=>$id]),$f['observations']);
                foreach ($f['observations'] as $id) History::require((array_column($native['observations'],null,'reference')[$id]['status'] ?? '') === 'ambiguous' && (array_column($native['observations'],null,'reference')[$id]['journal'] ?? null) === null,'Joint domain requires unresolved detached observations');
                History::require(is_array($f['outcomes']) && count($f['outcomes']) > 0,'Supported outcomes required');
                $variable = Export::id('variable',$row['id']); $labels = [];
                foreach ($f['outcomes'] as $label=>$statuses) {
                    self::key($label); History::require(is_array($statuses) && array_is_list($statuses) && count($statuses) === count($ops) && !array_diff($statuses,['open','pending','complete','terminated']),'Complete supported status assignment required');
                    $labels[] = $label; $effects = [];
                    foreach ($ops as $i=>$op) $effects[] = ['subject'=>$op,'field'=>'status','value'=>$statuses[$i]];
                    $out['cases'][] = $record(Export::id('case',$row['id'].':'.$label))+['variable'=>$variable,'label'=>$label,'effects'=>$effects];
                }
                $out['variables'][] = $record($variable)+['control'=>'external','actor'=>'external','unit'=>'status','alternatives'=>$labels];
                if (array_key_exists('disclose_at',$f)) $out['variables'][array_key_last($out['variables'])]['discloseAt'] = $f['disclose_at'];
            } elseif ($kind === 'payment_right') {
                self::fields($f,['bill','from','until','floor_cents','partial']);
                $op = $ref(['bill_payment'=>$f['bill']]);
                History::require(in_array($f['partial'],['allowed','forbidden','unknown'],true),'Explicit partial-payment permission required');
                self::cents($f['floor_cents']);
                $from = History::instant($f['from']); $until = History::instant($f['until']);
                History::require($from <= $until,'Inverted payment access window');
                $out['terms'][] = $record(Export::id('right',$row['id']))+['kind'=>'access','applies'=>[$op],
                    'from'=>$from,'until'=>$until,'params'=>['mode'=>'onceImmediate','floor'=>$f['floor_cents'],'partialPayments'=>$f['partial']]];
            } elseif ($kind === 'stage') {
                self::fields($f,['subject','point','at','phase'],['atomic_group','before']);
                $stage = $record(Export::id('stage',$row['id']))+['subject'=>$ref($f['subject']),'point'=>$f['point'],'at'=>$f['at'],'phase'=>$f['phase']];
                if (isset($f['atomic_group'])) $stage['atomicGroup'] = $f['atomic_group'];
                if (isset($f['before'])) $stage['before'] = array_map(static fn($v)=>$ref(['stage'=>$v]),$f['before']);
                $out['stages'][] = $stage;
            } elseif ($kind === 'lock') {
                self::fields($f,['subject','policy']);
                $out['links'][] = $record(Export::id('locked-policy',$row['id']))+['kind'=>'lockedTerm','left'=>$ref($f['subject']),'right'=>$ref(['policy'=>$f['policy']])];
            } elseif ($kind === 'priority') {
                self::fields($f,['first','second']);
                $first = $ref($f['first']); $second = $ref($f['second']);
                History::require($first !== $second,'Self precedence is invalid');
                $out['terms'][] = $record(Export::id('priority',$row['id']))+['kind'=>'priority','applies'=>[$first,$second],'params'=>['mode'=>'before','first'=>$first,'second'=>$second]];
            } elseif ($kind === 'policy') {
                self::fields($f,['type','terms'],['amends']);
                History::require(is_array($f['terms']) && !array_intersect(['id','evidence','kind'],array_keys($f['terms'])),'Policy identity and evidence are native-owned');
                $p = $record(Export::id('policy',$row['id']))+['kind'=>$f['type']]+self::policyFacts($f['terms'],$native,$records,$home);
                History::require(isset($p['start'],$p['end']) && History::instant($p['start']) < History::instant($p['end']),'Policy requires a positive effective interval');
                if ($p['kind'] === 'disclosure' && !in_array($p['variable'],array_column($out['variables'],'id'),true)) {
                    $gap = Export::id('disclosure-gap',$row['id']);
                    $out['gaps'][$gap] = ['id'=>$gap,'evidence'=>$ev,'subject'=>$p['inquiry'],'field'=>'disclosure','reason'=>'incomplete'];
                    continue;
                }
                $out['policies'][] = $p;
                if (in_array($p['kind'],['settle','instruction','selfClaim'],true)) foreach ($out['claims'] as &$c) if ($c['id'] === $p['claim']) {
                    History::require(!isset($c['criterion']),'Two fulfillment criteria for one claim'); $c['criterion'] = $p['id'];
                }
                unset($c);
                if ($p['kind'] === 'instruction') foreach ($records as $assertion) if ($assertion['kind'] === 'payable' && Export::id('bill',$assertion['facts']['bill']) === $p['claim']) {
                    $balance = Export::id('payable',$assertion['facts']['bill']);
                    $out['resources'] = array_values(array_filter($out['resources'],static fn($r)=>$r['id'] !== $balance));
                }
            } elseif ($kind === 'funding') {
                self::fields($f,['debt','bill','occurrence','amount_cents','settlement_date','state','permission','principal_included','prerequisites']);
                $out['fundingLinks'][] = $record(Export::id('funding',$row['id']))+['debt'=>$ref(['debt'=>$f['debt']]),'bill'=>$ref(['bill'=>$f['bill']]),'occurrence'=>$f['occurrence'],'unit'=>'USD','amount'=>$f['amount_cents'],'settlementDate'=>$f['settlement_date'],'state'=>$f['state'],'permission'=>$f['permission'],'principalIncluded'=>$f['principal_included'],'prerequisites'=>$f['prerequisites']];
            } elseif ($kind === 'schedule') {
                self::fields($f,['claim','payments'],['allocation']);
                $claim = $ref($f['claim']); $current = [];
                History::require(is_array($f['payments']) && array_is_list($f['payments']),'Native schedule requires a payment list');
                foreach ($f['payments'] as $p) {
                    History::require(is_array($p),'Invalid schedule member');
                    self::fields($p,['key','date','amount_cents','status']);
                    History::require(!in_array($p['key'],array_column($current,'id'),true),'Duplicate schedule member');
                    $current[] = ['id'=>$p['key'],'date'=>$p['date'],'amount'=>$p['amount_cents'],'status'=>$p['status']];
                }
                $s = $record(Export::id('finance-schedule',$row['id']))+['claim'=>$claim,'unit'=>'USD','current'=>$current,'mode'=>'fixed'];
                if (isset($f['allocation'])) {
                    $s['allocation'] = $f['allocation'];
                    $order = $f['allocation']['order'] ?? [];
                    History::require(is_array($order) && count($order) === count($current) && !array_diff(array_column($current,'id'),$order),'Schedule allocation must order all members');
                }
                FinanceGovernance::schedule($out,$s);
            }
        }
        Clearing::project($out,$native);
        foreach ($records as $row) History::require(in_array($row['kind'],array_merge(Clearing::KINDS,['party','payable','debt','action','debit_basis','joint_domain','payment_right','policy','funding','schedule','stage','lock','priority']),true),'Unsupported native financial record kind');
        // Shape validation precedes arithmetic and semantic checks.
        $shape = $out; $shape['gaps'] = array_values($shape['gaps']);
        Schema04::validate($shape);
        self::integrity($out);
    }

    private static function integrity(array &$out): void
    {
        $ops = array_column($out['operations'],null,'id'); $claims = array_column($out['claims'],null,'id');
        $resources = array_column($out['resources'],null,'id');
        $policies = array_column($out['policies'] ?? [],null,'id');
        $parties = array_column($out['parties'],null,'id');
        $variables = array_column($out['variables'],null,'id');
        $sources = array_column($out['sources'],null,'id');
        $all = [];
        foreach (['sources','parties','resources','operations','claims','arrangements','routes','links','variables','terms','cases','schedules','billTerms','fundingLinks','transferTerms','paymentEvidence','statusDomains','receipts','stages','policies'] as $collection) foreach ($out[$collection] ?? [] as $r) {
            History::require(!isset($all[$r['id']]),'Duplicate exported financial identity'); $all[$r['id']] = true;
        }
        $referenceTypes = ['operation'=>$ops,'operations'=>$ops,'claim'=>$claims,'component'=>$resources,
            'principal'=>$resources,'chargeTo'=>$resources,'account'=>$resources,'allowed'=>$resources,
            'editor'=>$parties,'observer'=>$parties,'authority'=>$parties,'actor'=>$parties,'merchant'=>$parties,
            'draw'=>$ops,'grantedDraws'=>$ops,'inquiry'=>$ops,'settlement'=>$policies,'variable'=>$variables,
            'occupyingComponents'=>$resources,'evidence'=>$sources];
        $checkRefs = function (array $row) use (&$checkRefs,$referenceTypes): void {
            foreach ($row as $key=>$v) {
                if (isset($referenceTypes[$key])) {
                    foreach (is_array($v) ? $v : [$v] as $id) History::require(is_string($id) && isset($referenceTypes[$key][$id]),'Policy reference has wrong type: '.$key);
                } elseif (is_array($v)) $checkRefs($v);
            }
        };
        foreach ($policies as $policy) $checkRefs($policy);
        PolicyIntegrity::check($out);
        foreach ($out['terms'] as $t) if ($t['kind'] === 'access') {
            $op = $t['applies'][0];
            History::require(isset($ops[$op]) && $ops[$op]['controller'] === $out['household'],'Direct right requires a recorded household payment');
            History::require(!isset($direct[$op]),'Duplicate direct payment rights'); $direct[$op] = true;
        }
        foreach ($out['links'] as $link) if ($link['kind'] === 'lockedTerm') History::require(isset($all[$link['left']],$policies[$link['right']]),'Missing locked policy or subject');
        $edges = [];
        foreach ($out['terms'] as $t) if ($t['kind'] === 'priority') $edges[$t['params']['first']][] = $t['params']['second'];
        $stages = array_column($out['stages'] ?? [],null,'id');
        foreach ($stages as $stage) {
            History::require(isset($all[$stage['subject']]),'Missing stage subject');
            if (is_string($stage['at']) && $stage['at'] !== 'unknown' && $stage['phase'] === 'already') History::require(History::instant($stage['at']) <= History::instant($out['householdDate']),'Already stage lies after household date');
            foreach ($stage['before'] ?? [] as $after) { History::require(isset($stages[$after]),'Missing successor stage'); $edges[$stage['id']][] = $after; }
        }
        $visiting = []; $visited = [];
        $visit = function ($id) use (&$visit,&$visiting,&$visited,$edges): void {
            History::require(!isset($visiting[$id]),'Cyclic financial precedence');
            if (isset($visited[$id])) return;
            $visiting[$id] = true;
            foreach ($edges[$id] ?? [] as $next) $visit($next);
            unset($visiting[$id]); $visited[$id] = true;
        };
        foreach (array_keys($edges) as $id) $visit($id);
        $domains = [];
        foreach ($out['statusDomains'] ?? [] as $d) foreach ($d['operations'] as $op) {
            History::require(!isset($domains[$op]),'Multiple determining status domains'); $domains[$op] = true;
        }
        foreach ($out['cases'] as $c) foreach ($c['effects'] as $e) {
            History::require(!isset($domains[$e['subject']]) || $domains[$e['subject']] === $c['variable'],'Conflicting joint or independent status domains');
            $domains[$e['subject']] = $c['variable'];
        }
        foreach ($out['fundingLinks'] as $f) {
            History::require(isset($claims[$f['debt']],$claims[$f['bill']]),'Funding requires recorded debt and bill claims');
            if (!empty($f['prerequisites'])) {
                $plans = array_values(array_filter($out['schedules'],static fn($s)=>$s['claim'] === $f['debt']));
                History::require(count($plans) === 1 && !array_diff($f['prerequisites'],array_column($plans[0]['current'],'id')),'Funding prerequisites require one matching debt schedule');
            }
        }
        $grants = [];
        $direct ??= [];
        foreach ($out['policies'] ?? [] as $p) {
            if (in_array($p['kind'],['grant','permission'],true)) foreach ($p['operations'] as $op) {
                History::require(!isset($direct[$op]),'Direct and policy grants cannot duplicate one payment');
                History::require(isset($ops[$op]) && $ops[$op]['controller'] === $out['household'],'Grant must identify a household-controlled native operation');
                foreach ($grants[$op] ?? [] as $prior) History::require(History::instant($p['end']) <= History::instant($prior['start']) || History::instant($p['start']) >= History::instant($prior['end']),'Overlapping payment grants');
                $grants[$op][] = $p;
            }
            if (isset($p['claim'])) History::require(isset($claims[$p['claim']]),'Policy claim is not recorded');
            foreach (['uses','rejections','events','debtChanges','failures','editAttempts'] as $list) {
                $last = null; $seen = [];
                foreach ($p[$list] ?? [] as $event) {
                    $at = History::instant($event['at']);
                    History::require($at <= History::instant($out['householdDate']) && ($last === null || $at >= $last),'Policy history is future-dated or out of order'); $last = $at;
                    if (isset($event['event'])) { History::require(!isset($seen[$event['event']]),'Duplicate policy event'); $seen[$event['event']] = true; }
                }
            }
            if (in_array($p['kind'],['grant','permission'],true)) foreach ($p['uses'] as $use) {
                History::require(in_array($use['operation'],$p['operations'],true) && History::instant($use['at']) >= History::instant($p['start']) && History::instant($use['at']) < History::instant($p['end']),'Use is outside its grant');
                if ($p['kind'] === 'grant' || $p['countOn'] === 'submit') History::require($use['gross'] >= $p['minimum'] && ($use['gross']-$p['minimum']) % $p['increment'] === 0,'Use violates amount grid');
            }
            if (in_array($p['kind'],['grant','permission'],true) && !$p['repeat'] && ($p['kind'] === 'grant' || $p['countOn'] === 'submit')) {
                $counts = array_count_values(array_column($p['uses'],'operation'));
                History::require(!$counts || max($counts) <= 1,'Nonrepeatable grant used more than once');
            }
            if (in_array($p['kind'],['grant','permission'],true)) foreach ($p['rejections'] ?? [] as $rejection) {
                History::require(in_array($rejection['operation'],$p['operations'],true) && $rejection['actor'] === $ops[$rejection['operation']]['controller'],'Rejected request authority mismatch');
                $at = History::instant($rejection['at']);
                History::require($at >= History::instant($p['start']) && $at < History::instant($p['end']) && $rejection['requested'] >= $p['minimum'] && ($rejection['requested']-$p['minimum']) % $p['increment'] === 0,'Rejected request outside grant terms');
            }
            if ($p['kind'] === 'instruction') {
                History::require(!isset($direct[$claims[$p['claim']]['operation']]),'Instruction cannot duplicate a direct payment right');
                $previous = null;
                foreach ($p['versions'] as $i=>$v) {
                    History::require($v['version'] === $i+1 && in_array($v['account'],$p['allowed'],true),'Invalid instruction version/account');
                    $effective = History::instant($v['effective']);
                    $edited = new \DateTimeImmutable(History::instant($v['editedAt']));
                    History::require($effective === $edited->modify('+'.$p['editDelaySeconds'].' seconds')->format('Y-m-d\TH:i:s.u\Z') && ($previous === null || $effective > $previous),'Invalid instruction effective version order');
                    History::require(History::instant($v['editedAt']) <= History::instant($out['householdDate']),'Instruction edit not yet recorded as an event');
                    $previous = $effective;
                }
                History::require($p['onEdit'] !== 'collect' || array_key_exists('editAttempts',$p),'Collect-on-edit requires explicit attempt history');
            }
            if ($p['kind'] === 'disclosure') {
                $labels = $variables[$p['variable']]['alternatives'] ?? [];
                History::require(!array_key_exists('discloseAt',$variables[$p['variable']]) && count($labels) === count($p['signals']) && !array_diff($labels,array_column($p['signals'],'state')),'Paid disclosure must cover each alternative without unconditional disclosure');
            }
            if ($p['kind'] === 'counter') foreach ($p['operations'] as $op) History::require(isset($ops[$op]),'Counter operation missing');
            if ($p['kind'] === 'settle') foreach ($p['priority'] as $component) History::require(isset($resources[$component['component']]) && is_int($resources[$component['component']]['value']),'Settlement requires established component principal');
        }
        foreach ($policies as $p) {
            if ($p['kind'] === 'instruction') History::require(!isset($grants[$claims[$p['claim']]['operation']]),'Instruction cannot duplicate discretionary grant');
            if ($p['kind'] === 'settle') self::settlementHistory($p,$out,$ops,$claims,$resources,$grants);
            if (in_array($p['kind'],['counter','permission'],true)) {
                self::counterHistory($p,$out,$policies,$claims,$ops);
                foreach ($p['additionalCaps'] ?? [] as $cap) self::counterHistory($cap+['start'=>$p['start'],'end'=>$p['end']],$out,$policies,$claims,$ops);
            }
        }
        $authorized = $direct;
        foreach ($grants as $op=>$unused) $authorized[$op] = true;
        foreach ($policies as $p) {
            if ($p['kind'] === 'instruction' || $p['kind'] === 'selfClaim') $authorized[$claims[$p['claim']]['operation']] = true;
            if ($p['kind'] === 'disclosure') $authorized[$p['inquiry']] = true;
            if ($p['kind'] === 'pool') foreach ($p['facilities'] as $facility) if (isset($facility['draw'])) $authorized[$facility['draw']] = true;
        }
        foreach ($ops as $op) if ($op['controller'] === $out['household'] && $op['status'] === 'open' && !isset($authorized[$op['id']])) {
            $id = Export::id('access-gap',$op['id']);
            $out['gaps'][$id] = ['id'=>$id,'evidence'=>$op['evidence'],'subject'=>$op['id'],'field'=>'access','reason'=>'unknown'];
        }
        foreach ($out['claims'] as $claim) if (!isset($claim['criterion'])) {
            $id = Export::id('finance-gap',$claim['id']);
            $out['gaps'][$id] = ['id'=>$id,'evidence'=>$claim['evidence'],'subject'=>$claim['id'],'field'=>'criterion','reason'=>'incomplete'];
        }
    }
    /** Verify recorded conservation only; never simulate a future or post a journal. */
    private static function settlementHistory(array $p, array $out, array $ops, array $claims, array $resources, array $grants): void
    {
        $operation = $claims[$p['claim']]['operation']; $face = $ops[$operation]['amount'];
        History::require(is_int($face),'Settlement requires an exact original face');
        $balances = []; $recognized = []; $changes = [];
        foreach ($p['priority'] as $component) {
            $id = $component['component'];
            History::require(!isset($balances[$id]),'Repeated settlement component');
            $balances[$id] = $resources[$id]['value']; $recognized[$id] = 0;
        }
        foreach ($p['events'] as $event) foreach ($event['allocation'] as $allocation) {
            History::require(isset($balances[$allocation['component']]),'Allocation outside settlement components');
            $recognized[$allocation['component']] += $allocation['amount'];
        }
        foreach ($p['debtChanges'] ?? [] as $change) $changes[] = $change;
        foreach ($out['policies'] ?? [] as $pool) if ($pool['kind'] === 'pool') foreach ($pool['facilities'] as $facility) {
            if ($facility['settlement'] !== $p['id']) continue;
            foreach ($facility['purchases'] ?? [] as $purchase) foreach ($purchase['events'] as $event) if ($event['stage'] === 'post' && History::instant($event['at']) >= History::instant($p['start'])) {
                $changes[] = ['event'=>$event['id'],'at'=>$event['at'],'component'=>$facility['principal'],'delta'=>$event['amount']];
            }
        }
        $changeIds = [];
        foreach ($changes as $change) {
            History::require(isset($balances[$change['component']]) && !isset($changeIds[$change['event']]),'Duplicate or foreign debt change');
            $changeIds[$change['event']] = true;
            $balances[$change['component']] -= $change['delta'];
        }
        foreach ($balances as $id=>&$value) { $value += $recognized[$id]; History::require($value >= 0,'Negative opening principal'); }
        unset($value);
        History::require(array_sum($balances) === $face,'Settlement face does not reconcile to recorded principal');
        $timeline = [];
        foreach ($changes as $i=>$change) $timeline[] = ['at'=>History::instant($change['at']),'type'=>0,'ordinal'=>$i,'row'=>$change];
        foreach ($p['events'] as $i=>$event) $timeline[] = ['at'=>History::instant($event['at']),'type'=>1,'ordinal'=>$i,'row'=>$event];
        usort($timeline,static fn($a,$b)=>[$a['at'],$a['type'],$a['ordinal']] <=> [$b['at'],$b['type'],$b['ordinal']]);
        $events = []; $children = []; $committed = 0;
        foreach ($timeline as $entry) {
            $e = $entry['row'];
            History::require($entry['at'] >= History::instant($p['start']) && $entry['at'] <= History::instant($out['householdDate']),'Settlement history outside recorded coverage');
            if ($entry['type'] === 0) {
                $balances[$e['component']] += $e['delta'];
                History::require($balances[$e['component']] >= 0 && array_sum($balances) >= $committed,'Debt change invalidates committed principal');
                continue;
            }
            History::require(!isset($events[$e['event']]) && !isset($changeIds[$e['event']]),'Duplicate settlement event identity');
            $stage = $e['stage']; $amount = $e['amount'];
            if ($stage === 'submit') {
                History::require($e['parent'] === $operation && $entry['at'] < History::instant($p['end']),'Submission has wrong parent or expired settlement');
                $available = array_sum($balances)-$committed;
                History::require($amount <= $available,'Submission exceeds uncommitted debt');
                $applicable = $grants[$operation] ?? [];
                $active = array_filter($applicable,static fn($g)=>$entry['at'] >= History::instant($g['start']) && $entry['at'] < History::instant($g['end']));
                if ($applicable) {
                    $starts = array_map(static fn($g)=>History::instant($g['start']),$applicable);
                    History::require($entry['at'] < min($starts) || count($active) === 1,'Submission lacks an active recorded grant');
                }
                foreach ($grants[$operation] ?? [] as $grant) if ($entry['at'] >= History::instant($grant['start']) && $entry['at'] < History::instant($grant['end'])) {
                    if (is_array($grant['surrender']) && is_array($grant['surrender']['exercise'])) History::require($entry['at'] < History::instant($grant['surrender']['exercise']['at']),'Submission after surrender');
                    if (($grant['afterRejection'] ?? null) === 'close') foreach ($grant['rejections'] ?? [] as $rejection) if ($rejection['operation'] === $operation) History::require($entry['at'] < History::instant($rejection['at']),'Submission after rejection closed the right');
                    History::require($grant['partial'] || $amount === $available,'Full-only submission is not the whole eligible debt');
                    History::require($amount >= $grant['minimum'] && ($amount-$grant['minimum']) % $grant['increment'] === 0,'Submission violates grant amount grid');
                }
                $committed += $amount;
            } else {
                $parent = $events[$e['parent']] ?? null;
                $expected = ['post'=>'submit','recognize'=>'post','restore'=>'recognize'][$stage];
                History::require($parent !== null && $parent['stage'] === $expected,'Settlement parent must precede its child');
                $delay = $p[['post'=>'postingSeconds','recognize'=>'recognitionSeconds','restore'=>'restoreSeconds'][$stage]];
                $earliest = (new \DateTimeImmutable($parent['at']))->modify('+'.$delay.' seconds');
                History::require(new \DateTimeImmutable($e['at']) >= $earliest,'Stage precedes contractual delay');
                $eligible = $parent['amount'];
                if ($stage === 'restore') {
                    $eligible = 0;
                    $restoring = array_column($p['priority'],'restores','component');
                    foreach ($parent['allocation'] as $a) if ($restoring[$a['component']]) $eligible += $a['amount'];
                }
                $used = $children[$e['parent']] ?? 0;
                History::require($amount+$used <= $eligible && ($p['splitStages'] || $amount === $eligible),'Stage exceeds or improperly splits parent portion');
                $children[$e['parent']] = $used+$amount;
            }
            if ($stage === 'recognize') {
                $left = $amount; $expected = [];
                foreach ($p['priority'] as $component) {
                    $id = $component['component']; $take = min($left,$balances[$id]);
                    if ($take > 0) $expected[] = ['component'=>$id,'amount'=>$take];
                    $balances[$id] -= $take; $left -= $take;
                }
                History::require($left === 0 && array_column($e['allocation'],'amount','component') == array_column($expected,'amount','component') && count($e['allocation']) === count($expected),'Recognition does not follow remaining-component waterfall');
                $committed -= $amount;
            } else History::require($e['allocation'] === [],'Only recognition may allocate principal');
            $events[$e['event']] = $e;
        }
        foreach ($balances as $id=>$value) History::require($value === $resources[$id]['value'],'Recorded settlement does not reconcile');
        foreach ($grants[$operation] ?? [] as $grant) {
            $submissions = array_filter($p['events'],static fn($e)=>$e['stage'] === 'submit' && History::instant($e['at']) >= History::instant($grant['start']) && History::instant($e['at']) < History::instant($grant['end']));
            History::require($grant['repeat'] || count($submissions) <= 1,'Nonrepeatable grant has repeated submissions');
            $selected = []; $stage = $grant['kind'] === 'grant' ? 'submit' : $grant['countOn'];
            foreach ($p['events'] as $event) if ($event['stage'] === $stage && History::instant($event['at']) >= History::instant($grant['start']) && History::instant($event['at']) < History::instant($grant['end'])) {
                $selected[] = ['event'=>$event['event'],'operation'=>$operation,'at'=>History::instant($event['at']),'gross'=>$event['amount']];
            }
            $uses = array_values(array_filter($grant['uses'],static fn($u)=>$u['operation'] === $operation)); foreach ($uses as &$use) $use['at'] = History::instant($use['at']); unset($use);
            History::require($uses == $selected,'Grant use history disagrees with settlement history');
        }
    }

    private static function counterHistory(array $counter, array $out, array $policies, array $claims, array $ops): void
    {
        $events = []; $failures = []; $exposed = [];
        $start = History::instant($counter['start']); $end = History::instant($counter['end']);
        $units = [];
        foreach ($counter['operations'] as $op) {
            $units[$ops[$op]['unit']] = true; $staged = false; $instructed = false;
            foreach ($policies as $p) {
                if ($p['kind'] === 'settle' && $claims[$p['claim']]['operation'] === $op) {
                    $staged = true;
                    foreach ($p['events'] as $event) if ($event['stage'] === $counter['countOn']) $events[] = ['event'=>$event['event'],'at'=>$event['at'],'gross'=>$event['amount'],'count'=>1];
                }
                if ($p['kind'] === 'instruction' && $claims[$p['claim']]['operation'] === $op) {
                    $instructed = true;
                    if (History::instant($p['start']) < $end && History::instant($p['end']) > $start) {
                        $exposed[$op.':initial'] = [$op,'initial'];
                        if ($p['retries']) $exposed[$op.':retry'] = [$op,'retry'];
                        if ($p['onEdit'] === 'collect') $exposed[$op.':edit'] = [$op,'edit'];
                    }
                    foreach ($p['failures'] as $i=>$event) $failures[] = ['operation'=>$op,'at'=>$event['at'],'requested'=>$event['amount'],'trigger'=>$i === 0 ? 'initial' : 'retry'];
                    foreach ($p['editAttempts'] ?? [] as $event) {
                        if ($event['outcome'] === 'failed') $failures[] = ['operation'=>$op,'at'=>$event['at'],'requested'=>$event['requested'],'trigger'=>'edit'];
                        else $events[] = ['event'=>$p['id'].'-edit-'.$event['version'],'at'=>$event['at'],'gross'=>$event['requested'],'count'=>1];
                    }
                    $next = (new \DateTimeImmutable($p['first']))->modify('+'.(count($p['failures'])*$p['retrySeconds']).' seconds');
                    $nextAt = $next->format('Y-m-d\TH:i:s.u\Z');
                    if (count($p['failures']) <= $p['retries'] && $nextAt <= History::instant($out['householdDate']) && $nextAt < History::instant($p['end'])) {
                        $editPaid = array_filter($p['editAttempts'] ?? [],static fn($e)=>$e['outcome'] === 'collected' && History::instant($e['at']) <= $nextAt);
                        if (!$editPaid) {
                            History::require($ops[$op]['status'] === 'complete','Due instruction lacks a complete success/failure history');
                            $events[] = ['event'=>$p['id'].'-scheduled-'.(count($p['failures'])+1),'at'=>$nextAt,'gross'=>$ops[$op]['amount'],'count'=>1];
                        }
                    }
                }
                if (in_array($p['kind'],['grant','permission'],true) && in_array($op,$p['operations'],true)) {
                    if (isset($p['afterRejection']) && History::instant($p['start']) < $end && History::instant($p['end']) > $start) $exposed[$op.':exercise'] = [$op,'exercise'];
                    foreach ($p['rejections'] ?? [] as $event) if ($event['operation'] === $op) $failures[] = $event+['trigger'=>'exercise'];
                }
            }
            if (!$staged && !$instructed) {
                History::require($counter['countOn'] === 'submit','Later-stage counter requires settlement history');
                $found = false;
                foreach ($policies as $p) if (in_array($p['kind'],['grant','permission'],true) && in_array($op,$p['operations'],true)) {
                    $found = true;
                    foreach ($p['uses'] as $use) if ($use['operation'] === $op) $events[] = $use+['count'=>1];
                }
                History::require($found,'Counter requires recorded member authority and use history');
            }
        }
        History::require(count($units) === 1,'Counter members use different units');
        $rule = $counter['onRejection'] ?? null; $effects = [];
        if ($rule !== null && array_is_list($rule)) {
            foreach ($rule as $effect) {
                $op = $effect['operation']; $trigger = $effect['trigger'] ?? '*';
                History::require(in_array($op,$counter['operations'],true) && !isset($effects[$op][$trigger]) && !isset($effects[$op]['*']) && ($trigger !== '*' || !isset($effects[$op])),'Overlapping rejection counter rules');
                if ($trigger !== '*') History::require(isset($exposed[$op.':'.$trigger]),'Unsupported rejection trigger');
                $effects[$op][$trigger] = $effect;
            }
        } elseif ($rule !== null) foreach ($counter['operations'] as $op) $effects[$op]['*'] = $rule;
        foreach ($exposed as [$op,$trigger]) History::require(isset($effects[$op][$trigger]) || isset($effects[$op]['*']),'Counter lacks rejection-consumption evidence');
        foreach ($failures as $failure) {
            $at = History::instant($failure['at']); if ($at < $start || $at >= $end) continue;
            $effect = $effects[$failure['operation']][$failure['trigger']] ?? $effects[$failure['operation']]['*'] ?? null;
            History::require($effect !== null,'Uncovered rejected request');
            $events[] = ['at'=>$at,'count'=>$effect['use'] ? 1 : 0,'gross'=>$effect['gross'] ? $failure['requested'] : 0];
        }
        $events = array_values(array_filter($events,static fn($e)=>History::instant($e['at']) >= $start && History::instant($e['at']) < $end));
        usort($events,static fn($a,$b)=>History::instant($a['at']) <=> History::instant($b['at']));
        $zone = new \DateTimeZone($out['zone']);
        $civil = static fn($at)=>intdiv((int)(new \DateTimeImmutable((new \DateTimeImmutable($at))->setTimezone($zone)->format('Y-m-d').'T00:00:00Z'))->format('U'),86400);
        $rolling = $counter['window'] === 'rolling';
        History::require($rolling ? $counter['seconds'] > 0 : $counter['seconds'] === 0,'Counter window duration mismatch');
        foreach (['uses'=>'maxUses','gross'=>'maxGross'] as $dimension=>$maximumField) {
            $maximum = $counter[$maximumField]; $rule = $counter['carry'][$dimension];
            History::require($rule === 'expire' || (!$rolling && $rule['cap'] <= $maximum),'Invalid carry for counter');
            $day = $civil($start); $fresh = $maximum; $lots = [];
            foreach ($events as $event) {
                $need = $event[$dimension === 'uses' ? 'count' : 'gross']; $at = History::instant($event['at']);
                if ($rolling) {
                    $threshold = (new \DateTimeImmutable($at))->modify('-'.$counter['seconds'].' seconds')->format('Y-m-d\TH:i:s.u\Z');
                    $lots = array_values(array_filter($lots,static fn($lot)=>$lot[0] > $threshold));
                    $lots[] = [$at,$need];
                    History::require(array_sum(array_column($lots,1)) <= $maximum,'Recorded rolling '.$dimension.' exceeds allowance');
                    continue;
                }
                $current = $civil($at);
                if ($rule === 'expire') { if ($current !== $day) { $day = $current; $fresh = $maximum; } }
                else {
                    if ($current-$day > $rule['days']) { $day = $current-$rule['days']; $fresh = $maximum; }
                    while ($day < $current) {
                        if ($fresh > 0) $lots[] = [$day+$rule['days'],min($fresh,$rule['cap'])];
                        ++$day; $fresh = $maximum;
                    }
                    $lots = array_values(array_filter($lots,static fn($lot)=>$lot[0] >= $current));
                    if ($rule['order'] === 'freshFirst') { $take = min($need,$fresh); $need -= $take; $fresh -= $take; }
                    foreach ($lots as &$lot) { $take = min($need,$lot[1]); $need -= $take; $lot[1] -= $take; }
                    unset($lot);
                }
                $fresh -= $need;
                History::require($fresh >= 0,'Recorded civil-day '.$dimension.' exceeds allowance');
            }
        }
    }

}
