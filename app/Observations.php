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
        $active = array_fill_keys($g->transactionJournals()->pluck('transaction_journals.id')->all(), true);
        foreach (self::rows($g)->orderBy('id')->get() as $row) {
            unset($row->household);
            if (isset($row->prior_stage)) $row->prior_stage = json_decode($row->prior_stage,true,flags:JSON_THROW_ON_ERROR);
            else unset($row->prior_stage);
            foreach (['splits','links'] as $field) $row->$field = json_decode($row->$field, true, flags: JSON_THROW_ON_ERROR);
            // Keep the source evidence, but a reversed journal is not a current settlement.
            if ($row->journal && !isset($active[$row->journal])) {
                $row->journal = null;
                $row->created_journal = false;
                $row->links = [];
                $row->status = 'ambiguous';
                $row->question = 'The recorded transaction was reversed. Is the bank entry still correct?';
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
            'status'=>'required|in:initiated,pending,posted,removed',
            'removal'=>'sometimes|in:release,correction',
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
            self::check(array_sum(array_column($splits,'cents')) === -$d['cents']);
            $seen = [];
            foreach ($splits as $part) {
                $key = $part['bill'].':'.$part['date'];
                self::check(is_int($part['cents']) && !isset($seen[$key]));
                $seen[$key] = true;
            }
        }
        $ref = $d['reference'];
        $old = self::rows($g)->where('reference',$ref)->first();
        $ok = response()->json(['ok'=>true]);
        $successor = self::rows($g)->where('pending_reference',$ref)->first();
        $status = $d['status'];
        $pending = $d['pending_reference'] ?? $old?->pending_reference;
        $auth = $pending === null ? null : self::rows($g)->where('reference',$pending)->first();
        $evidence = $status === 'initiated' || ($status === 'pending' && ($splits || $pending !== null));
        if ($evidence) {
            self::check(!$successor && $d['cents'] < 0 && (!$old || $old->status === $status));
            self::check(!$old || $old->pending_reference === $pending);
            if ($pending !== null) {
                self::check($status === 'pending' && $auth && ($auth->status === 'initiated'
                    || ($old && $auth->status === 'removed')));
                $splits = $d['splits'] ?? json_decode($auth->splits,true,flags:JSON_THROW_ON_ERROR);
            }
            self::check($splits);
            foreach ($splits as $part) {
                self::check(is_int($part['bill']));
                $bill = $g->bills()->find($part['bill']);
                self::check($bill?->active && $bill->transactionCurrency->code === 'USD'
                    && DB::table('bill_sources')->where('bill_id',$bill->id)->where('account_id',$account->id)->exists()
                    && self::occurs($bill->date->toDateString(),$bill->end_date?->toDateString(),
                        $bill->repeat_freq,(int)$bill->skip,$part['date']));
            }
        }
        self::check(!$successor, 'Reference already superseded; predecessor not saved');
        self::check(!isset($d['removal']) || $status === 'removed');
        $reason = $d['removal'] ?? 'release';
        unset($d['removal']);
        if ($old && $old->status === 'removed') {
            $prior = json_decode($old->prior_stage ?? 'null',true,flags:JSON_THROW_ON_ERROR);
            self::check($status === 'removed' && $old->date === $d['date'] && $old->account === $d['account']
                && $old->pending_reference === $pending && $old->name === $d['name']
                && (!isset($d['splits']) || json_decode($old->splits,true,flags:JSON_THROW_ON_ERROR) === $splits)
                && $old->cents === $d['cents'] && ($prior['end'] ?? 'release') === $reason);
            return $ok;
        }
        if ($status === 'removed') {
            self::check($old && $old->account === $d['account'] && $old->cents === $d['cents']
                && $old->date <= $d['date'] && $old->pending_reference === $pending);
            self::check($reason !== 'correction' || ($old->status === 'pending' && !$pending && $old->splits === '[]'));
            $prior = ['status'=>$old->status,'date'=>$old->date,'end'=>$reason];
            if ($old->journal) {
                // Historical provenance only; this is not a live journal link.
                $prior['journal'] = $old->journal;
                $prior['created_journal'] = (bool)$old->created_journal;
            }
            $d['prior_stage'] = json_encode($prior, JSON_THROW_ON_ERROR);
        }
        if ($auth) self::check($auth->date <= $d['date'] && $auth->cents === $d['cents']);
        if ($old && in_array($old->status,['initiated','pending'],true)) {
            self::check($status === $old->status || $status === 'removed', 'Use a new reference for the successor');
        }
        // Split-bearing authorizations advance only by a new reference. Retain
        // their evidence on cancellation, including after a posted reversal.
        $linkedPayment = $auth && $auth->splits !== '[]';
        if ($old && $old->splits !== '[]' && ($old->status !== 'posted' || $linkedPayment)) {
            self::check($status === $old->status || $status === 'removed');
            self::check($old->pending_reference === $pending);
            if ($status === 'removed' && !isset($d['splits'])) $splits = json_decode($old->splits,true,flags:JSON_THROW_ON_ERROR);
            self::samePayment($old,$d,$splits);
        }
        if ($status === 'removed' && $splits) self::check($old && $old->splits !== '[]' && ($old->status !== 'posted' || $linkedPayment));
        self::check(!$old || $status !== 'pending' || $old->status === 'pending');
        if ($pending !== null) {
            self::check($old?->pending_reference === null || $old->pending_reference === $pending);
            self::check(!self::rows($g)->where('pending_reference',$pending)->where('reference','<>',$ref)->exists());
            if ($auth) {
                self::check($auth->account === $account->id);
                if ($auth->status === 'removed') {
                    // Only the existing successor can refer back to a replaced stage.
                    $stage = json_decode($auth->prior_stage ?? 'null',true,flags:JSON_THROW_ON_ERROR);
                    self::check($old && $old->pending_reference === $pending
                        && (!$stage || $stage['end'] === 'replacement'), 'Reservation already ended');
                }
                if ($linkedPayment) {
                    if ($auth->status !== 'removed') {
                        self::check(!$old && (($auth->status === 'initiated' && $status === 'pending')
                            || ($auth->status === 'pending' && $status === 'posted')));
                    }
                    self::samePayment($auth,$d,$splits);
                } else {
                    self::check(in_array($auth->status,['pending','removed'],true));
                }
                if ($auth->status !== 'removed') self::rows($g)->where('id',$auth->id)->update(['status'=>'removed',
                    'prior_stage'=>json_encode(['status'=>$auth->status,'date'=>$auth->date,'end'=>'replacement'], JSON_THROW_ON_ERROR)]);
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
        $incomeLink = null;
        if ($old?->journal) {
            $journal = $g->transactionJournals()->find($old->journal);
            // A date-only correction of the same observed deposit does not
            // change which expected paycheck was paid. Retain only a live link.
            if ($journal && $old->created_journal && $d['status']==='posted' && $d['cents']>0
                && $old->account===$d['account'] && $old->name===$d['name']
                && $old->cents===$d['cents'] && $old->date!==$d['date']) {
                $links = json_decode($old->links,true,flags:JSON_THROW_ON_ERROR);
                foreach (Terms::snapshot($g)['income_matches'] as $match) {
                    if ($match['journal']===$journal->id && $links==[['kind'=>'income_match'] + $match]) {
                        $incomeLink = $match;
                    }
                }
            }
            self::unlink($r, $old);
            if (!$same || $d['status'] !== 'posted') {
                if ($journal && $old->created_journal) {
                    $group = $journal->transactionGroup;
                    self::check($group && $group->transactionJournals()->count() === 1
                        && self::matches($journal,(array)$old) && !$journal->transactions->contains('reconciled',true)
                        && !$journal->bill_id && !self::settled(Terms::snapshot($g),$journal->id),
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
            if (!$initial && !$incomeLink) $journal ??= self::findJournal($g,$d);
            if (!$journal && $d['status'] === 'posted') {
                $journal = self::post($r,$repo,$d);
                $d['created_journal'] = true;
            }
            if ($journal) {
                $d['journal'] = $journal->id;
                self::allocate($r,$journal,$d,$splits,$incomeLink);
            } else self::check(!$splits,'Clarify the recorded payment before splitting it');
        }
        self::rows($g)->updateOrInsert(['household'=>$g->id,'reference'=>$ref],$d);
        return $ok;
    }

    private static function samePayment($row, array $d, array $splits): void
    {
        foreach ($splits as $part) self::check(is_int($part['bill']));
        self::check($row->account === $d['account'] && $row->cents === $d['cents']
            && json_decode($row->splits,true,flags:JSON_THROW_ON_ERROR) == $splits,
            'Payment account, amount and splits must agree');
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

    private static function allocate(Request $r, $journal, array &$d, array $splits, ?array $incomeLink): void
    {
        $g = $r->user()->userGroup;
        $state = Terms::snapshot($g);
        if ($journal->bill_id || self::settled($state,$journal->id) || $journal->transactionType->type === 'Transfer') {
            self::check(!$splits,'Review the existing settlement before splitting it');
            return;
        }
        $commands = [];
        $name = self::label($d['name']);
        $day = $d['date'];
        if ($incomeLink) {
            $commands[] = ['kind'=>'income_match','income'=>$incomeLink['income'],'date'=>$incomeLink['date']];
        } elseif ($splits) {
            foreach ($splits as $split) $commands[] = ['kind'=>'allocation'] + $split;
        } elseif ($d['cents'] < 0) {
            foreach ($g->bills()->where('active',true)->get() as $bill) {
                if (self::label($bill->name) !== $name || $bill->transactionCurrency->code !== 'USD') continue;
                $source = DB::table('bill_sources')->where('bill_id',$bill->id)->first();
                if ($source?->account_id !== $d['account']) continue;
                if (!self::occurs($bill->date->toDateString(),$bill->end_date?->toDateString(),$bill->repeat_freq,(int)$bill->skip,$day)) continue;
                $amount = (int)bcmul($bill->amount_max,'100',0);
                foreach ($state['cycles'] as $cycle) {
                    if ($cycle['bill'] === $bill->id && $cycle['date'] === $day) $amount = $cycle['cents'] ?? $amount;
                }
                foreach ($state['allocations'] as $a) {
                    if ($a['bill'] === $bill->id && $a['date'] === $day) $amount -= $a['cents'];
                }
                if ($amount !== -$d['cents']) {
                    self::ask($d,'How much of this payment goes toward the bill?');
                    return;
                }
                $commands[] = ['kind'=>'allocation','bill'=>$bill->id,'date'=>$day,'cents'=>$amount];
            }
        } else {
            foreach (DB::table('expected_deposits')->where('account_id',$d['account'])->get() as $income) {
                if (self::label($income->name) !== $name || !self::occurs($income->due,$income->end_date,$income->repeat,0,$day)) continue;
                foreach ($state['income_distinct'] as $other) {
                    if ($other['journal'] === $journal->id && $other['income'] === $income->id && $other['date'] === $day) continue 2;
                }
                foreach ($state['income_matches'] as $match) {
                    if ($match['income'] === $income->id && $match['date'] === $day) continue 2;
                }
                if ($income->cents !== $d['cents']) {
                    self::ask($d,'Does this deposit replace the income you expected?');
                    return;
                }
                $commands[] = ['kind'=>'income_match','income'=>$income->id,'date'=>$day];
            }
        }
        if (!$splits && count($commands)>1) {
            self::ask($d,'Which expected payment does this transaction cover?');
            return;
        }
        $links = [];
        foreach ($commands as $body) {
            $key = $body['kind'] === 'allocation' ? 'allocations' : 'income_matches';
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
