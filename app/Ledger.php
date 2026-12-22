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
        if (!$key && !$r->is('api/v1/expectations','api/v1/terms','api/v1/observations','api/v1/positions','api/v1/arrangements') && !($r->is('api/v1/history') && $r->isMethod('POST'))) return $next($r);
        $this->check(\Illuminate\Support\Str::isUuid($key));
        $this->check(($r->isMethod('POST') && $r->is('api/v1/accounts','api/v1/transactions','api/v1/bills','api/v1/expectations','api/v1/terms','api/v1/observations','api/v1/positions','api/v1/arrangements','api/v1/history')) || (($r->isMethod('PUT') || $r->isMethod('DELETE')) && $r->is('api/v1/bills/*','api/v1/transactions/*')));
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
            $before=$this->capture($r);
            $this->check($before['revision']===$r->header('If-Match'),'Records changed',409);
            if ($r->is('api/v1/arrangements')) $r->attributes->set('ledgerBefore',$before);
            if ($r->isMethod('POST') && $r->is('api/v1/transactions') && $r->input('transactions.0.type') === 'reconciliation') {
                $this->resolveReconciliation($r);
            }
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
            $after=$this->capture($r);
            // A correction must not silently reactivate an earlier decision
            // if the old values are later restored. Keep its original pin.
            foreach (['income_matches','income_distinct','allocations'] as $list) {
                $lost = array_diff(array_column($before[$list], 'id'), array_column($after[$list], 'id'));
                if ($lost) DB::table('ledger_terms')->where('household',$h)->whereIn('id',$lost)->delete();
            }
            $rev=$after['revision'];
            DB::table('ledger_receipts')->insert($scope+['fingerprint'=>$hash,'revision'=>$rev]);
            return response()->json(['revision'=>$rev]);
        });
    }

    // A single asset ID determines direction. Resolve the other side under
    // the same group lock and receipt transaction as the native controller.
    private function resolveReconciliation(Request $r): void
    {
        $this->check($r->isJson() && !$r->query->has('transactions'));
        $r->validate([
            'transactions'=>'required|array|size:1',
            'transactions.0'=>'required|array:type,amount,date,currency_code,description,source_id,destination_id',
            'transactions.0.source_id'=>'sometimes|integer|min:1',
            'transactions.0.destination_id'=>'sometimes|integer|min:1',
        ]);
        $tx=$r->json('transactions.0');
        $this->check(isset($tx['source_id']) !== isset($tx['destination_id']));
        $group=$r->user()->userGroup;
        $asset=$group->accounts()->find($tx['source_id'] ?? $tx['destination_id']);
        $this->check($asset && $asset->accountType->type==='Asset account');
        $repo=app(\FireflyIII\Repositories\Account\AccountRepositoryInterface::class);
        $repo->setUser($r->user());
        $other=$repo->getReconciliation($asset);
        $this->check($other->accountType->type==='Reconciliation account' && $group->accounts()->whereKey($other->id)->exists());
        $tx[isset($tx['source_id']) ? 'destination_id' : 'source_id']=(string)$other->id;
        $r->merge(['transactions'=>[$tx]]);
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

    public function arrangements(Request $r)
    {
        // Use the receipt's original JSON, not trimmed strings or merged query parameters.
        $terms=json_decode($r->getContent());
        $this->check($terms instanceof \stdClass);
        $this->validateArrangements($terms,$r->attributes->get('ledgerBefore'));
        DB::table('household_arrangements')->updateOrInsert(
            ['household'=>$r->user()->user_group_id],
            ['terms'=>json_encode($terms,JSON_THROW_ON_ERROR)]
        );
        return response()->json(['ok'=>true]);
    }

    // A trailing ? on a field permits omission; a leading ? on a type permits null.
    // Do not fill defaults: the captured terms must retain the submitted shape.
    private const ARRANGEMENT_FIELDS = [
        'Arrangements' => [
            'reserve'=>'nonnegative', 'timezone'=>'zone', 'creditors'=>'Creditor[]', 'routes'=>'Route[]',
            'funding_links'=>'FundingLink[]', 'bills'=>'Bill[]', 'spending'=>'Flow[]', 'income'=>'Flow[]',
            'reconciliations'=>'Reconciliation[]', 'evidence'=>'Evidence[]',
        ],
        'Reconciliation' => [
            'transaction_id'=>'id', 'confirmation_id'=>'id',
        ],
        'Evidence' => [
            'transaction_id'=>'id', 'item_id'=>'?string', 'binding'=>'?string',
        ],
        'AmountBounds' => [
            'min_cents?'=>'?nonnegative', 'max_cents?'=>'?nonnegative', 'increment_cents?'=>'?positive',
        ],
        'DateWindow' => [
            'earliest?'=>'?date', 'latest?'=>'?date',
        ],
        'PaymentConstraint' => [
            'payment_id'=>'id', 'amount'=>'AmountBounds', 'window'=>'DateWindow',
        ],
        'ExactTotal' => [
            'payment_ids'=>'string[]', 'amount_cents?'=>'?nonnegative',
        ],
        'ChangePermission' => [
            'status?'=>'available|conditional|locked|unknown', 'cutoff?'=>'?date', 'charge_cents?'=>'?nonnegative',
        ],
        'Payment' => [
            'id'=>'id', 'date'=>'?date', 'amount_cents'=>'?nonnegative', 'status?'=>'remaining|completed',
        ],
        'CycleAnchor' => [
            'payment_id'=>'id', 'kind'=>'month_day|previous_month_end', 'day?'=>'?day',
        ],
        'CycleRecurrence' => [
            'frequency?'=>'=monthly', 'anchors'=>'CycleAnchor[]',
        ],
        'PaymentTerms' => [
            'cycle_month?'=>'?month', 'recurrence?'=>'?CycleRecurrence',
            'future_eligibility?'=>'confirmed|conditional|unknown', 'mode?'=>'fixed|adjustable_split',
            'current_schedule'=>'Payment[]', 'constraints?'=>'PaymentConstraint[]', 'total?'=>'?ExactTotal',
            'change?'=>'ChangePermission', 'coupling?'=>'independent|unknown|unsupported',
            'source_statement?'=>'string',
        ],
        'Flow' => [
            'discovery_id?'=>'?discovery', 'id'=>'id', 'name'=>'string', 'amount_cents'=>'?nonnegative',
            'date'=>'?date', 'recurrence'=>'once|weekly|biweekly|monthly', 'account_id'=>'?account',
            'monthly_anchor_day?'=>'?day', 'native'=>'?positive',
        ],
        'LateCharge' => [
            'kind'=>'flat|percentage', 'amount_cents?'=>'?nonnegative', 'rate_bps?'=>'?bps',
            'base?'=>'original_amount|explicit', 'base_cents?'=>'?nonnegative', 'trigger'=>'after_due|after_grace',
            'rounding'=>'ceil|half_up', 'frequency?'=>'=once',
            'incurred?'=>'not_incurred|outstanding|included|paid',
        ],
        'Creditor' => [
            'id'=>'id', 'name'=>'id', 'aliases?'=>'string[]',
        ],
        'BillPayment' => [
            'id'=>'id', 'occurrence_date'=>'date', 'settled_on'=>'date', 'amount_cents'=>'positive',
        ],
        'Bill' => [
            'discovery_id?'=>'?discovery', 'creditor_id?'=>'?id', 'payments?'=>'BillPayment[]',
            'cutoff_date?'=>'?date', 'prevent_harm_cents?'=>'?positive', 'grace_through?'=>'?date',
            'settled_on?'=>'?date', 'payment_terms?'=>'?PaymentTerms', 'late_charge?'=>'?LateCharge',
            'consequence?'=>'string', 'consequence_source?'=>'string', 'id'=>'id', 'name'=>'string',
            'amount_cents'=>'?nonnegative', 'due_date'=>'date', 'recurrence'=>'once|weekly|biweekly|monthly',
            'account_id'=>'?account', 'accepted_account_ids?'=>'?account[]', 'autopay'=>'bool', 'required'=>'bool',
            'late_fee_cents'=>'?nonnegative', 'monthly_anchor_day?'=>'?day', 'native'=>'?positive',
        ],
        'Route' => [
            'id'=>'id', 'name'=>'string', 'source_account_id'=>'?account', 'destination_account_id'=>'?account',
            'fee_cents'=>'?nonnegative', 'fee_bps'=>'?nonnegative', 'settlement_days'=>'?nonnegative',
            'limit_cents'=>'?nonnegative', 'enabled'=>'bool',
        ],
        'FundingLink' => [
            'id'=>'id', 'debt_id'=>'id', 'bill_id'=>'id', 'occurrence_date'=>'date',
            'amount_cents'=>'?nonnegative', 'settlement_date'=>'?date', 'state'=>'planned|confirmed|reconciled',
            'permission'=>'confirmed|conditional|unknown', 'prerequisite_payment_ids?'=>'string[]',
            'principal_included'=>'bool',
        ],
    ];

    private function term(mixed $value, string $type, array $accounts, string $path): void
    {
        if ($type[0]==='?') {
            if ($value===null) return;
            $type=substr($type,1);
        }
        if (str_ends_with($type,'[]')) {
            $this->check(is_array($value),"Invalid list at $path");
            foreach ($value as $i=>$item) $this->term($item,substr($type,0,-2),$accounts,"$path.$i");
            return;
        }
        if (isset(self::ARRANGEMENT_FIELDS[$type])) {
            $this->check($value instanceof \stdClass,"Invalid object at $path");
            $fields=(array)$value;
            foreach (self::ARRANGEMENT_FIELDS[$type] as $key=>$child) {
                $name=rtrim($key,'?');
                if (!array_key_exists($name,$fields)) {
                    $this->check($name!==$key,"Missing $path.$name");
                    continue;
                }
                $this->term($fields[$name],$child,$accounts,"$path.$name");
                unset($fields[$name]);
            }
            $this->check(!$fields,"Unexpected field at $path");
            return;
        }
        $valid=match ($type) {
            'string'=>is_string($value),
            'id'=>is_string($value) && preg_match('/\S/u',$value),
            'discovery'=>is_string($value) && preg_match('/^.{0,128}$/usD',$value),
            'bool'=>is_bool($value),
            'account'=>is_int($value) && $value>0 && isset($accounts[$value]),
            'positive'=>is_int($value) && $value>0,
            'nonnegative'=>is_int($value) && $value>=0,
            'day'=>is_int($value) && $value>=1 && $value<=31,
            'bps'=>is_int($value) && $value>=0 && $value<=10000,
            'zone'=>is_string($value) && in_array($value,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true),
            'month'=>is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$value),
            'date'=>is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$parts)
                && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]),
            default=>$type[0]==='=' ? $value===substr($type,1) : in_array($value,explode('|',$type),true),
        };
        $this->check($valid,"Invalid $path");
    }

    private function uniqueTerms(array $rows, string $key='id'): array
    {
        $indexed=array_column($rows,null,$key);
        $this->check(count($indexed)===count($rows),"Duplicate $key");
        return $indexed;
    }

    private function validateArrangements(\stdClass $terms, array $ledger): void
    {
        $this->term($terms,'Arrangements',array_column($ledger['accounts'],null,'id'),'arrangements');
        $creditors=$this->uniqueTerms($terms->creditors);
        $this->uniqueTerms($terms->routes);
        $this->uniqueTerms($terms->funding_links);
        foreach (['bills'=>'bills','spending'=>'limits','income'=>'income'] as $list=>$resource) {
            $this->uniqueTerms($terms->$list);
            $rows=$ledger[$resource];
            $native=array_column(is_array($rows) ? $rows : $rows->all(),null,'id');
            $used=[];
            foreach ($terms->$list as $row) {
                $id=$row->native;
                if ($id===null) {
                    $this->check($row->account_id===null || !$row->amount_cents || ($list!=='bills' && $row->date===null),"Missing native $list reference");
                    continue;
                }
                $this->check(isset($native[$id]) && !isset($used[$id]),"Invalid native $list reference");
                $used[$id]=true;
                $account=$list==='income' ? $native[$id]->account_id : $native[$id]['account'];
                $this->check($account===null || $account===$row->account_id,"Mismatched $list account");
            }
        }
        $receipts=[];
        foreach ($terms->bills as $bill) {
            $this->check(!isset($bill->creditor_id) || isset($creditors[$bill->creditor_id]),'Unknown creditor');
            foreach ($bill->payments ?? [] as $payment) {
                $this->check(!isset($receipts[$payment->id]),'Duplicate payment');
                $receipts[$payment->id]=true;
            }
            $plan=$bill->payment_terms ?? null;
            if (!$plan) continue;
            $schedule=$this->uniqueTerms($plan->current_schedule);
            $refs=array_merge(array_column($plan->constraints ?? [],'payment_id'),
                array_column($plan->recurrence->anchors ?? [],'payment_id'),$plan->total->payment_ids ?? []);
            foreach ($refs as $id) $this->check(isset($schedule[$id]),'Unknown scheduled payment');
        }
        $bills=array_column($terms->bills,null,'id');
        foreach ($terms->funding_links as $link) {
            $this->check(isset($bills[$link->bill_id]),'Unknown funding bill');
            $matches=array_filter($ledger['positions'],static fn($p)=>($p->contract->debt->id ?? null)===$link->debt_id);
            $this->check(count($matches)===1,'Unknown or ambiguous funding debt');
            $position=reset($matches);
            $payments=array_column($position->contract->debt->payment_terms->current_schedule ?? [],'id');
            foreach ($link->prerequisite_payment_ids ?? [] as $id) {
                $this->check(in_array($id,$payments,true),'Unknown prerequisite');
            }
        }
        $links=$this->uniqueTerms($terms->reconciliations,'transaction_id');
        $this->uniqueTerms($terms->reconciliations,'confirmation_id');
        foreach ($links as $link) {
            if (str_starts_with($link->confirmation_id,'bill:')) {
                $this->check(isset($receipts[substr($link->confirmation_id,5)]),'Unknown bill payment');
            }
        }
        foreach ($this->uniqueTerms($terms->evidence,'transaction_id') as $id=>$row) {
            $this->check(isset($links[$id]),'Evidence without reconciliation');
        }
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
        $terms=DB::table('household_arrangements')->where('household',$household)->value('terms');
        $data['arrangements']=$terms===null ? null : json_decode($terms,false,512,JSON_THROW_ON_ERROR);
        $data['review_incomplete'] = false;
        $data['income_review'] = Terms::depositReview($data, $data['review_incomplete']);
        // A prior question about an observed deposit is not current evidence
        // once its candidate was resolved or the expectation changed.
        $open = array_column($data['income_review'], 'journal');
        foreach ($data['observations'] as $i=>$row) {
            if ($row['journal'] && isset($row['possible_income']) && !in_array($row['journal'], $open, true)) {
                $data['observations'][$i]['status'] = 'posted';
                $data['observations'][$i]['possible_income'] = [];
                $data['observations'][$i]['question'] = null;
            }
        }
        $data+=$this->settlements($data);
        $revision=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        $data['revision']=$revision;
        DB::table('ledger_pins')->insertOrIgnore(compact('household','revision')+['body'=>json_encode($data)]);
        return $data;
    }

    private function settlements(array &$data): array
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
        // A native bill reference establishes the occurrence only when the
        // agreement itself has exactly one date and all linked amounts fit.
        $pending = $totals = $single = $candidates = [];
        foreach ($data['journals'] as $j) {
            if ($j['type'] !== 'Withdrawal' || isset($linked[$j['id']])) continue;
            $legs = array_column($j['legs'], 'cents', 'account');
            if ($j['currency'] !== 'USD' || count($legs) !== 2 || min($legs) >= 0 || array_sum($legs) !== 0) {
                $data['review_incomplete'] = true;
                continue;
            }
            $amount = -min($legs);
            $source = array_search(-$amount, $legs, true);
            $pending[] = [$j, $amount, $source];
            if ($id = $j['bill']) {
                $totals[$id] = ($totals[$id] ?? 0) + $amount;
                $b = $bills[$id] ?? null;
                if (!$b || !$b['active'] || $b['currency'] !== $j['currency'] || $source !== $b['account']) {
                    $single[$id] = false;
                } elseif (!isset($single[$id])) {
                    $dates = Terms::dates($b['date'], $b['end'], $b['repeat'], $b['skip'],
                        $b['date'], '9999-12-31', $data['review_incomplete']);
                    $single[$id] = $dates->valid();
                    $dates->next();
                    if ($dates->valid()) $single[$id] = false;
                }
            }
        }
        foreach ($totals as $id=>$total) {
            if (!$single[$id]) continue;
            $day = $bills[$id]['date'];
            $due = $remaining[$id][$day] ?? $bills[$id]['max'];
            if ($total <= $due) $remaining[$id][$day] = $due - $total;
            else $single[$id] = false;
        }
        $budget = 20000;
        foreach ($pending as [$j, $amount, $source]) {
            $id = $j['bill'];
            if ($id && $single[$id]) continue;
            if ($id) $review[] = ['journal'=>$j['id'], 'bill'=>$id, 'date'=>$j['date'], 'cents'=>$amount];
            $posted = \Carbon\CarbonImmutable::parse($j['date'], 'UTC');
            foreach ($bills as $b) {
                if (--$budget < 0) {
                    $data['review_incomplete'] = true;
                    break 2;
                }
                if (!$b['active'] || $b['currency'] !== $j['currency'] || ($id && $id !== $b['id'])) continue;
                $related = $id || Terms::similar(Terms::label($j['name']), Terms::label($b['name']));
                if (!$related && ($source !== $b['account'] || $amount !== $b['max'])) continue;
                $from = $posted->subDays(90)->toDateString();
                $through = $posted->addDays(90)->toDateString();
                if ($b['date'] < $from || !$b['end'] || $b['end'] > $through) $data['review_incomplete'] = true;
                foreach (Terms::dates($b['date'], $b['end'], $b['repeat'], $b['skip'], $from, $through,
                    $data['review_incomplete']) as $day) {
                    if (--$budget < 0) {
                        $data['review_incomplete'] = true;
                        break 3;
                    }
                    $due = $remaining[$b['id']][$day] ?? $b['max'];
                    if ($due <= 0) continue;
                    $candidates[] = ['journal'=>$j['id'], 'bill'=>$b['id'], 'date'=>$day, 'cents'=>min($amount, $due)];
                }
            }
        }
        return ['bill_remaining'=>(object)$remaining,'bill_review'=>$review,'bill_candidates'=>$candidates];
    }
}
