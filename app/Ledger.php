<?php
namespace FireflyIII;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use FireflyIII\Repositories\Budget\BudgetRepositoryInterface;
use FireflyIII\Repositories\Budget\BudgetLimitRepositoryInterface;
use Carbon\Carbon;

final class Ledger
{
    private function check($ok, $why='Invalid ledger request', $status=422): void
    {
        if (!$ok) throw ValidationException::withMessages(['ledger'=>[$why]])->status($status);
    }

    // Opt in on ordinary resource writes. The native controller, including
    // its validation and event handling, runs inside the receipt transaction.
    public function handle(Request $r, $next)
    {
        $key=$r->header('Idempotency-Key');
        if (!$key && !$r->is('api/v1/expectations','api/v1/terms','api/v1/observations','api/v1/positions') && !($r->is('api/v1/history') && $r->isMethod('POST'))) return $next($r);
        $this->check(\Illuminate\Support\Str::isUuid($key));
        $this->check(($r->isMethod('POST') && $r->is('api/v1/accounts','api/v1/transactions','api/v1/bills','api/v1/expectations','api/v1/terms','api/v1/observations','api/v1/positions','api/v1/history')) || (($r->isMethod('PUT') || $r->isMethod('DELETE')) && $r->is('api/v1/bills/*','api/v1/transactions/*')));
        return DB::transaction(function () use ($r,$next,$key) {
            $h=$r->user()->user_group_id;
            DB::table('user_groups')->where('id',$h)->lockForUpdate()->first();
            $scope=['household'=>$h,'request_id'=>$key];
            $hash=hash('sha256',json_encode([$r->method(),$r->getRequestUri(),$r->getContent(),$r->header('If-Match')]));
            $receipt=DB::table('ledger_receipts')->where($scope)->first();
            if ($receipt) {
                $this->check($receipt->fingerprint===$hash,'Different retry',409);
                return response()->json(['revision'=>$receipt->revision]);
            }
            $this->check($this->capture($r)['revision']===$r->header('If-Match'),'Records changed',409);
            $res=$next($r);
            $this->check($res->isSuccessful(),'Save refused');
            if ($r->is('api/v1/accounts') && $r->boolean('reconcile_opening')) {
                $account=$r->user()->userGroup->accounts()->findOrFail(json_decode($res->getContent())->data->id);
                $accounts=app(\FireflyIII\Repositories\Account\AccountRepositoryInterface::class);
                $journals=app(\FireflyIII\Repositories\Journal\JournalRepositoryInterface::class);
                foreach ([$accounts,$journals] as $repo) $repo->setUser($r->user());
                $opening=$accounts->getOpeningBalance($account);
                $this->check($opening !== null);
                $journals->reconcileById($opening->id);
                $this->check($opening->transactions()->where('reconciled',true)->count()===2);
            }
            if (!$r->isMethod('DELETE') && $r->is('api/v1/bills','api/v1/bills/*')) {
                $r->validate(['free_alternative'=>'nullable|date_format:Y-m-d|after:date','partial'=>'boolean','consequence'=>'nullable|string|max:500']);
                $id=json_decode($res->getContent())->data->id;
                $r->user()->userGroup->bills()->findOrFail($id);
                DB::table('bill_sources')->updateOrInsert(['bill_id'=>$id],['account_id'=>$this->source($r),'free_alternative'=>$r->input('free_alternative'),'consequence'=>$r->input('consequence'),'partial'=>$r->boolean('partial')]);
            }
            $rev=$this->capture($r)['revision'];
            DB::table('ledger_receipts')->insert($scope+['fingerprint'=>$hash,'revision'=>$rev]);
            return response()->json(['revision'=>$rev]);
        });
    }

    private function source(Request $r): int
    {
        $r->validate(['account_id'=>'required|integer']);
        $a=$r->user()->userGroup->accounts()->findOrFail($r->input('account_id'));
        $this->check($a->accountType->type==='Asset account');
        return $a->id;
    }

    // A reported closing position is not a transaction. Preserve the basis and
    // separately stated payment obligations even when the amount is unknown.
    public function position(Request $r)
    {
        $v=$r->validate([
            'account'=>'required|integer', 'date'=>'nullable|date_format:Y-m-d',
            'cents'=>'nullable|integer|required_with:date', 'confirmed'=>'required|boolean',
            'source'=>'required|in:manual,plaid', 'reference'=>'required|string|max:255',
            'payer'=>'nullable|integer', 'payments'=>'present|array',
            'payments.*.date'=>'required|date_format:Y-m-d', 'payments.*.cents'=>'required|integer|min:1',
            'payments.*.reference'=>'required|string|distinct', 'contract'=>'nullable|array',
        ]);
        $g=$r->user()->userGroup;
        $account=$g->accounts()->findOrFail($v['account']);
        $this->check(in_array($account->accountType->type,['Asset account','Loan','Debt','Mortgage'],true));
        $this->check(isset($v['date'])===isset($v['cents']) && (!$v['confirmed'] || isset($v['date'])));
        if ($v['payments'] || isset($v['payer'])) {
            $this->check(isset($v['payer']) && $v['payer']!==$account->id);
            $payer=$g->accounts()->findOrFail($v['payer']);
            $this->check($payer->accountType->type==='Asset account' && $payer->accountMeta->firstWhere('name','account_role')?->data!=='ccAsset');
        }
        DB::table('account_positions')->updateOrInsert(['account'=>$account->id],['details'=>json_encode($v,JSON_THROW_ON_ERROR)]);
        return response()->json(['ok'=>true]);
    }

    public function expect(Request $r)
    {
        $data=$r->validate(['name'=>'required|string|max:100','date'=>'required|date_format:Y-m-d','cents'=>'required|integer|min:1|max:99999999999','repeat'=>'in:once,weekly,biweekly,monthly','end'=>'nullable|date_format:Y-m-d|after_or_equal:date','kind'=>'required|in:income,spending','id'=>'nullable|integer']);
        $account=$this->source($r);
        if ($data['kind']==='income') {
            $row=['repeat'=>$data['repeat']??'once','end_date'=>$data['end']??null,'name'=>$data['name'],'due'=>$data['date'],'cents'=>$data['cents'],'account_id'=>$account];
            $q=DB::table('expected_deposits');
            if (isset($data['id'])) $this->check($q->where('account_id',$account)->where('id',$data['id'])->update($row)===1);
            else $q->insert($row);
        } else {
            $budgets=app(BudgetRepositoryInterface::class);
            $limits=app(BudgetLimitRepositoryInterface::class);
            foreach ([$budgets,$limits] as $repo) $repo->setUser($r->user());
            $this->check(!$r->user()->userGroup->budgets()->where('name',$data['name'])->exists());
            $budget=$budgets->store(['name'=>$data['name']]);
            $day=Carbon::parse($data['date']);
            $limit=$limits->store(['budget_id'=>$budget->id,'currency_code'=>'USD','amount'=>bcdiv($data['cents'],'100',2),'start_date'=>$day,'end_date'=>Carbon::parse($data['end']??$data['date'])->endOfDay()]);
            DB::table('limit_sources')->insert(['limit_id'=>$limit->id,'account_id'=>$account]);
        }
        return response()->json(['ok'=>true]);
    }

    public function read(Request $r)
    {
        return DB::transaction(function () use ($r) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            if ($r->filled('revision')) {
                $body=DB::table('ledger_pins')->where(['household'=>$r->user()->user_group_id,'revision'=>$r->query('revision')])->value('body');
                $this->check($body,'Unknown revision',404);
                return response()->json(json_decode($body));
            }
            return response()->json($this->capture($r));
        });
    }

    private function capture(Request $r): array
    {
        $g=$r->user()->userGroup;
        $accounts=$journals=$limits=$bills=[];
        foreach ($g->accounts()->orderBy('id')->get() as $a) {
            $entry=['id'=>$a->id,'name'=>$a->name,'type'=>$a->accountType->type,'role'=>$a->accountMeta->firstWhere('name','account_role')?->data];
            if ($entry['role'] === 'ccAsset') {
                $date = $a->accountMeta->firstWhere('name','cc_monthly_payment_date')?->data;
                $entry['credit_card_type'] = $a->accountMeta->firstWhere('name','cc_type')?->data;
                $entry['monthly_payment_date'] = $date ? substr($date, 0, 10) : null;
            }
            $accounts[]=$entry;
        }
        foreach ($g->transactionJournals()->orderBy('id')->get() as $j) {
            $legs=[];
            foreach ($j->transactions()->orderBy('id')->get() as $t) $legs[]=['account'=>$t->account_id,'cents'=>(int)bcmul($t->amount,'100',0)];
            $journals[]=['id'=>$j->id,'group'=>$j->transaction_group_id,'type'=>$j->transactionType->type,'date'=>$j->date->toDateString(),'name'=>$j->description,'currency'=>$j->transactionCurrency->code,'legs'=>$legs,'reconciled'=>$j->transactions->every(fn($t)=>$t->reconciled),'budgets'=>$j->budgets->modelKeys(),'bill'=>$j->bill_id];
        }
        foreach ($g->budgets()->orderBy('id')->get() as $b) {
            foreach ($b->budgetlimits()->orderBy('id')->get() as $l) {
                $limits[]=['id'=>$l->id,'budget'=>$b->id,'name'=>$b->name,'start'=>$l->start_date->toDateString(),'end'=>$l->end_date->toDateString(),'cents'=>(int)bcmul($l->amount,'100',0),'currency'=>$l->transactionCurrency->code,'account'=>DB::table('limit_sources')->where('limit_id',$l->id)->value('account_id')];
            }
        }
        foreach ($g->bills()->orderBy('id')->get() as $b) {
            $source=DB::table('bill_sources')->where('bill_id',$b->id)->first();
            $bills[]=['id'=>$b->id,'name'=>$b->name,'date'=>$b->date->toDateString(),'end'=>$b->end_date?->toDateString(),'active'=>(bool)$b->active,'repeat'=>$b->repeat_freq,'currency'=>$b->transactionCurrency->code,'min'=>(int)bcmul($b->amount_min,'100',0),'max'=>(int)bcmul($b->amount_max,'100',0),'account'=>$source?->account_id,'skip'=>(int)$b->skip,'partial'=>(bool)$source?->partial,'consequence'=>$source?->consequence,'free'=>$source?->free_alternative];
        }
        $income=DB::table('expected_deposits')->whereIn('account_id',array_column($accounts,'id'))->orderBy('id')->get(['id','name','account_id','due','cents','repeat','end_date as end']);
        $household=$g->id;
        // Reconciliations are per account. Capture each closing anchor so
        // earlier evaluation dates never depend on a future reconciliation.
        $positions=[];
        $reconciliations=[];
        $byDate=$journals;
        usort($byDate,static fn($a,$b)=>[$a['date'],$a['id']] <=> [$b['date'],$b['id']]);
        $closing=[];
        foreach ($byDate as $entry) {
            foreach ($entry['legs'] as $leg) {
                $account=$leg['account'];
                $positions[$account]=($positions[$account]??0)+$leg['cents'];
                $key=$account.':'.$entry['date'];
                if ($entry['reconciled'] || isset($closing[$key])) {
                    $closing[$key]=['account'=>$account,'date'=>$entry['date'],'cents'=>$positions[$account]];
                }
            }
        }
        $reconciliations=array_values($closing);
        $data=compact('reconciliations','household','accounts','journals','limits','bills','income');
        foreach ([Terms::class,Observations::class,NativeSchedules::class] as $extension) {
            $data+=$extension::snapshot($g);
        }
        // One current statement per card. Transfers after its closing day reduce
        // that statement, not later purchases. Recompute on edits and reversals.
        foreach ($data['statements'] as $i=>$statement) {
            $remaining = $statement['cents'];
            foreach ($journals as $j) {
                if ($remaining === null || $j['type'] !== 'Transfer' || $j['currency'] !== 'USD'
                    || $j['date'] <= $statement['date']) continue;
                foreach ($j['legs'] as $leg) {
                    if ($leg['account'] === $statement['account'] && $leg['cents'] > 0) {
                        $remaining = max(0, $remaining - $leg['cents']);
                    }
                }
            }
            $data['statements'][$i]['remaining'] = $remaining;
        }
        $data['positions']=DB::table('account_positions')->whereIn('account',array_column($accounts,'id'))
            ->orderBy('account')->pluck('details')->map(static fn($v)=>json_decode($v,false,512,JSON_THROW_ON_ERROR))->all();
        $data+=$this->settlements($data);
        $revision=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        $data['revision']=$revision;
        DB::table('ledger_pins')->insertOrIgnore(compact('household','revision')+['body'=>json_encode($data)]);
        return $data;
    }

    private function settlements(array $data): array
    {
        $bills=array_column($data['bills'],null,'id');
        $remaining=$linked=$review=[];
        foreach ($data['cycles'] as $c) {
            $remaining[$c['bill']][$c['date']]=$c['cancelled'] ? 0 : $c['cents'];
        }
        foreach ($data['allocations'] as $a) {
            $linked[$a['journal']]=true;
            $id=$a['bill'];
            $day=$a['date'];
            $remaining[$id][$day]=max(0,($remaining[$id][$day] ?? $bills[$id]['max'])-$a['cents']);
        }
        foreach ($data['journals'] as $j) {
            $id=$j['bill'];
            if (!$id || isset($linked[$j['id']]) || empty($bills[$id]['active']) || $j['type']!=='Withdrawal') continue;
            $b=$bills[$id];
            $day=$b['date'];
            // A native link names a bill, not a cycle. Only infer a unique occurrence.
            $anchor=\Carbon\CarbonImmutable::parse($day,'UTC');
            $step=1+$b['skip'];
            $next=match ($b['repeat']) {
                'weekly'=>$anchor->addWeeks($step),
                'monthly','quarterly','half-year','yearly'=>$anchor->addMonthsNoOverflow($step*['monthly'=>1,'quarterly'=>3,'half-year'=>6,'yearly'=>12][$b['repeat']]),
                default=>null,
            };
            $amount=-min(array_column($j['legs'],'cents'));
            $due=$remaining[$id][$day] ?? $b['max'];
            if (!$next || !$b['end'] || $b['end'] >= $next->toDateString() || $b['end'] < $day
                || $j['currency']!==$b['currency'] || $amount<=0 || $amount>$due) {
                $review[]=['journal'=>$j['id'],'bill'=>$id,'date'=>$j['date'],'cents'=>$amount];
                continue;
            }
            $remaining[$id][$day]=$due-$amount;
        }
        return ['bill_remaining'=>(object)$remaining,'bill_review'=>$review];
    }
}
