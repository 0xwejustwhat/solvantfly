<?php
namespace FireflyIII;

use FireflyIII\Repositories\Recurring\RecurringRepositoryInterface;

final class NativeSchedules
{
    public static function snapshot($group, bool $precise = false): array
    {
        $liabilities = $recurrences = [];
        foreach ($group->accounts()->with(['accountType','accountMeta'])->orderBy('id')->get() as $a) {
            if (!in_array($a->accountType->type, config('firefly.valid_liabilities'), true)) continue;
            $meta = $a->accountMeta->pluck('data','name');
            $liabilities[] = ['account'=>$a->id, 'direction'=>$meta->get('liability_direction'),
                'interest'=>$meta->get('interest'), 'period'=>$meta->get('interest_period')];
        }
        $repo = app(RecurringRepositoryInterface::class);
        $repo->setUserGroup($group);
        foreach ($group->recurrences()->orderBy('id')->get() as $r) {
            $posted = [];
            foreach ($group->transactionJournals()->whereHas('transactionJournalMeta', fn($q)=>$q
                ->where('name','recurrence_id')->where('data',json_encode((string)$r->id)))->orderBy('id')->get() as $j) {
                $date = $j->transactionJournalMeta->firstWhere('name','recurrence_date')?->data;
                $posted[substr($date ?: $j->date->toDateString(),0,10)][] = $j->id;
            }
            // Anchor coverage to the contract, never to the clock reading this pin.
            $end = $r->first_date->copy()->addYears(40);
            if ($r->repeat_until && $r->repeat_until->lt($end)) $end = $r->repeat_until;
            $rules = $days = $transactions = [];
            foreach ($r->recurrenceRepetitions()->orderBy('id')->get() as $rep) {
                $rules[] = $rep->only(['repetition_type','repetition_moment','repetition_skip','weekend']);
                if (!$r->active) continue;
                foreach ($repo->getOccurrencesInRange($rep, $r->first_date, $end->copy()->addDays(2)) as $day) {
                    if ($day->betweenIncluded($r->first_date, $end)) $days[$day->toDateString()] = true;
                }
            }
            ksort($days);
            $open = array_keys(array_diff_key($days, $posted));
            $complete = $r->repeat_until && $r->repeat_until->lte($end);
            if ($r->repetitions) {
                $left = max(0, $r->repetitions-count($posted));
                $complete = $complete || count($open) >= $left;
                $open = array_slice($open,0,$left);
            }
            foreach ($r->recurrenceTransactions()->orderBy('id')->get() as $t) {
                $transactions[] = ['id'=>$t->id, 'name'=>$t->description, 'currency'=>$t->transactionCurrency->code,
                    'cents'=>$precise ? \FireflyIII\Solvant\MinorUnits::cents((string)$t->amount) : (int)bcmul($t->amount,'100',0), 'source'=>$t->source_id, 'destination'=>$t->destination_id,
                    'budget'=>$repo->getBudget($t), 'bill'=>$repo->getBillId($t)];
            }
            $recurrences[] = ['id'=>$r->id, 'name'=>$r->title, 'active'=>(bool)$r->active,
                'first'=>$r->first_date->toDateString(), 'until'=>$r->repeat_until?->toDateString(),
                'count'=>$r->repetitions, 'rules'=>$rules, 'transactions'=>$transactions,
                'posted'=>$posted, 'open'=>$open, 'through'=>$complete ? null : $end->toDateString()];
        }
        return compact('liabilities','recurrences');
    }
}
