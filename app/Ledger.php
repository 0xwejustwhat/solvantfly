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
        if (!$key && !$r->is('api/v1/expectations','api/v1/payment-links','api/v1/terms','api/v1/observations','api/v1/positions','api/v1/arrangements','api/v1/status-context','api/v1/status-evidence','api/v1/financial-records') && !($r->is('api/v1/history') && $r->isMethod('POST'))) return $next($r);
        $this->check(\Illuminate\Support\Str::isUuid($key));
        $this->check(($r->isMethod('POST') && $r->is('api/v1/accounts','api/v1/transactions','api/v1/bills','api/v1/expectations','api/v1/payment-links','api/v1/terms','api/v1/observations','api/v1/positions','api/v1/arrangements','api/v1/status-context','api/v1/status-evidence','api/v1/financial-records','api/v1/history')) || (($r->isMethod('PUT') || $r->isMethod('DELETE')) && $r->is('api/v1/bills/*','api/v1/transactions/*')));
        return DB::transaction(function () use ($r,$next,$key) {
            $h=$r->user()->user_group_id;
            DB::table('user_groups')->where('id',$h)->lockForUpdate()->first();
            $scope=['household'=>$h,'request_id'=>$key];
            $fingerprint=[$r->method(),$r->getRequestUri(),$r->getContent(),$r->header('If-Match')];
            if ($r->hasHeader('Effective-At')) $fingerprint[]=$r->header('Effective-At');
            $hash=hash('sha256',json_encode($fingerprint));
            $receipt=DB::table('ledger_receipts')->where($scope)->first();
            if ($receipt) {
                $this->check($receipt->fingerprint===$hash,'Different retry',409);
                return response()->json(['revision'=>$receipt->revision]);
            }
            $before=$this->capture($r);
            $this->check($before['revision']===$r->header('If-Match'),'Records changed',409);
            \FireflyIII\Solvant\History::before($r, $before);
            if ($r->is('api/v1/arrangements','api/v1/payment-links','api/v1/status-evidence','api/v1/financial-records')) $r->attributes->set('ledgerBefore',$before);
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
            $after=$this->capture($r, true, $observations);
            \FireflyIII\Solvant\History::record($r, $after, $observations);
            $rev=$after['revision'];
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
            'min_cents?'=>'?nonnegative', 'max_cents?'=>'?nonnegative', 'increment_cents?'=>'?positive', 'step_base_cents?'=>'?nonnegative',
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
            'account_id'=>'?account', 'account_force?'=>'preferred|mandatory|unknown', 'accepted_account_ids?'=>'?account[]', 'autopay'=>'bool', 'required'=>'bool',
            'late_fee_cents'=>'?nonnegative', 'monthly_anchor_day?'=>'?day', 'native'=>'?positive',
        ],
        'Route' => [
            'id'=>'id', 'name'=>'string', 'source_account_id'=>'?account', 'destination_account_id'=>'?account',
            'fee_cents'=>'?nonnegative', 'fee_bps'=>'?bps', 'settlement_days'=>'?nonnegative',
            'limit_cents'=>'?nonnegative', 'enabled'=>'bool', 'day_basis?'=>'calendar|business|unknown',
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

    /** Positions contain opaque contract JSON. Only interpret the known plan grammar. */
    public function validateDebtPlan(array $plan): void
    {
        $object = json_decode(json_encode($plan, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
        // History decodes empty objects as arrays. Restore only object-valued fields.
        foreach ($object->constraints ?? [] as $rule) {
            if (($rule->amount ?? null) === []) $rule->amount = new \stdClass();
            if (($rule->window ?? null) === []) $rule->window = new \stdClass();
        }
        if (($object->change ?? null) === []) $object->change = new \stdClass();
        $this->term($object,'PaymentTerms',[],'debt.payment_terms');
        $this->validatePlanReferences($object);
    }

    private function validatePlanReferences(\stdClass $plan): void
    {
        $schedule=$this->uniqueTerms($plan->current_schedule);
        $refs=array_merge(array_column($plan->constraints ?? [],'payment_id'),
            array_column($plan->recurrence->anchors ?? [],'payment_id'),$plan->total->payment_ids ?? []);
        foreach ($refs as $id) $this->check(isset($schedule[$id]),'Unknown scheduled payment');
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
            if ($plan) $this->validatePlanReferences($plan);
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

    public function payments(Request $r)
    {
        $before = $r->attributes->get('ledgerBefore');
        $this->check($before && $r->isJson() && DB::transactionLevel() > 0);
        $links = PaymentLinks::validate($r->json()->all(), $before, \FireflyIII\Solvant\History::context($r->user()->user_group_id)?->zone);
        if (isset($links['authority'])) $links['actor'] = (string)$r->user()->id;
        unset($before['revision'], $before['payment_links']);
        $links['basis'] = hash('sha256', json_encode($before, JSON_THROW_ON_ERROR));
        $links['known'] = now('UTC')->format('Y-m-d\TH:i:s.u\Z');
        DB::table('ledger_payment_links')->updateOrInsert(['household'=>$r->user()->user_group_id],
            ['body'=>json_encode($links, JSON_THROW_ON_ERROR)]);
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
            if ($r->boolean('inspect')) {
                $current = $this->capture($r, false);
                $pins = DB::table('ledger_pins')->where('household', $r->user()->user_group_id)
                    ->whereRaw("body->'payment_links'->>'known' IS NOT NULL")
                    ->orderByRaw("body->'payment_links'->>'known' DESC")
                    ->selectRaw("revision, body->'payment_links'->>'known' AS known")->get();
                return response()->json(['current'=>$current['revision'], 'pins'=>$pins,'actor'=>(string)$r->user()->id]);
            }
            return response()->json($this->capture($r));
        });
    }

    public function capture(Request $r, bool $store=true, ?array &$observations=null): array
    {
        $g=$r->user()->userGroup;
        $precise=$r->is('api/v1/status','api/v1/status-context') || \FireflyIII\Solvant\History::context($g->id) !== null;
        $cents=static fn($amount)=>$precise ? \FireflyIII\Solvant\MinorUnits::cents((string)$amount) : (int)bcmul((string)$amount,'100',0);
        $accounts=$journals=$limits=$bills=[];
        foreach ($g->accounts()->orderBy('id')->get() as $a) {
            $entry=['id'=>$a->id,'name'=>$a->name,'type'=>$a->accountType->type,'role'=>$a->accountMeta->firstWhere('name','account_role')?->data];
            $currencyId=$a->accountMeta->firstWhere('name','currency_id')?->data;
            $entry['currency']=$currencyId ? DB::table('transaction_currencies')->where('id',$currencyId)->value('code') : null;
            if ($entry['role'] === 'ccAsset') {
                $date = $a->accountMeta->firstWhere('name','cc_monthly_payment_date')?->data;
                $entry['credit_card_type'] = $a->accountMeta->firstWhere('name','cc_type')?->data;
                $entry['monthly_payment_date'] = $date ? substr($date, 0, 10) : null;
            }
            $accounts[]=$entry;
        }
        foreach ($g->transactionJournals()->orderBy('id')->get() as $j) {
            $legs=[];
            foreach ($j->transactions()->orderBy('id')->get() as $t) $legs[]=['account'=>$t->account_id,'cents'=>$cents($t->amount)];
            $journals[]=['id'=>$j->id,'group'=>$j->transaction_group_id,'type'=>$j->transactionType->type,'date'=>$j->date->toDateString(),'name'=>$j->description,'currency'=>$j->transactionCurrency->code,'legs'=>$legs,'any_reconciled'=>$j->transactions->contains(fn($t)=>(bool)$t->reconciled),'reconciled'=>$j->transactions->every(fn($t)=>$t->reconciled),'budgets'=>$j->budgets->modelKeys(),'bill'=>$j->bill_id];
        }
        foreach ($g->budgets()->orderBy('id')->get() as $b) {
            foreach ($b->budgetlimits()->orderBy('id')->get() as $l) {
                $limits[]=['id'=>$l->id,'budget'=>$b->id,'name'=>$b->name,'start'=>$l->start_date->toDateString(),'end'=>$l->end_date->toDateString(),'cents'=>$cents($l->amount),'currency'=>$l->transactionCurrency->code,'account'=>DB::table('limit_sources')->where('limit_id',$l->id)->value('account_id')];
            }
        }
        foreach ($g->bills()->orderBy('id')->get() as $b) {
            $source=DB::table('bill_sources')->where('bill_id',$b->id)->first();
            $bills[]=['id'=>$b->id,'name'=>$b->name,'date'=>$b->date->toDateString(),'end'=>$b->end_date?->toDateString(),'active'=>(bool)$b->active,'repeat'=>$b->repeat_freq,'currency'=>$b->transactionCurrency->code,'min'=>$cents($b->amount_min),'max'=>$cents($b->amount_max),'account'=>$source?->account_id,'skip'=>(int)$b->skip,'partial'=>(bool)$source?->partial,'consequence'=>$source?->consequence,'free'=>$source?->free_alternative];
        }
        $income=DB::table('expected_deposits')->whereIn('account_id',array_column($accounts,'id'))->orderBy('id')->get(['id','name','account_id','due','cents','repeat','end_date as end']);
        $household=$g->id;
        if (\FireflyIII\Solvant\History::context($household)) {
            $sourceOrder=$g->transactionJournals()->whereNotNull('bill_id')->whereHas('transactionType',fn($q)=>$q->where('type','Withdrawal'))->orderBy('id')->pluck('transaction_journals.id')->all();
            $capturedOrder=array_column(array_filter($journals,static fn($j)=>$j['bill'] !== null && $j['type'] === 'Withdrawal'),'id');
            $this->check($sourceOrder === $capturedOrder, 'Native bill journal order changed during capture',409);
        }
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
            $data+=$extension === NativeSchedules::class ? $extension::snapshot($g,$precise) : $extension::snapshot($g);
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
        $data+=\FireflyIII\Solvant\Evidence::snapshot($household);
        $data+=\FireflyIII\Solvant\Finance::snapshot($household);
        $data['positions']=DB::table('account_positions')->whereIn('account',array_column($accounts,'id'))
            ->orderBy('account')->pluck('details')->map(static fn($v)=>json_decode($v,false,512,JSON_THROW_ON_ERROR))->all();
        $terms=DB::table('household_arrangements')->where('household',$household)->value('terms');
        $data['arrangements']=$terms===null ? null : json_decode($terms,false,512,JSON_THROW_ON_ERROR);
        // Preserve the question for effective history without changing ledger pins.
        $observations = $data['observations'];
        $data['income_review'] = Terms::depositReview($data);
        // A prior question about an observed deposit is not current evidence
        // once its candidate was resolved or the expectation changed.
        $open = array_column($data['income_review'], 'journal');
        foreach ($data['observations'] as $i=>$row) {
            if ($row['journal'] && isset($row['possible_income']) && !in_array($row['journal'], $open, true)) {
                $data['observations'][$i]['income_review_evidence'] = 'suppressed';
                $data['observations'][$i]['status'] = 'posted';
                $data['observations'][$i]['possible_income'] = [];
                $data['observations'][$i]['question'] = null;
            }
        }
        $data+=$this->settlements($data);
        if (\Illuminate\Support\Facades\Schema::hasTable('ledger_payment_links')) {
            $raw = DB::table('ledger_payment_links')->where('household',$household)->value('body');
            if ($raw !== null) {
                $links = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
                $data['payment_links'] = $links['basis'] === hash('sha256',json_encode($data,JSON_THROW_ON_ERROR))
                    ? $links : ['stale'=>true];
            }
        }
        $revision=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
        $data['revision']=$revision;
        if ($store) DB::table('ledger_pins')->insertOrIgnore(compact('household','revision')+['body'=>json_encode($data)]);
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
