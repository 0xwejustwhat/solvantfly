<?php

declare(strict_types=1);

namespace FireflyIII;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Supplemental facts only. Ledger serializes writes on the authenticated group. */
final class Terms
{
    private const LISTS = [
        'election'=>'elections', 'payoff'=>'payoffs', 'tender'=>'tenders', 'provision'=>'provisions',
        'statement'=>'statements', 'card'=>'cards', 'cycle'=>'cycles', 'allocation'=>'allocations', 'offer'=>'offers',
        'route'=>'routes', 'income_match'=>'income_matches', 'income_distinct'=>'income_distinct', 'unknown'=>'unknowns',
    ];

    private static function check(bool $ok, string $reason = 'Invalid accounting terms'): void
    {
        if (!$ok) {
            throw ValidationException::withMessages(['terms'=>[$reason]]);
        }
    }

    // JSON integers only: Laravel's integer validator also accepts strings and true.
    private static function fields(Request $r, string $kind, bool $remove): array
    {
        $id = 'required|integer|min:1';
        $money = 'required|integer|min:1|max:99999999999';
        $fee = 'required|integer|min:0|max:99999999999';
        $day = 'required|date_format:Y-m-d|after:0000-12-31';
        $name = 'required|string|max:100';
        $option = ['cents'=>$money, 'fee'=>$fee, 'delay'=>'required|integer|min:0|max:3650', 'expires'=>$day];
        $cycle = ['bill'=>$id, 'date'=>$day];
        $cutoff = 'required|date_format:Y-m-d\TH:i|after:0000-12-31';
        $days = 'required|integer|min:0|max:3650';
        $list = 'required|array|min:1|max:128';
        // A single, removable decision binds all components to the same posting.
        if (!$remove && in_array($kind, ['income_match','income_distinct'], true) && $r->json()->has('parts')) {
            $input = $r->json()->all();
            unset($input['kind'], $input['id'], $input['remove']);
            self::check(!array_diff_key($input, ['journal'=>1,'parts'=>1]));
            $match = $kind === 'income_match';
            $rules = ['journal'=>$id, 'parts'=>'required|array|min:2|max:32',
                'parts.*'=>$match ? 'array:income,date,cents' : 'array:income,date',
                'parts.*.income'=>$id, 'parts.*.date'=>$day];
            if ($match) $rules['parts.*.cents'] = $money;
            validator($input, $rules)->validate();
            self::check(is_int($input['journal']) && array_is_list($input['parts']));
            foreach ($input['parts'] as $part) {
                self::check(is_int($part['income']) && (!$match || is_int($part['cents'])));
            }
            return $input;
        }
        $rules = $remove ? [] : match ($kind) {
            'election'=>$cycle + ['cutoff'=>$cutoff, 'first'=>$money, 'second'=>$day,
                'amounts'=>$list, 'dates'=>$list],
            'payoff'=>['account'=>$id, 'date'=>$day, 'time'=>'required|date_format:H:i',
                'minimum'=>'nullable|integer|min:0|max:99999999999', 'close'=>$day, 'due'=>$day.'|after:close',
                'release_min'=>$days, 'release_max'=>$days.'|gte:release_min', 'available'=>$fee, 'observed'=>$day],
            'tender'=>$cycle + ['cutoff'=>$cutoff, 'cards'=>$list, 'fee'=>$fee,
                'stops'=>'nullable|boolean', 'continuous'=>'required|boolean'],
            'provision'=>['account'=>$id, 'source'=>$id.'|different:account', 'use'=>'required|in:cash,food',
                'date'=>$day, 'cents'=>$money, 'reload'=>$fee, 'reload_day'=>'required|integer|min:1|max:31'],
            'statement'=>['account'=>$id, 'date'=>$day, 'cents'=>'nullable|integer|min:0|max:99999999999',
                'source'=>'nullable|integer|min:1'],
            'card'=>['account'=>$id, 'limit'=>'nullable|integer|min:0|max:99999999999',
                'apr'=>'nullable|integer|min:0|max:1000000', 'grace'=>'required|boolean',
                'fee'=>$fee, 'start'=>$day, 'end'=>'nullable|date_format:Y-m-d|after_or_equal:start'],
            'cycle'=>$cycle + ['cents'=>$fee, 'cancelled'=>'required|boolean'],
            'allocation'=>$cycle + ['journal'=>$id, 'cents'=>$money],
            'income_match'=>['income'=>$id, 'date'=>$day, 'journal'=>$id, 'remainder'=>'sometimes|'.$money, 'prior'=>'sometimes|'.$id],
            'income_distinct'=>['income'=>$id, 'date'=>$day, 'journal'=>$id],
            'offer'=>$option + ['account'=>$id, 'name'=>$name, 'due'=>$day.'|after_or_equal:expires', 'repay'=>$money],
            'route'=>$option + ['source'=>$id, 'target'=>$id.'|different:source'],
            'unknown'=>['name'=>$name, 'detail'=>'required|string|max:1000'],
        };
        $input = $r->json()->all();
        unset($input['kind'], $input['id'], $input['remove']);
        self::check(!array_diff_key($input, $rules));
        foreach ($input as $key=>$value) {
            $type = $rules[$key];
            if ($value === null && str_starts_with($type, 'nullable')) {
                continue;
            }
            self::check(match (true) {
                $type === $list=>is_array($value) && array_is_list($value) && count($value) <= 128,
                str_contains($type, 'integer')=>is_int($value),
                str_contains($type, 'boolean')=>is_bool($value),
                default=>is_string($value) && !str_contains($value, "\0"),
            });
        }
        $fields = validator($input, $rules)->validate();
        if ($remove) return [];
        foreach (['amounts'=>$money, 'dates'=>$day.'|after:date', 'cards'=>$id] as $key=>$rule) {
            if (!isset($fields[$key])) continue;
            foreach ($fields[$key] as $item) {
                self::check($key === 'dates' ? is_string($item) : is_int($item));
            }
            validator($fields, [$key.'.*'=>$rule.'|distinct:strict'])->validate();
        }
        if ($kind === 'election') {
            self::check(substr($fields['cutoff'], 0, 10) <= $fields['date']
                && in_array($fields['first'], $fields['amounts'], true)
                && in_array($fields['second'], $fields['dates'], true));
        }
        if ($kind === 'payoff') $fields += ['minimum'=>null];
        if ($kind === 'tender') $fields += ['stops'=>null];
        if ($kind === 'provision' && $fields['use'] === 'cash') self::check($fields['reload'] === 0);
        if (!$remove && $kind === 'card') {
            $fields += ['end'=>null, 'limit'=>null, 'apr'=>null];
        }
        if (!$remove && $kind === 'offer') {
            self::check($fields['repay'] <= $fields['cents'] + $fields['fee']);
        }
        if (!$remove && $kind === 'statement') {
            $fields += ['cents'=>null, 'source'=>null];
        }
        return $fields;
    }

    public static function write(Request $r): JsonResponse
    {
        self::check($r->isJson() && DB::transactionLevel() > 0);
        $g = $r->user()->userGroup;
        $input = $r->json()->all();
        $kind = $input['kind'] ?? null;
        self::check(is_string($kind) && isset(self::LISTS[$kind]));
        $remove = $input['remove'] ?? false;
        self::check(!array_key_exists('remove', $input) || is_bool($input['remove']));
        $id = $input['id'] ?? null;
        self::check((!$remove && !array_key_exists('id', $input)) || (is_int($id) && $id > 0));
        $fields = self::fields($r, $kind, $remove);
        $scope = ['household'=>$g->id, 'kind'=>$kind];
        $query = DB::table('ledger_terms')->where($scope)->where('id', $id);
        self::check(!$id || $query->exists(), 'Unknown term');
        $terms = new self($g);
        $state = $terms->current();
        $list = self::LISTS[$kind];
        unset($state[$list][$id]);
        if (!$remove) {
            $evidence = $terms->validateLink($kind, $fields);
            self::check($evidence !== false, 'Check the account, occurrence and posting');
            $state[$list][$id ?? 0] = $fields;
        }
        $terms->validateTotals($state);
        if ($remove) {
            $query->delete();
        } else {
            // A reversed posting can still occupy a unique slot. Replace only
            // superseded links, never unrelated stale rows or historical pins.
            foreach ($terms->inactive[$kind] ?? [] as $oldId=>$old) {
                if ($oldId === $id) {
                    continue;
                }
                $conflict = match ($kind) {
                    'income_match'=>$old['journal'] === $fields['journal'] ||
                        (isset($old['income'], $fields['income']) && $old['income'] === $fields['income'] && $old['date'] === $fields['date']),
                    'allocation'=>$old['journal'] === $fields['journal'] && $old['bill'] === $fields['bill']
                        && $old['date'] === $fields['date'],
                    default=>false,
                };
                if ($conflict) {
                    DB::table('ledger_terms')->where($scope)->where('id', $oldId)->delete();
                }
            }
            $row = ['fields'=>json_encode($fields, JSON_THROW_ON_ERROR), 'evidence'=>$evidence];
            if ($id) {
                $query->update($row);
            } else {
                DB::table('ledger_terms')->insert($scope + $row);
            }
        }
        return response()->json(['ok'=>true]);
    }

    public static function snapshot($g): array
    {
        return array_map('array_values', self::expand((new self($g))->current()));
    }

    private static function expand(array $state): array
    {
        foreach (['income_matches','income_distinct'] as $key) {
            $rows = [];
            foreach ($state[$key] as $entry) {
                if (!isset($entry['parts'])) {
                    $rows[] = $entry;
                    continue;
                }
                $parts = $entry['parts'];
                unset($entry['parts']);
                foreach ($parts as $part) $rows[] = $entry + $part + ['grouped'=>true];
            }
            $state[$key] = $rows;
        }
        return $state;
    }

    private array $accounts = [];
    private array $bills = [];
    private array $journals = [];
    // Comparison keys only. Keep the actual descriptors on the journals.
    public static function label(string $text): string
    {
        $text = preg_replace('/\b(?:ach|pos|eft)\b/iu', '', $text);
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }

    public static function similar(string $a, string $b): bool
    {
        return ($a !== '' && $a === $b) || (mb_strlen($a) >= 4 && str_contains($b, $a))
            || (mb_strlen($b) >= 4 && str_contains($a, $b));
    }

    // Seek directly to a bounded range. Always clip from the original anchor.
    public static function dates(string $start, ?string $end, string $repeat, int $skip,
        string $from, string $through, bool &$incomplete): \Generator
    {
        $through = min($through, $end ?? $through);
        if ($start > $through || $from > $through) return;
        if ($repeat === 'once') {
            if ($start >= $from) yield $start;
            return;
        }
        $anchor = CarbonImmutable::parse($start, 'UTC');
        $first = CarbonImmutable::parse(max($from, $start), 'UTC');
        $days = ['daily'=>1, 'weekly'=>7, 'biweekly'=>14][$repeat] ?? 0;
        $months = ['monthly'=>1, 'quarterly'=>3, 'half-year'=>6, 'yearly'=>12][$repeat] ?? 0;
        if ((!$days && !$months) || $skip < 0) {
            $incomplete = true;
            return;
        }
        $offset = $days ? (int)$anchor->diffInDays($first) : ($first->year-$anchor->year)*12 + $first->month-$anchor->month;
        $step = ($days ?: $months) * (1+$skip);
        for ($i = intdiv($offset, $step)*$step; ; $i += $step) {
            $date = ($days ? $anchor->addDays($i) : $anchor->addMonthsNoOverflow($i))->toDateString();
            if (strlen($date) !== 10 || $date > $through) return;
            if ($date >= $from) yield $date;
        }
    }

    // A prior confirmed alias may broaden discovery, never settle another cycle.
    public static function depositReview(array $data, bool &$incomplete = false): array
    {
        $review = $closed = $used = $distinct = $aliases = [];
        $journals = array_column($data['journals'], null, 'id');
        $accounts = array_column($data['accounts'], null, 'id');
        foreach ($data['income_matches'] as $m) {
            $used[$m['journal']] = true;
            if (isset($m['prior'])) $used[$m['prior']] = true;
            if (!isset($m['remainder'])) $closed[$m['income']][$m['date']] = true;
            $aliases[$m['income']][self::label($journals[$m['journal']]['name'])] = true;
        }
        foreach ($data['income_distinct'] as $m) {
            $distinct[$m['journal']][$m['income']][$m['date']] = true;
        }
        $budget = 20000;
        foreach ($journals as $j) {
            if ($j['type'] !== 'Deposit' || isset($used[$j['id']])) continue;
            $legs = array_column($j['legs'], 'cents', 'account');
            $amount = $legs ? max($legs) : 0;
            $destination = array_search($amount, $legs, true);
            if (($accounts[$destination]['role'] ?? null) === 'ccAsset') continue;
            if ($j['currency'] !== 'USD' || count($legs) !== 2 || $amount <= 0 || array_sum($legs) !== 0) {
                $incomplete = true;
                continue;
            }
            $posted = CarbonImmutable::parse($j['date'], 'UTC');
            $description = self::label($j['name']);
            foreach ($data['income'] as $inc) {
                if (--$budget < 0) {
                    $incomplete = true;
                    return $review;
                }
                $known = self::similar(self::label($inc->name), $description) || isset($aliases[$inc->id][$description]);
                // Timing alone can identify a possibility even when every other field changed.
                $near = abs($amount - $inc->cents) <= 1;
                $span = $known || $near ? 16 : ($destination === $inc->account_id ? 10 : 7);
                $from = $posted->subDays($span)->toDateString();
                $through = $posted->addDays($span)->toDateString();
                if ($inc->repeat === 'once' && ($known || $near)) $from = $through = $inc->due;
                // A larger receipt may include several installments, even a
                // reduced last one. Amount guides discovery only, not closure.
                $target = min(6, max(1, (int) round($amount / max(1, $inc->cents))));
                $found = 0;
                $recurring = $inc->repeat !== 'once';
                if ($recurring && $inc->due < $from) $incomplete = true;
                $stop = $recurring ? ($inc->end ?? '9999-12-31') : $through;
                foreach (self::dates($inc->due, $inc->end, $inc->repeat, 0, $from, $stop, $incomplete) as $day) {
                    // Probe one occurrence beyond discovery. Even a nonempty
                    // list is not exhaustive when the series continues.
                    if ($day > $through && (!$found || $found >= $target)) {
                        $incomplete = true;
                        break;
                    }
                    ++$found;
                    if (isset($closed[$inc->id][$day]) || isset($distinct[$j['id']][$inc->id][$day])) continue;
                    $review[] = ['income'=>$inc->id, 'date'=>$day, 'journal'=>$j['id']];
                }
                if (!$found) $incomplete = true;
            }
        }
        return $review;
    }

    private array $income = [];
    private array $inactive = [];

    // Laravel resolves the controller even for static route methods.
    public function __construct(private readonly ?object $group = null) {}

    private function current(): array
    {
        $state = array_fill_keys(self::LISTS, []);
        foreach (DB::table('ledger_terms')->where('household', $this->group->id)->orderBy('id')->get() as $row) {
            $fields = json_decode($row->fields, true, flags: JSON_THROW_ON_ERROR);
            // A native deletion, changed posting or obsolete occurrence is not a settlement.
            if ($this->validateLink($row->kind, $fields) === $row->evidence) {
                $state[self::LISTS[$row->kind]][$row->id] = ['id'=>$row->id] + $fields;
            } else {
                $this->inactive[$row->kind][$row->id] = $fields;
            }
        }
        return $state;
    }

    private function asset(int $id, bool $card = false): bool
    {
        $a = $this->accounts[$id] ??= $this->group->accounts()->find($id);
        return $a?->accountType->type === 'Asset account'
            && ($a->accountMeta->firstWhere('name', 'account_role')?->data === 'ccAsset') === $card;
    }

    // Check an original due date without iterating across years. Clip from the
    // standing anchor, not from an already shortened February occurrence.
    private static function occurs(string $date, string $start, ?string $end, string $repeat, int $skip = 0): bool
    {
        $incomplete = false;
        return self::dates($start, $end, $repeat, $skip, $date, $date, $incomplete)->valid();
    }

    /** false = invalid; null = no posting; string = fingerprint of accepted native evidence. */
    private function validateLink(string $kind, array $f): string|false|null
    {
        if (isset($f['parts'])) {
            $proof = [];
            $total = 0;
            foreach ($f['parts'] as $part) {
                $link = $this->validateLink($kind, ['journal'=>$f['journal']] + $part);
                if (!$link) return false;
                $cents = $part['cents'] ?? 0;
                $total += $cents;
                $proof[] = [$link, $cents];
            }
            $amount = $this->journals[$f['journal']]->transactions->max('amount');
            if ($kind === 'income_match' && bccomp((string)$total, bcmul((string)$amount, '100', 0), 0) !== 0) return false;
            return hash('sha256', json_encode($proof, JSON_THROW_ON_ERROR));
        }
        if (isset($f['account']) && !$this->asset($f['account'], in_array($kind, ['card','statement','payoff'], true))) {
            return false;
        }
        foreach ($f['cards'] ?? [] as $card) {
            if (!$this->asset($card, true)) return false;
        }
        if (isset($f['source']) && !$this->asset($f['source'])) {
            return false;
        }
        if ($kind === 'route' && !$this->asset($f['target'])) {
            return false;
        }
        if (isset($f['bill'])) {
            $b = $this->bills[$f['bill']] ??= $this->group->bills()->find($f['bill']);
            if (!$b?->active || $b->transactionCurrency->code !== 'USD' || !self::occurs($f['date'],
                $b->date->toDateString(), $b->end_date?->toDateString(), $b->repeat_freq, (int)$b->skip)) {
                return false;
            }
        }
        if (!isset($f['journal'])) {
            return null;
        }
        $deposit = in_array($kind, ['income_match','income_distinct'], true);
        $j = $this->journals[$f['journal']] ??= $this->group->transactionJournals()->find($f['journal']);
        if (!$j || $j->transactionType->type !== ($deposit ? 'Deposit' : 'Withdrawal')
            || $j->transactionCurrency->code !== 'USD' || $j->transactions->count() !== 2) {
            return false;
        }
        $legs = $j->transactions->sortBy('amount')->values();
        $amount = $legs[1]->amount;
        if (bccomp($amount, '0', 2) <= 0
            || bccomp($amount, bcadd($amount, '0', 2), 12) !== 0
            || bccomp(bcadd($legs[0]->amount, $amount, 12), '0', 12) !== 0) {
            return false;
        }
        if ($deposit) {
            $inc = $this->income[$f['income']] ??= DB::table('expected_deposits')->where('id', $f['income'])
                ->whereIn('account_id', $this->group->accounts()->select('accounts.id'))->first();
            if (!$inc || !$this->asset($inc->account_id) || !$this->asset($legs[1]->account_id)
                || !self::occurs($f['date'], $inc->due, $inc->end_date, $inc->repeat)) {
                return false;
            }
        } elseif ($j->bill_id && (int)$j->bill_id !== $f['bill']) {
            return false;
        }
        $facts = [$j->id, $j->date->toDateString(), $j->description, $j->bill_id,
            $legs[0]->account_id, $legs[1]->account_id, $amount];
        $facts[] = [$kind, $f['date']];
        if ($deposit) {
            if (isset($f['remainder'])) {
                if (isset($f['prior']) || (int)bcmul((string)$amount, '100', 0) + $f['remainder'] !== (int)$inc->cents) return false;
                $facts[] = $f['remainder'];
            }
            if (isset($f['prior'])) {
                if ($f['prior'] === $f['journal']) return false;
                $link = $this->validateLink($kind, ['income'=>$f['income'], 'date'=>$f['date'], 'journal'=>$f['prior']]);
                if (!$link) return false;
                $first = $this->journals[$f['prior']]->transactions->max('amount');
                if ((int)bcmul(bcadd((string)$first, (string)$amount, 2), '100', 0) !== (int)$inc->cents) return false;
                $facts[] = $link;
            }
            $facts[] = [$inc->id, $inc->account_id, $inc->name, $inc->cents, $inc->due, $inc->repeat, $inc->end_date];
        } else {
            $facts[] = [$b->id, $b->name, $b->amount_min, $b->amount_max, $b->date->toDateString(),
                $b->end_date?->toDateString(), $b->repeat_freq, $b->skip,
                DB::table('bill_sources')->where('bill_id',$b->id)->value('account_id'), $f['cents'],
                DB::table('ledger_terms')->where(['household'=>$this->group->id, 'kind'=>'cycle'])
                    ->where('fields->bill', (string)$b->id)->where('fields->date', $f['date'])->value('fields')];
        }
        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    private function validateTotals(array $state): void
    {
        $accounts = array_column($state['statements'], 'account');
        self::check(count($accounts) === count(array_unique($accounts)), 'Edit the existing current statement');
        $statements = array_column($state['statements'], null, 'account');
        foreach (['payoffs','provisions'] as $list) {
            $ids = array_column($state[$list], 'account');
            self::check(count($ids) === count(array_unique($ids)), 'Edit the existing account terms');
        }
        foreach ($state['payoffs'] as $p) {
            $s = $statements[$p['account']] ?? null;
            $due = $this->accounts[$p['account']]->accountMeta->firstWhere('name', 'cc_monthly_payment_date')?->data;
            self::check($s && $s['date'] <= $p['date'] && $due && substr($due, 0, 10) === $p['date'],
                'Payoff must follow the statement observation and match the account deadline');
            self::check(!isset($p['minimum'], $s['cents']) || $p['minimum'] <= $s['cents']);
        }
        $cards = $state['cards'];
        usort($cards, fn($a, $b)=>[$a['account'], $a['start']] <=> [$b['account'], $b['start']]);
        $previous = null;
        foreach ($cards as $card) {
            self::check(!$previous || $previous['account'] !== $card['account']
                || ($previous['end'] && $previous['end'] < $card['start']), 'Card periods overlap');
            $previous = $card;
        }
        $deposits = [];
        foreach ($state['income_matches'] as $entry) {
            self::check(!isset($deposits[$entry['journal']]), 'Posting already applied');
            $deposits[$entry['journal']] = true;
            if (isset($entry['prior'])) {
                self::check(!isset($deposits[$entry['prior']]), 'Posting already applied');
                $deposits[$entry['prior']] = true;
            }
        }
        $state = self::expand($state);
        $matched = [];
        foreach ($state['income_matches'] as $m) {
            self::check(!isset($matched[$m['income']][$m['date']]), 'Already matched');
            $matched[$m['income']][$m['date']] = [$m['journal'], $m['prior'] ?? null];
        }
        $distinct = [];
        foreach ($state['income_distinct'] as $m) {
            $key = $m['journal'].':'.$m['income'].':'.$m['date'];
            self::check(!isset($distinct[$key]) && !in_array($m['journal'], $matched[$m['income']][$m['date']] ?? [], true), 'Conflicting deposit decision');
            $distinct[$key] = true;
        }
        $due = $remaining = $splits = [];
        foreach ($state['cycles'] as $c) {
            self::check(!isset($due[$c['bill']][$c['date']]), 'Duplicate cycle');
            $due[$c['bill']][$c['date']] = $c['cancelled'] ? 0 : $c['cents'];
        }
        foreach (['elections','tenders'] as $list) {
            $seen = [];
            foreach ($state[$list] as $term) {
                ['bill'=>$bill, 'date'=>$date] = $term;
                self::check(!isset($seen[$bill][$date]), 'Edit the existing occurrence terms');
                $seen[$bill][$date] = true;
                if ($list === 'elections') {
                    // Bound every option by the original total, not the unpaid remainder.
                    $total = $due[$bill][$date] ?? bcmul((string)$this->bills[$bill]->amount_max, '100', 0);
                    self::check(max($term['amounts']) < $total, 'Split must leave a second payment');
                }
            }
        }
        foreach ($state['allocations'] as $a) {
            ['bill'=>$bill, 'date'=>$date, 'journal'=>$journal, 'cents'=>$cents] = $a;
            self::check(!isset($splits[$journal][$bill][$date]), 'Duplicate allocation');
            $splits[$journal][$bill][$date] = true;
            $due[$bill][$date] ??= bcmul((string)$this->bills[$bill]->amount_max, '100', 0);
            $remaining[$journal] ??= bcmul((string)$this->journals[$journal]->transactions->max('amount'), '100', 0);
            $due[$bill][$date] = bcsub((string)$due[$bill][$date], (string)$cents, 0);
            $remaining[$journal] = bcsub($remaining[$journal], (string)$cents, 0);
            self::check($due[$bill][$date] >= 0 && $remaining[$journal] >= 0, 'Allocation exceeds invoice or payment');
        }
    }
}
