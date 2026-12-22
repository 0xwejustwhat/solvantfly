<?php
namespace FireflyIII;

use Carbon\CarbonImmutable;
use FireflyIII\Api\V1\Requests\Models\Transaction\StoreRequest;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FireflyIII\Support\Facades\Preferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\InputBag;

final class Observations
{
    private static function check($ok, string $reason = 'Invalid observation'): void
    {
        if (!$ok) throw ValidationException::withMessages(['observation' => $reason]);
    }

    private static function rows($g)
    {
        return DB::table('ledger_observations')->where('household', $g->id);
    }

    public static function snapshot($g): array
    {
        $observations = [];
        $terms = null;
        $active = array_fill_keys($g->transactionJournals()->pluck('transaction_journals.id')->all(), true);
        foreach (self::rows($g)->orderBy('id')->get() as $row) {
            unset($row->household);
            $explicit = $row->identity !== null;
            if (!$explicit) unset($row->identity);
            foreach (['splits','links'] as $field) $row->$field = json_decode($row->$field, true, flags: JSON_THROW_ON_ERROR);
            // Preserve admitted evidence; don't carry a binding onto an edited payment.
            $invalid = $row->journal && !isset($active[$row->journal]);
            if ($explicit && !$invalid) {
                $journal = $g->transactionJournals()->find($row->journal);
                $invalid = !$journal || self::paymentEvidence($journal,(array)$row) !== $row->payment_evidence
                    || self::settled($terms ??= Terms::snapshot($g),$row->journal);
            }
            unset($row->payment_evidence);
            if ($invalid) {
                $row->journal = null;
                $row->created_journal = false;
                $row->links = [];
                $row->status = 'ambiguous';
                $row->question = $explicit ? 'The recorded payment changed. Review the transaction.'
                    : 'The recorded transaction was reversed. Is the bank entry still correct?';
            }
            // A reduced deposit is not evidence that the full expected
            // amount will also arrive. Surface candidates, not settlements.
            if ($row->status === 'ambiguous' && $row->cents > 0) {
                $row->possible_income = [];
                foreach (DB::table('expected_deposits')->where('account_id',$row->account)->get() as $inc) {
                    if (self::label($inc->name) === self::label($row->name)
                        && self::occurs($inc->due,$inc->end_date,$inc->repeat,0,$row->date)) {
                        $row->possible_income[] = $inc->id;
                    }
                }
            }
            $observations[] = (array)$row;
        }
        return compact('observations');
    }

    public static function write(Request $r): JsonResponse
    {
        self::check(DB::transactionLevel() && $r->hasHeader('Idempotency-Key') && $r->isJson());
        if ($r->has('initial_history')) {
            self::check(!$r->hasAny(['identity','journal_id']));
            // Only an empty ledger has no prior native payments to match.
            $g=$r->user()->userGroup;
            self::check(!$g->transactionJournals()->exists() && !self::rows($g)->exists());
            $r->validate(['initial_history'=>'required|array|list|max:1000',
                'initial_history.*.reference'=>'required|string|distinct:strict']);
            $rows=$r->input('initial_history');
            foreach ($rows as $row) {
                self::check(!array_key_exists('initial_history',$row));
                $part=clone $r;
                $part->setJson(new \Symfony\Component\HttpFoundation\InputBag($row));
                self::record($part,true);
            }
            return response()->json(['ok'=>true]);
        }
        return self::record($r,false);
    }

    private static function record(Request $r,bool $initial): JsonResponse
    {
        $date = 'required|date_format:Y-m-d';
        $d = $r->validate([
            'reference'=>'required|string|max:255', 'name'=>'required|string|max:255',
            'account'=>'required|integer|min:1', 'date'=>$date,
            'cents'=>'required|integer|between:-99999999999,99999999999|not_in:0',
            'status'=>'required|in:pending,posted,removed',
            'pending_reference'=>'nullable|string|max:255|different:reference',
            'splits'=>'sometimes|array|list|max:100', 'splits.*'=>'array:bill,date,cents',
            'splits.*.bill'=>'required|integer|min:1', 'splits.*.date'=>$date,
            'splits.*.cents'=>'required|integer|between:1,99999999999',
        ]);
        $g = $r->user()->userGroup;
        $account = $g->accounts()->find($d['account']);
        self::check($account && $account->accountType->type === 'Asset account');
        $d['account'] = $account->id;
        self::check(is_int($d['cents']));
        $splits = $d['splits'] ?? [];
        if ($splits) {
            self::check($d['status'] === 'posted' && array_sum(array_column($splits,'cents')) === -$d['cents']);
            $seen = [];
            foreach ($splits as $part) {
                $key = $part['bill'].':'.$part['date'];
                self::check(is_int($part['cents']) && !isset($seen[$key]));
                $seen[$key] = true;
            }
        }
        $ref = $d['reference'];
        $old = self::rows($g)->where('reference',$ref)->first();
        // Explicit identities are single admissions. Exact retries have
        // already returned from Ledger before any current-state checks.
        self::check($old?->identity === null);
        if ($r->hasAny(['identity','journal_id'])) {
            $d['identity'] = $r->input('identity');
            self::check(!$initial && !$old && $d['status'] === 'posted' && $d['cents'] < 0
                && !$r->hasAny(['splits','pending_reference']) && !$r->query->count()
                && !array_diff(array_keys($r->all()), ['reference','account','date','name','cents','status','identity','journal_id']));
            $id = $r->input('journal_id');
            self::check(($d['identity'] === 'new' && !$r->has('journal_id'))
                || ($d['identity'] === 'existing' && is_int($id) && $id > 0));
        }
        $ok = response()->json(['ok'=>true]);
        $successor = self::rows($g)->where('pending_reference',$ref)->first();
        if ($successor) {
            self::check($d['status'] !== 'posted', 'Authorization already replaced');
            return $ok;
        }
        if ($old && $old->status !== 'pending' && $d['status'] === 'pending') return $ok;
        $pending = $d['pending_reference'] ?? $old?->pending_reference;
        if ($pending !== null) {
            self::check($d['status'] !== 'pending' && (!$old?->pending_reference || $old->pending_reference === $pending));
            self::check(!self::rows($g)->where('pending_reference',$pending)->where('reference','<>',$ref)->exists());
            $auth = self::rows($g)->where('reference',$pending)->first();
            if ($auth) {
                self::check(in_array($auth->status,['pending','removed'],true) && $auth->account === $account->id);
                if ($auth->status === 'pending') self::rows($g)->where('id',$auth->id)->update(['status'=>'removed']);
            }
        }
        $d['pending_reference'] = $pending;
        $d['splits'] = json_encode($splits, JSON_THROW_ON_ERROR);
        $same = $old && $old->account === $account->id && $old->date === $d['date']
            && $old->name === $d['name'] && $old->cents === $d['cents'];
        if ($same && ($old->status === $d['status'] || ($old->status === 'ambiguous' && $d['status'] === 'posted')) && $old->splits === $d['splits'] && $old->pending_reference === $pending) return $ok;

        $repo = app(TransactionGroupRepositoryInterface::class);
        $repo->setUser($r->user());
        $repo->setUserGroup($g);
        $d += ['journal'=>null,'created_journal'=>false,'links'=>'[]','question'=>null];
        $journal = null;
        if ($old?->journal) {
            $journal = $g->transactionJournals()->find($old->journal);
            self::unlink($r, $old);
            if (!$same || $d['status'] !== 'posted') {
                if ($journal && $old->created_journal) {
                    $group = $journal->transactionGroup;
                    self::check($group && $group->transactionJournals()->count() === 1
                        && self::matches($journal,(array)$old) && !$journal->transactions->contains('reconciled',true)
                        && !$journal->bill_id,
                        'Check the edited payment before changing it');
                    $repo->destroy($group);
                    Preferences::mark();
                } elseif ($journal && $d['status'] === 'posted') {
                    self::ask($d, 'Does this change replace the payment already recorded?');
                }
                $journal = null;
            } else {
                self::check($journal && self::matches($journal,$d), 'The recorded payment changed');
                $d['created_journal'] = $old->created_journal;
            }
        }
        if ($d['status'] === 'posted') {
            if (($d['identity'] ?? null) === 'existing') {
                $journal = $g->transactionJournals()->find($id);
                self::check($journal && !self::rows($g)->where('journal',$id)->exists());
            } elseif (!$initial && !isset($d['identity'])) {
                $journal ??= self::findJournal($g,$d);
            }
            if (!$journal && $d['status'] === 'posted') {
                $journal = self::post($r,$repo,$d);
                $d['created_journal'] = true;
            }
            if ($journal) {
                if (isset($d['identity'])) {
                    $d['payment_evidence'] = self::paymentEvidence($journal,$d);
                    self::check($d['payment_evidence'] !== null && !self::settled(Terms::snapshot($g),$journal->id));
                }
                $d['journal'] = $journal->id;
                if ($splits) self::allocate($r,$journal,$d,$splits);
            } else self::check(!$splits,'Clarify the recorded payment before splitting it');
        }
        self::rows($g)->updateOrInsert(['household'=>$g->id,'reference'=>$ref],$d);
        return $ok;
    }

    private static function ask(array &$d, string $question): void
    {
        $d['status'] = 'ambiguous';
        $d['question'] = $question;
    }

    private static function label(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u',' ',trim($name)));
    }

    private static function matches($journal, array $d): bool
    {
        return $journal->date->toDateString() === $d['date'] && $journal->transactionCurrency->code === 'USD'
            && self::label($journal->description) === self::label($d['name'])
            && $journal->transactions->contains(fn($t) => $t->account_id === $d['account']
                && bccomp($t->amount,bcdiv((string)$d['cents'],'100',2),12) === 0);
    }

    private static function paymentEvidence($journal, array $d): ?string
    {
        if ($journal->transactionType->type !== 'Withdrawal' || $journal->bill_id || $journal->budgets->isNotEmpty()
            || $journal->date->toDateString() !== $d['date'] || $journal->transactionCurrency->code !== 'USD'
            || $journal->transactions->count() !== 2) return null;
        $legs = $journal->transactions->sortBy('amount')->values();
        if ($legs[0]->account_id !== $d['account'] || $legs[1]->account_id === $d['account']
            || bccomp($legs[0]->amount,bcdiv((string)$d['cents'],'100',2),12) !== 0
            || bccomp(bcadd($legs[0]->amount,$legs[1]->amount,12),'0',12) !== 0) return null;
        return hash('sha256',json_encode([$journal->id,$journal->description,$legs[1]->account_id],JSON_THROW_ON_ERROR));
    }

    private static function findJournal($g, array &$d)
    {
        $matches = [];
        $claimed = array_fill_keys(self::rows($g)->where('account',$d['account'])->whereNotNull('journal')->pluck('journal')->all(),true);
        foreach ($g->transactionJournals()->whereDate('date',$d['date'])->get() as $j) {
            if (isset($claimed[$j->id])) continue;
            if (!in_array($j->transactionType->type,['Withdrawal','Deposit','Transfer'],true) || !self::matches($j,$d)) continue;
            $matches[] = $j;
        }
        if (!$matches) return null;
        if (count($matches) !== 1) {
            self::ask($d,'Is this another transaction or one already recorded?');
            return null;
        }
        return $matches[0];
    }

    private static function post(Request $r, $repo, array $d)
    {
        $tx = $d['cents'] < 0
            ? ['type'=>'withdrawal','source_id'=>(string)$d['account'],'destination_name'=>$d['name']]
            : ['type'=>'deposit','destination_id'=>(string)$d['account'],'source_name'=>$d['name']];
        $tx += ['date'=>$d['date'],'currency_code'=>'USD','amount'=>bcdiv((string)abs($d['cents']),'100',2),'description'=>$d['name']];
        $form = StoreRequest::createFrom($r,new StoreRequest());
        $form->setJson(new InputBag(['transactions'=>[$tx]]));
        $form->request = $form->json(); // StoreRequest reads both Symfony get() and Laravel input().
        $form->query->replace([]);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->validateResolved();
        $group = $repo->store($form->getAll() + ['user'=>$r->user(),'user_group'=>$r->user()->userGroup]);
        $journal = $group->transactionJournals()->sole();
        self::check(self::matches($journal,$d));
        return $journal;
    }

    private static function settled(array $terms, int $journal): bool
    {
        return in_array($journal,array_column(array_merge($terms['allocations'],$terms['income_matches']),'journal'),true);
    }

    private static function term(Request $r, array $body): void
    {
        $copy = $r->duplicate([], $body);
        $copy->setJson(new InputBag($body));
        self::check(Terms::write($copy)->isSuccessful());
    }

    // Only undo applications this observation actually created. Never remove
    // a pre-existing receipt or a subsequently reassigned settlement.
    private static function unlink(Request $r, $old): void
    {
        $state = Terms::snapshot($r->user()->userGroup);
        foreach (json_decode($old->links,true,flags:JSON_THROW_ON_ERROR) as $link) {
            $key = $link['kind'] === 'allocation' ? 'allocations' : 'income_matches';
            foreach ($state[$key] as $entry) {
                if ($entry['id'] !== $link['id']) continue;
                $kind = $link['kind'];
                unset($link['kind']);
                self::check($entry == $link, 'Review the changed settlement');
                self::term($r,['kind'=>$kind,'id'=>$entry['id'],'remove'=>true]);
                break;
            }
        }
    }

    private static function occurs(string $start, ?string $end, string $repeat, int $skip, string $day): bool
    {
        if ($day < $start || ($end && $day > $end)) return false;
        if ($day === $start) return true;
        $anchor = CarbonImmutable::parse($start);
        $target = CarbonImmutable::parse($day);
        if (in_array($repeat,['weekly','biweekly'],true)) {
            return (int)$anchor->diffInDays($target) % (($skip+1)*($repeat === 'weekly' ? 7 : 14)) === 0;
        }
        $months = ['monthly'=>1,'quarterly'=>3,'half-year'=>6,'yearly'=>12][$repeat] ?? null;
        $delta = ($target->year-$anchor->year)*12 + $target->month-$anchor->month;
        return $months && $delta % ($months*($skip+1)) === 0 && $anchor->addMonthsNoOverflow($delta)->toDateString() === $day;
    }

    // Only an explicit breakdown establishes the occurrence. Even exact
    // date, amount and descriptor matches can be a different payment.
    private static function allocate(Request $r, $journal, array &$d, array $splits): void
    {
        $g = $r->user()->userGroup;
        $state = Terms::snapshot($g);
        self::check(!self::settled($state,$journal->id), 'Review the existing settlement before splitting it');
        $links = [];
        foreach ($splits as $split) {
            $body = ['kind'=>'allocation'] + $split;
            $key = 'allocations';
            self::term($r,$body + ['journal'=>$journal->id]);
            $after = Terms::snapshot($g);
            $prior = array_column($state[$key],'id');
            $new = array_values(array_filter($after[$key],fn($a) => !in_array($a['id'],$prior,true)));
            self::check(count($new) === 1 && $new[0]['journal'] === $journal->id);
            $links[] = ['kind'=>$body['kind']] + $new[0];
            $state = $after;
        }
        $d['links'] = json_encode($links,JSON_THROW_ON_ERROR);
    }
}
