<?php

declare(strict_types=1);

namespace FireflyIII\Api\V1\Controllers;

use Carbon\CarbonImmutable;
use FireflyIII\Enums\AutoBudgetType;
use FireflyIII\Repositories\Budget\OperationsRepositoryInterface;
use FireflyIII\Api\V1\Requests\Models\Transaction\StoreRequest;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FireflyIII\Enums\AccountTypeEnum;
use FireflyIII\Enums\UserRoleEnum;
use FireflyIII\Models\UserGroup;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PayableController extends Controller
{
    protected array $acceptedRoles = [UserRoleEnum::MANAGE_TRANSACTIONS];

    private function ensure(bool $valid, int $status): void
    {
        if (!$valid) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'payable' => 409 === $status ? 'Conflicting source or ledger state.' : 'Invalid account, occurrence or application.',
            ])->status($status);
        }
    }

    private function events(UserGroup $group): array
    {
        $events = [];
        foreach (DB::table('payable_events')->where('user_group_id', $group->id)->orderBy('id')->get() as $row) {
            $events[$row->source] = json_decode($row->command, true, flags: JSON_THROW_ON_ERROR)
                + json_decode($row->receipt, true, flags: JSON_THROW_ON_ERROR);
        }

        return $events;
    }

    public function store(Request $request): array
    {
        $group = $this->validateUserGroup($request);
        $reference = ['observation' => 'required|string', 'previous' => 'required|string'];
        $debit = ['date' => 'required|date_format:Y-m-d', 'checking' => 'required|integer|min:1', 'liability' => 'required|integer|min:1'];
        $fields = match ($request->input('kind')) {
            'spending' => ['budget' => 'required|integer|min:1', 'due' => 'required|date_format:Y-m-d'],
            'schedule' => [
                'checking' => 'required|integer|min:1', 'counterparty' => 'required|integer|min:1',
                'due' => 'required|date_format:Y-m-d', 'cadence' => 'required|in:monthly,fortnightly',
                'count' => 'sometimes|required|integer|min:1|max:1200',
            ],
            'receipt' => [
                'schedule' => 'required|string', 'date' => 'required|date_format:Y-m-d', 'due' => 'required|date_format:Y-m-d',
                'native_group' => 'required|integer|min:1', 'native_journal' => 'required|integer|min:1',
            ],
            'unlink' => ['link' => 'required|string'],
            'execution' => ['schedule' => 'required|string', 'date' => 'required|date_format:Y-m-d'],
            'cash', 'credit' => ['account' => 'required|integer|min:1'],
            'expectation' => [
                'due' => 'required|date_format:Y-m-d',
                'checking' => 'required|integer|min:1',
                'liability' => 'required|integer|min:1',
                'expense' => 'required|integer|min:1',
                'budget' => 'required|integer|min:1',
            ],
            'invoice' => [
                'expectation' => 'required|string', 'due' => 'required|date_format:Y-m-d',
                'date' => 'required|date_format:Y-m-d',
            ],
            'observation' => $debit,
            'revision' => $reference + $debit,
            'confirmation' => $reference + ['payment' => 'required|string'],
            'removal', 'release' => $reference,
            'payment' => ['replaces' => 'sometimes|required|string', 'date' => 'required|date_format:Y-m-d', 'applications' => 'required|array|min:1|max:50'],
            default => [],
        };
        $cmd = $request->validate([
            'source' => ['required', 'string', 'regex:/^[a-z][a-z0-9._:-]{0,99}$/D'],
            'kind' => 'required|in:expectation,invoice,payment,observation,revision,confirmation,removal,release,cash,credit,schedule,execution,receipt,unlink,spending',
            'cents' => in_array($request->input('kind'), ['cash', 'spending', 'confirmation', 'removal', 'release', 'unlink'], true) ? 'missing' : 'required|integer|min:1|max:999999999',
        ] + $fields);
        $this->ensure(!array_diff_key($request->all(), $cmd) && is_int($cmd['cents'] ?? 0), 422);

        foreach (['native_group', 'native_journal', 'count', 'counterparty', 'account', 'checking', 'expense', 'liability', 'budget'] as $field) {
            $this->ensure(!isset($cmd[$field]) || is_int($cmd[$field]), 422);
        }
        if (isset($cmd['applications'])) {
            ksort($cmd['applications']);
        }

        return DB::transaction(function () use ($group, $cmd): array {
            UserGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $events = $this->events($group);
            $source = $cmd['source'];
            if (isset($events[$source])) {
                $this->ensure($cmd === array_diff_key($events[$source], array_flip(['currency', 'journal_id', 'group_id', 'matched', 'candidates', 'posting'])), 409);

                return ['data' => $events[$source]];
            }
            $events = $this->active($events);
            if ('unlink' === $cmd['kind']) {
                $this->ensure('receipt' === ($events[$cmd['link']]['kind'] ?? null), 409);
                unset($events[$cmd['link']]);
            }
            $this->verifyJournals($group, $events);
            if (isset($cmd['replaces'])) {
                $old = $events[$cmd['replaces']] ?? null;
                $this->ensure('payment' === ($old['kind'] ?? null), 409);
                unset($events[$cmd['replaces']]);
                $native = $group->transactionGroups()->findOrFail($old['group_id']);
                $this->ensure($native->transactionJournals()->sole()->id === $old['journal_id'], 409);
                $this->repository($group)->destroy($native);
            }
            $receipt = match ($cmd['kind']) {
                'spending' => $this->registerSpending($group, $events, $cmd),
                'schedule' => $this->schedule($group, $cmd),
                'unlink' => [],
                'execution', 'receipt' => $this->execution($group, $events, $cmd),
                'cash', 'credit' => $this->registerAccount($group, $events, $cmd),
                'expectation' => $this->expectation($group, $cmd),
                'invoice' => $this->invoice($group, $events, $cmd),
                'confirmation', 'revision', 'removal', 'release' => $this->review($group, $events, $cmd),
                'observation' => $this->observe($group, $events, $cmd),
                'payment' => $this->payment($group, $events, $cmd),
            };
            DB::table('payable_events')->insert([
                'user_group_id' => $group->id, 'source' => $source,
                'command' => json_encode($cmd, JSON_THROW_ON_ERROR),
                'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
            ]);

            return ['data' => $cmd + $receipt];
        });
    }

    private function weeklyBudget(UserGroup $group, array $cmd): array
    {
        $budget = $group->budgets()->find($cmd['budget']);
        $rule = $budget?->autoBudgets()->first();
        $this->ensure($budget?->active && $rule && 'weekly' === $rule->period
            && (int) $rule->auto_budget_type === AutoBudgetType::AUTO_BUDGET_RESET->value
            && $rule->transaction_currency_id === $this->primaryCurrency->id && 2 === $this->primaryCurrency->decimal_places
            && CarbonImmutable::parse($cmd['due'])->isMonday(), 422);

        return [$budget, (int) bcmul((string) $rule->amount, '100', 0)];
    }

    private function spending(UserGroup $group, array $plan, string $day, CarbonImmutable $end): array
    {
        [$budget, $amount] = $this->weeklyBudget($group, $plan);
        $ops = app(OperationsRepositoryInterface::class);
        $ops->setUser(auth()->user());
        $ops->setUserGroup($group);
        $today = CarbonImmutable::parse($day);
        $start = max(CarbonImmutable::parse($plan['due']), $today->startOfWeek(1));
        $rows = [];
        for (; $start->addDays(6) <= $end; $start = $start->addWeek()) {
            $spent = 0;
            if ($start <= $today) {
                $totals = $ops->sumExpenses($start->toMutable(), $today->endOfDay()->toMutable(), null, collect([$budget]), $this->primaryCurrency);
                foreach ($totals as $total) {
                    $spent -= (int) bcmul((string) $total['sum'], '100', 0);
                }
            }
            $rows[] = ['budget' => $budget->id, 'due' => $start->addDays(6)->toDateString(),
                'limit_cents' => $amount, 'spent_cents' => $spent, 'remaining_cents' => max(0, $amount - $spent)];
        }

        return $rows;
    }

    private function registerSpending(UserGroup $group, array $events, array $cmd): array
    {
        $this->weeklyBudget($group, $cmd);
        $this->ensure(!in_array($cmd['budget'], array_column($events, 'budget'), true), 409);

        return ['currency' => $this->primaryCurrency->code];
    }

    private function schedule(UserGroup $group, array $cmd): array
    {
        $this->asset($group, $cmd['checking'], false);
        $other = $group->accounts()->find($cmd['counterparty']);
        $this->ensure($other && $other->active, 422);
        $type = match ($other->accountType->type) {
            AccountTypeEnum::REVENUE->value => 'deposit',
            AccountTypeEnum::EXPENSE->value, AccountTypeEnum::DEBT->value => 'withdrawal',
            AccountTypeEnum::ASSET->value => 'transfer',
            default => null,
        };
        $this->ensure(null !== $type, 422);
        if ('transfer' === $type) {
            $this->asset($group, $other->id, true);
        }
        if (AccountTypeEnum::DEBT->value === $other->accountType->type) {
            $repo = app(AccountRepositoryInterface::class);
            $repo->setUser(auth()->user());
            $repo->setUserGroup($group);
            $this->ensure($repo->getAccountCurrency($other)?->id === $this->primaryCurrency->id, 422);
        }

        return ['currency' => $this->primaryCurrency->code, 'posting' => $type];
    }

    private function dates(array $plan, CarbonImmutable $end): \Generator
    {
        $first = CarbonImmutable::parse($plan['due']);
        for ($i = 0; $i < ($plan['count'] ?? PHP_INT_MAX); ++$i) {
            $due = 'fortnightly' === ($plan['cadence'] ?? null) ? $first->addDays(14 * $i) : $first->addMonthsNoOverflow($i);
            if ($due > $end) {
                break;
            }
            yield $due->toDateString();
        }
    }

    private function execution(UserGroup $group, array $events, array $cmd): array
    {
        $plan = $events[$cmd['schedule']] ?? null;
        $link = 'receipt' === $cmd['kind'];
        $due = $cmd['due'] ?? $cmd['date'];
        $this->ensure('schedule' === ($plan['kind'] ?? null), 422);
        $this->ensure($link ? 'deposit' === $plan['posting'] : $cmd['cents'] === $plan['cents'], 422);
        $this->ensure($this->schedule($group, $plan) === ['currency' => $plan['currency'], 'posting' => $plan['posting']], 409);
        $this->ensure(in_array($due, iterator_to_array($this->dates($plan, CarbonImmutable::parse($due))), true), 422);
        foreach ($events as $event) {
            $this->ensure(($event['schedule'] ?? null) !== $cmd['schedule'] || ($event['due'] ?? $event['date']) !== $due, 409);
        }
        if ($link) {
            $this->ensure(!in_array($cmd['native_journal'], array_column($events, 'journal_id'), true), 409);
            $receipt = ['journal_id' => $cmd['native_journal'], 'group_id' => $cmd['native_group']];
            $this->verifyJournals($group, [$cmd['schedule'] => $plan, $cmd['source'] => $cmd + $receipt]);

            return $receipt;
        }
        [$from, $to] = $this->accounts($plan);

        return $this->storeJournal($group, [
            'type' => $plan['posting'], 'date' => $cmd['date'], 'currency_code' => $plan['currency'],
            'amount' => bcdiv((string) $cmd['cents'], '100', 2), 'source_id' => $from, 'destination_id' => $to,
            'description' => $cmd['schedule'].' '.$cmd['date'], 'external_id' => $cmd['source'],
        ]);
    }

    private function accounts(array $plan): array
    {
        return 'deposit' === $plan['posting'] ? [$plan['counterparty'], $plan['checking']] : [$plan['checking'], $plan['counterparty']];
    }

    private function asset(UserGroup $group, int $id, bool $card): void
    {
        $repo = app(AccountRepositoryInterface::class);
        $repo->setUser(auth()->user());
        $repo->setUserGroup($group);
        $account = $group->accounts()->find($id);
        $this->ensure($account && $account->active && AccountTypeEnum::ASSET->value === $account->accountType->type
            && $this->primaryCurrency->decimal_places === 2 && $repo->getAccountCurrency($account)?->id === $this->primaryCurrency->id
            && ('ccAsset' === $repo->getMetaValue($account, 'account_role')) === $card, 422);
    }

    private function registerAccount(UserGroup $group, array $events, array $cmd): array
    {
        $this->asset($group, $cmd['account'], 'credit' === $cmd['kind']);
        $this->ensure(!in_array($cmd['account'], array_column($events, 'account'), true), 409);

        return ['currency' => $this->primaryCurrency->code];
    }

    private function expectation(UserGroup $group, array $cmd): array
    {
        $repo = app(AccountRepositoryInterface::class);
        $repo->setUser(auth()->user());
        $repo->setUserGroup($group);
        $this->ensure($this->primaryCurrency->decimal_places === 2, 422);
        foreach (['checking' => AccountTypeEnum::ASSET, 'expense' => AccountTypeEnum::EXPENSE, 'liability' => AccountTypeEnum::DEBT] as $key => $type) {
            $account = $group->accounts()->find($cmd[$key]);
            $this->ensure($account && $account->active && $account->accountType->type === $type->value, 422);
            if ('expense' !== $key) {
                $this->ensure($repo->getAccountCurrency($account)?->id === $this->primaryCurrency->id, 422);
            }
        }
        $this->ensure($group->budgets()->whereKey($cmd['budget'])->exists(), 422);

        return ['currency' => $this->primaryCurrency->code];
    }

    private function invoice(UserGroup $group, array $events, array $cmd): array
    {
        $plan = $events[$cmd['expectation']] ?? null;
        $this->ensure('expectation' === ($plan['kind'] ?? null), 422);
        $first = CarbonImmutable::parse($plan['due']);
        $due = CarbonImmutable::parse($cmd['due']);
        $months = ($due->year - $first->year) * 12 + $due->month - $first->month;
        $this->ensure($months >= 0 && $first->addMonthsNoOverflow($months)->equalTo($due), 422);
        foreach ($events as $event) {
            $this->ensure(($event['expectation'] ?? null) !== $plan['source'] || $event['due'] !== $cmd['due'], 409);
        }

        return $this->post($group, $plan, $cmd);
    }

    private function remaining(array $invoice, array $events, string $day): int
    {
        $left = $invoice['cents'];
        foreach ($events as $event) {
            if ('payment' === $event['kind'] && $event['date'] <= $day) {
                $left -= $event['applications'][$invoice['source']] ?? 0;
            }
        }

        return $left;
    }

    // A native edit must not silently preserve an obsolete application.
    private function verifyJournals(UserGroup $group, array $events): void
    {
        $groups = $group->transactionGroups()->whereIn('id', array_column($events, 'group_id'))
            ->with(['transactionJournals.transactions', 'transactionJournals.budgets'])->get()->keyBy('id');
        foreach ($events as $event) {
            if (!isset($event['journal_id'])) {
                continue;
            }
            $journals = $groups->get($event['group_id'])?->transactionJournals;
            $this->ensure(1 === $journals?->count(), 409);
            $journal = $journals->first();
            $this->ensure($journal->id === $event['journal_id'] && $journal->date->toDateString() === $event['date'], 409);
            $invoice = 'invoice' === $event['kind'];
            if (in_array($event['kind'], ['execution', 'receipt'], true)) {
                $plan = $events[$event['schedule']];
                [$from, $to] = $this->accounts($plan);
            } else {
                $bill = $invoice ? $event : $events[array_key_first($event['applications'])];
                $plan = $events[$bill['expectation']];
                $from = $plan[$invoice ? 'liability' : 'checking'];
                $to = $plan[$invoice ? 'expense' : 'liability'];
            }
            $this->ensure($journal->budgets->modelKeys() === ($invoice ? [$plan['budget']] : []), 409);
            $legs = $journal->transactions;
            $this->ensure(2 === $legs->count(), 409);
            $expected = [
                $from => -$event['cents'],
                $to => $event['cents'],
            ];
            foreach ($expected as $id => $cents) {
                $leg = $legs->firstWhere('account_id', $id);
                $this->ensure($leg?->transaction_currency_id === $this->primaryCurrency->id
                    && 0 === bccomp((string) $leg->amount, bcdiv((string) $cents, '100', 2), 12), 409);
            }
        }
    }

    private function active(array $events): array
    {
        return array_diff_key($events, array_flip(array_column($events, 'replaces')), array_flip(array_column($events, 'link')));
    }

    // Fold receipts in insertion order. Never infer a new claim from changed facts.
    private function evidence(array $events): array
    {
        $rows = [];
        foreach ($events as $key => $event) {
            $kind = $event['kind'];
            if ('observation' === $kind) {
                $rows[$key] = ['observation' => $key, 'head' => $key, 'removed' => false, 'matched' => $event['matched']];
            } elseif (isset($event['observation'])) {
                $id = $event['observation'];
                $rows[$id]['head'] = $key;
                $rows[$id]['removed'] = 'removal' === $kind;
                $rows[$id]['matched'] = $event['payment'] ?? null;
            } else {
                continue;
            }
            if (in_array($kind, ['observation', 'revision'], true)) {
                $id = $event['observation'] ?? $key;
                $rows[$id] = array_replace($rows[$id], array_intersect_key($event, array_flip(['date', 'checking', 'liability', 'cents'])));
            }
        }
        foreach ($rows as $id => $row) {
            $rows[$id]['candidates'] = $row['removed'] ? [] : $this->candidates($events, $row);
            if (!in_array($row['matched'], $rows[$id]['candidates'], true)) {
                $rows[$id]['matched'] = null;
            }
        }

        return $rows;
    }

    private function review(UserGroup $group, array $events, array $cmd): array
    {
        $rows = $this->evidence($events);
        $row = $rows[$cmd['observation']] ?? null;
        $this->ensure($row && $row['head'] === $cmd['previous'], 409);
        if ('revision' === $cmd['kind']) {
            $this->validateDebit($group, $cmd);
        } else {
            $this->ensure(!$row['removed'], 409);
            if ('confirmation' === $cmd['kind']) {
                $this->ensure(in_array($cmd['payment'], $row['candidates'], true)
                    && !in_array($cmd['payment'], array_column($rows, 'matched'), true), 409);
            }
            if ('release' === $cmd['kind']) {
                $this->ensure(null !== $row['matched'], 409);
            }
        }

        return [];
    }

    private function validateDebit(UserGroup $group, array $cmd): void
    {
        $this->ensure($group->accounts()->whereIn('id', [$cmd['checking'], $cmd['liability']])->count() === 2, 422);
    }

    private function candidates(array $events, array $cmd): array
    {
        $matches = [];
        foreach ($events as $key => $payment) {
            if ('payment' !== $payment['kind'] || $payment['cents'] !== $cmd['cents'] || $payment['date'] !== $cmd['date']) {
                continue;
            }
            $invoice = $events[array_key_first($payment['applications'])];
            $plan = $events[$invoice['expectation']];
            if ($plan['checking'] === $cmd['checking'] && $plan['liability'] === $cmd['liability']) {
                $matches[] = $key;
            }
        }

        return $matches;
    }

    private function observe(UserGroup $group, array $events, array $cmd): array
    {
        $this->validateDebit($group, $cmd);
        $matches = $this->candidates($events, $cmd);
        $match = 1 === count($matches) && !in_array($matches[0], array_column($this->evidence($events), 'matched'), true) ? $matches[0] : null;

        return ['matched' => $match, 'candidates' => $matches];
    }

    private function payment(UserGroup $group, array $events, array $cmd): array
    {
        $plan = null;
        $total = 0;
        foreach ($cmd['applications'] as $key => $amount) {
            $invoice = $events[$key] ?? null;
            $this->ensure('invoice' === ($invoice['kind'] ?? null) && $invoice['date'] <= $cmd['date'], 422);
            $this->ensure(is_int($amount) && $amount > 0 && $amount <= $this->remaining($invoice, $events, '9999-12-31'), 422);
            $plan ??= $events[$invoice['expectation']];
            $this->ensure($invoice['expectation'] === $plan['source'], 422);
            $total += $amount;
        }
        $this->ensure($total === $cmd['cents'], 422);

        return $this->post($group, $plan, $cmd);
    }

    private function repository(UserGroup $group): TransactionGroupRepositoryInterface
    {
        $repo = app(TransactionGroupRepositoryInterface::class);
        $repo->setUser(auth()->user());
        $repo->setUserGroup($group);

        return $repo;
    }

    private function post(UserGroup $group, array $plan, array $cmd): array
    {
        $this->ensure($this->expectation($group, $plan)['currency'] === $plan['currency'], 409);
        $invoice = 'invoice' === $cmd['kind'];
        $row = [
            'type' => 'withdrawal', 'date' => $cmd['date'],
            'currency_code' => $plan['currency'], 'amount' => bcdiv((string) $cmd['cents'], '100', 2),
            'source_id' => $invoice ? $plan['liability'] : $plan['checking'],
            'destination_id' => $invoice ? $plan['expense'] : $plan['liability'],
            'description' => $cmd['kind'].' '.$cmd['source'], 'external_id' => $cmd['source'],
        ];
        if ($invoice) {
            $row['budget_id'] = $plan['budget'];
            $row['due_date'] = $cmd['due'];
        }

        return $this->storeJournal($group, $row);
    }

    private function storeJournal(UserGroup $group, array $row): array
    {
        // Use the native API normalizer, not client-supplied journal fields.
        $input = StoreRequest::create('/', 'POST', ['transactions' => [$row], 'apply_rules' => false, 'fire_webhooks' => false]);
        $repo = $this->repository($group);
        $result = $repo->store($input->getAll() + ['user' => auth()->user(), 'user_group' => $group]);

        return ['group_id' => $result->id, 'journal_id' => $result->transactionJournals()->sole()->id];
    }

    private function balance(UserGroup $group, int $account, string $day): int
    {
        $rows = $group->accounts()->findOrFail($account)->transactions()
            ->whereHas('transactionJournal', fn ($query) => $query->whereDate('date', '<=', $day))->get();
        $sum = '0';
        foreach ($rows as $row) {
            $this->ensure($row->transaction_currency_id === $this->primaryCurrency->id, 409);
            $sum = bcadd($sum, (string) $row->amount, 12);
        }

        return (int) bcmul($sum, '100', 0);
    }

    public function snapshot(Request $request): array
    {
        $group = $this->validateUserGroup($request);
        $day = $request->validate(['as_of' => 'required|date_format:Y-m-d'])['as_of'];

        return DB::transaction(function () use ($group, $day): array {
            UserGroup::whereKey($group->id)->sharedLock()->firstOrFail();
            $events = $this->events($group);
            $history = $events;
            $events = $this->active($events);
            $this->verifyJournals($group, $events);
            $unresolved = [];
            $evidence = $this->evidence($events);
            foreach ($evidence as $key => $row) {
                if (!$row['removed'] && null === $row['matched']) {
                    $unresolved[] = $key;
                }
            }
            $end = CarbonImmutable::parse($day)->addDays(89);
            $cash = $cardDebt = $limit = 0;
            $occurrences = $income = $executed = $spending = [];
            foreach ($events as $event) {
                if (in_array($event['kind'], ['execution', 'receipt'], true) && $event['date'] <= $day) {
                    $executed[$event['schedule']][$event['due'] ?? $event['date']] = true;
                }
            }
            $checking = $debts = [];
            foreach ($events as $key => $plan) {
                if ('spending' === $plan['kind']) {
                    array_push($spending, ...$this->spending($group, $plan, $day, $end));
                }
                if ('cash' === $plan['kind']) {
                    $cash += $this->balance($group, $plan['account'], $day);
                }
                if ('credit' === $plan['kind']) {
                    $cardDebt -= $this->balance($group, $plan['account'], $day);
                    $limit += $plan['cents'];
                }
                if ('schedule' === $plan['kind']) {
                    $checking[$plan['checking']] ??= $this->balance($group, $plan['checking'], $day);
                    foreach ($this->dates($plan, $end) as $due) {
                        if (isset($executed[$key][$due])) {
                            continue;
                        }
                        $row = ['schedule' => $key, 'due' => $due];
                        if ('deposit' === $plan['posting']) {
                            $income[] = $row + ['cents' => $plan['cents']];
                        } else {
                            $occurrences[] = $row + ['remaining_cents' => $plan['cents']];
                        }
                    }
                }
                if ('expectation' !== $plan['kind']) {
                    continue;
                }
                $checking[$plan['checking']] ??= $this->balance($group, $plan['checking'], $day);
                $debts[$plan['liability']] ??= -$this->balance($group, $plan['liability'], $day);
                foreach ($this->dates($plan, $end) as $due) {
                    $left = $plan['cents'];
                    $source = null;
                    foreach ($events as $event) {
                        if (($event['expectation'] ?? null) === $key && $event['due'] === $due && $event['date'] <= $day) {
                            $left = $this->remaining($event, $events, $day);
                            $source = $event['source'];
                        }
                    }
                    if ($left > 0) {
                        $occurrences[] = ['expectation' => $key, 'invoice' => $source, 'due' => $due, 'remaining_cents' => $left];
                    }
                }
            }

            return ['data' => [
                'as_of' => $day, 'checking_cents' => array_sum($checking), 'debt_cents' => array_sum($debts),
                'cash_cents' => $cash, 'card_debt_cents' => $cardDebt, 'available_credit_cents' => $limit - $cardDebt,
                'income' => $income, 'spending' => $spending,
                'occurrences' => $occurrences, 'events' => array_values($history), 'unresolved' => $unresolved,
                'evidence' => array_values($evidence),
            ]];
        });
    }
}
