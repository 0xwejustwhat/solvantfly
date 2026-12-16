<?php

declare(strict_types=1);

namespace FireflyIII\Api\V1\Controllers;

use Carbon\CarbonImmutable;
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
        $fields = match ($request->input('kind')) {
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
            'observation' => [
                'date' => 'required|date_format:Y-m-d', 'checking' => 'required|integer|min:1', 'liability' => 'required|integer|min:1',
            ],
            'payment' => ['replaces' => 'sometimes|required|string', 'date' => 'required|date_format:Y-m-d', 'applications' => 'required|array|min:1|max:50'],
            default => [],
        };
        $cmd = $request->validate([
            'source' => ['required', 'string', 'regex:/^[a-z][a-z0-9._:-]{0,99}$/D'],
            'kind' => 'required|in:expectation,invoice,payment,observation',
            'cents' => 'required|integer|min:1|max:999999999',
        ] + $fields);
        $this->ensure(!array_diff_key($request->all(), $cmd) && is_int($cmd['cents']), 422);

        foreach (['checking', 'expense', 'liability', 'budget'] as $field) {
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
                $this->ensure($cmd === array_diff_key($events[$source], array_flip(['currency', 'journal_id', 'group_id', 'matched', 'candidates'])), 409);

                return ['data' => $events[$source]];
            }
            $events = $this->active($events);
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
                'expectation' => $this->expectation($group, $cmd),
                'invoice' => $this->invoice($group, $events, $cmd),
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
            $bill = $invoice ? $event : $events[array_key_first($event['applications'])];
            $plan = $events[$bill['expectation']];
            $this->ensure($journal->budgets->modelKeys() === ($invoice ? [$plan['budget']] : []), 409);
            $legs = $journal->transactions;
            $this->ensure(2 === $legs->count(), 409);
            $expected = [
                $plan[$invoice ? 'liability' : 'checking'] => -$event['cents'],
                $plan[$invoice ? 'expense' : 'liability'] => $event['cents'],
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
        return array_diff_key($events, array_flip(array_column($events, 'replaces')));
    }

    private function observe(UserGroup $group, array $events, array $cmd): array
    {
        $this->ensure($group->accounts()->whereIn('id', [$cmd['checking'], $cmd['liability']])->count() === 2, 422);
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
        $match = 1 === count($matches) && !in_array($matches[0], array_column($events, 'matched'), true) ? $matches[0] : null;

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
            foreach ($events as $key => $event) {
                if ('observation' === $event['kind'] && !isset($events[$event['matched']])) {
                    $unresolved[] = $key;
                }
            }
            $end = CarbonImmutable::parse($day)->addDays(89);
            $occurrences = [];
            $checking = $debts = [];
            foreach ($events as $key => $plan) {
                if ('expectation' !== $plan['kind']) {
                    continue;
                }
                $checking[$plan['checking']] ??= $this->balance($group, $plan['checking'], $day);
                $debts[$plan['liability']] ??= -$this->balance($group, $plan['liability'], $day);
                $first = CarbonImmutable::parse($plan['due']);
                for ($i = 0; ($due = $first->addMonthsNoOverflow($i)) <= $end; ++$i) {
                    $left = $plan['cents'];
                    $source = null;
                    foreach ($events as $event) {
                        if (($event['expectation'] ?? null) === $key && $event['due'] === $due->toDateString() && $event['date'] <= $day) {
                            $left = $this->remaining($event, $events, $day);
                            $source = $event['source'];
                        }
                    }
                    if ($left > 0) {
                        $occurrences[] = ['expectation' => $key, 'invoice' => $source, 'due' => $due->toDateString(), 'remaining_cents' => $left];
                    }
                }
            }

            return ['data' => [
                'as_of' => $day, 'checking_cents' => array_sum($checking), 'debt_cents' => array_sum($debts),
                'occurrences' => $occurrences, 'events' => array_values($history), 'unresolved' => $unresolved,
            ]];
        });
    }
}
