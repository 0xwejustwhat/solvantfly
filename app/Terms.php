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
        $rules = $remove ? [] : match ($kind) {
            'statement'=>['account'=>$id, 'date'=>$day, 'cents'=>'nullable|integer|min:0|max:99999999999',
                'source'=>'nullable|integer|min:1'],
            'card'=>['account'=>$id, 'limit'=>'nullable|integer|min:0|max:99999999999',
                'apr'=>'nullable|integer|min:0|max:1000000', 'grace'=>'required|boolean',
                'fee'=>$fee, 'start'=>$day, 'end'=>'nullable|date_format:Y-m-d|after_or_equal:start'],
            'cycle'=>$cycle + ['cents'=>$fee, 'cancelled'=>'required|boolean'],
            'allocation'=>$cycle + ['journal'=>$id, 'cents'=>$money],
            'income_match', 'income_distinct'=>['income'=>$id, 'date'=>$day, 'journal'=>$id],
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
                str_contains($type, 'integer')=>is_int($value),
                str_contains($type, 'boolean')=>is_bool($value),
                default=>is_string($value) && !str_contains($value, "\0"),
            });
        }
        $fields = validator($input, $rules)->validate();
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
                        ($old['income'] === $fields['income'] && $old['date'] === $fields['date']),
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
        return array_map('array_values', (new self($g))->current());
    }

    private array $accounts = [];
    private array $bills = [];
    private array $journals = [];
    // Review is not settlement. Derive candidates from the same native rows
    // regardless of the order or channel through which they were entered.
    public static function depositReview(array $data): array
    {
        $review = $closed = $used = $distinct = [];
        foreach ($data['income_matches'] as $m) {
            $closed[$m['income']][$m['date']] = $used[$m['journal']] = true;
        }
        foreach ($data['income_distinct'] as $m) {
            $distinct[$m['journal']][$m['income']][$m['date']] = true;
        }
        $label = static fn($s) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)));
        foreach ($data['journals'] as $j) {
            if ($j['type'] !== 'Deposit' || isset($used[$j['id']]) || $j['currency'] !== 'USD') continue;
            $legs = array_column($j['legs'], 'cents', 'account');
            $posted = CarbonImmutable::parse($j['date'], 'UTC');
            foreach ($data['income'] as $inc) {
                $amount = $legs[$inc->account_id] ?? 0;
                if ($amount <= 0) continue;
                $sameName = $label($j['name']) === $label($inc->name);
                // A same-account receipt on the due date warrants a question even
                // when both the description and amount changed. For nearby dates
                // require corroboration from the amount or descriptor words.
                if (!$sameName && $amount !== $inc->cents && !self::occurs($j['date'], $inc->due, $inc->end, $inc->repeat)) {
                    $words = static fn($s) => preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY);
                    if (!array_intersect($words($j['name']), $words($inc->name))) continue;
                }
                // Include shifted postings without consuming another cycle.
                if ($inc->repeat === 'once') {
                    $day = $inc->due;
                    $distance = $posted->diffInDays(CarbonImmutable::parse($day, 'UTC'), true);
                    if (!$sameName && $distance > 3) continue;
                } else {
                    $day = null;
                    $window = $sameName ? ['weekly'=>6,'biweekly'=>13,'monthly'=>30][$inc->repeat] : 3;
                    for ($i=0; $i <= $window; ++$i) {
                        foreach ($i && $i <= 3 ? [-$i,$i] : [-$i] as $shift) {
                            $date = $posted->addDays($shift)->toDateString();
                            if (self::occurs($date, $inc->due, $inc->end, $inc->repeat)) {
                                $day = $date;
                                break 2;
                            }
                        }
                    }
                }
                if (!$day || isset($closed[$inc->id][$day]) || isset($distinct[$j['id']][$inc->id][$day])) continue;
                $review[] = ['income'=>$inc->id, 'date'=>$day, 'journal'=>$j['id']];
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
        if ($date < $start || ($end && $date > $end) || $skip < 0) {
            return false;
        }
        if ($repeat === 'once') {
            return $date === $start;
        }
        $anchor = CarbonImmutable::parse($start, 'UTC');
        $due = CarbonImmutable::parse($date, 'UTC');
        $days = ['daily'=>1, 'weekly'=>7, 'biweekly'=>14][$repeat] ?? null;
        if ($days) {
            return (int)$anchor->diffInDays($due) % ($days * (1 + $skip)) === 0;
        }
        $period = ['monthly'=>1, 'quarterly'=>3, 'half-year'=>6, 'yearly'=>12][$repeat] ?? null;
        $months = ($due->year - $anchor->year) * 12 + $due->month - $anchor->month;
        return $period && $months % ($period * (1 + $skip)) === 0
            && $anchor->addMonthsNoOverflow($months)->toDateString() === $date;
    }

    /** false = invalid; null = no posting; string = fingerprint of accepted native evidence. */
    private function validateLink(string $kind, array $f): string|false|null
    {
        if (isset($f['account']) && !$this->asset($f['account'], in_array($kind, ['card','statement'], true))) {
            return false;
        }
        if ($kind === 'statement' && isset($f['source']) && !$this->asset($f['source'])) {
            return false;
        }
        if ($kind === 'route' && !($this->asset($f['source']) && $this->asset($f['target']))) {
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
            if (!$inc || $inc->account_id !== $legs[1]->account_id || !self::occurs($f['date'], $inc->due, $inc->end_date, $inc->repeat)) {
                return false;
            }
        } elseif ($j->bill_id && (int)$j->bill_id !== $f['bill']) {
            return false;
        }
        $facts = [$j->id, $j->date->toDateString(), $j->description, $j->bill_id,
            $legs[0]->account_id, $legs[1]->account_id, $amount];
        if ($kind === 'income_distinct') {
            $facts[] = [$inc->name, $inc->cents, $inc->due, $inc->repeat, $inc->end_date];
        }
        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    private function validateTotals(array $state): void
    {
        $accounts = array_column($state['statements'], 'account');
        self::check(count($accounts) === count(array_unique($accounts)), 'Edit the existing current statement');
        $cards = $state['cards'];
        usort($cards, fn($a, $b)=>[$a['account'], $a['start']] <=> [$b['account'], $b['start']]);
        $previous = null;
        foreach ($cards as $card) {
            self::check(!$previous || $previous['account'] !== $card['account']
                || ($previous['end'] && $previous['end'] < $card['start']), 'Card periods overlap');
            $previous = $card;
        }
        $matched = $deposits = [];
        foreach ($state['income_matches'] as $m) {
            self::check(!isset($matched[$m['income']][$m['date']]) && !isset($deposits[$m['journal']]), 'Already matched');
            $matched[$m['income']][$m['date']] = $m['journal'];
            $deposits[$m['journal']] = true;
        }
        $distinct = [];
        foreach ($state['income_distinct'] as $m) {
            $key = $m['journal'].':'.$m['income'].':'.$m['date'];
            self::check(!isset($distinct[$key]) && ($matched[$m['income']][$m['date']] ?? null) !== $m['journal'], 'Conflicting deposit decision');
            $distinct[$key] = true;
        }
        $due = $remaining = $splits = [];
        foreach ($state['cycles'] as $c) {
            self::check(!isset($due[$c['bill']][$c['date']]), 'Duplicate cycle');
            $due[$c['bill']][$c['date']] = $c['cancelled'] ? 0 : $c['cents'];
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
