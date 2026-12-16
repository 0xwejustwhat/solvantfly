<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use Carbon\Carbon;
use FireflyIII\Models\TransactionCurrency;
use FireflyIII\Models\UserGroup;
use FireflyIII\Support\Facades\Steam;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Snapshot
{
    public static function read(UserGroup $group, TransactionCurrency $currency, array $input): array
    {
        return DB::transaction(static function () use ($group, $currency, $input): array {
            UserGroup::whereKey($group->id)->sharedLock()->firstOrFail();
            $latest = History::current($group->id);
            $revision = (int) ($input['revision'] ?? $latest);
            $revisions = History::revisions($group->id);
            if (!in_array($revision, $revisions, true)) {
                throw ValidationException::withMessages(['revision' => 'History unavailable.'])->status(404);
            }
            $asOf = $input['as_of'];
            $through = $input['through'];
            $out = [
                'revision' => $revision, 'revisions' => array_values(array_filter($revisions, static fn ($v) => $v <= $revision)),
                'as_of' => $asOf, 'through' => $through, 'timezone' => config('app.timezone'),
                'currency' => $currency->code, 'scale' => $currency->decimal_places,
                'occurrences' => [], 'allocations' => [], 'spending_periods' => [], 'agreements' => [],
                'review' => [], 'incomplete' => [], 'undated' => [], 'future_movements' => [],
            ];
            $rows = static fn (string $table): array => array_filter(History::rows($group->id, $revision, $table), static fn ($r) => null === ($r['deleted_at'] ?? null));
            foreach ($rows('account_meta') as $meta) {
                if ('currency_id' === $meta['name'] && !in_array((int) trim((string) $meta['data'], '"'), [0, $currency->id], true)) {
                    throw ValidationException::withMessages(['currency' => 'Mixed account currencies are unsupported.']);
                }
            }
            $journals = Positions::describe(
                $rows('accounts'), $rows('transaction_journals'), $rows('transactions'),
                DB::table('account_types')->pluck('type', 'id')->all(), DB::table('transaction_types')->pluck('type', 'id')->all(),
                $currency->id, $out,
            );
            if ($revision === $latest) {
                // Steam has no historical revision argument. Require agreement with native dated balances for live reads.
                $balances = Steam::accountsBalancesOptimized($group->accounts()->get(), Carbon::parse($asOf)->endOfDay(), $currency, false);
                foreach ($out['accounts'] as &$account) {
                    $native = $balances[$account['id']] ?? [];
                    $balance = Positions::minor((string) ($native[$currency->code] ?? $native['balance'] ?? '0'), $currency->decimal_places);
                    if ($balance !== $account['balance']) {
                        throw ValidationException::withMessages(['balance' => 'Native position differs from movement history.'])->status(409);
                    }
                    $account['balance'] = $balance;
                }
                unset($account);
            }
            $facts = Batch::facts($rows('sf_facts'));
            Checkpoint::render($facts, $journals, $asOf, $through, $out);
            Schedule::render($facts, $asOf, $through, $out);
            Settlement::render($facts, $journals, $asOf, $through, $out);
            Spending::render($group, $facts, $journals, $asOf, $through, $revision, $out);
            Agreement::render($facts, $asOf, $through, $out);

            return $out;
        });
    }
}
