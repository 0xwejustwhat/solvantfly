<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Enums\AccountTypeEnum as Type;
use FireflyIII\Models\UserGroup;
use FireflyIII\Support\Facades\Amount;
use Illuminate\Validation\ValidationException;

final class Spending
{
    public const TYPES = ['credit', 'refund'];

    private static function require(bool $valid, string $field): void
    {
        if (!$valid) {
            throw ValidationException::withMessages([$field => 'Invalid or conflicting spending data.']);
        }
    }

    public static function apply(UserGroup $group, array $cmd, array $facts): array
    {
        $ref = $cmd['ref'] ?? null;
        $kind = $cmd['type'];
        self::require(is_string($ref) && preg_match('/^[a-zA-Z0-9._:-]{1,255}$/D', $ref), 'ref');
        unset($cmd['type'], $cmd['ref']);
        $ids = 'credit' === $kind ? ['account_id'] : ['purchase_id', 'journal_id'];
        foreach ($ids as $key) {
            self::require(is_int($cmd[$key] ?? null) && $cmd[$key] > 0, $key);
        }
        if ('credit' === $kind) {
            self::require(!array_diff(array_keys($cmd), ['account_id', 'limit', 'reported_available']), 'credit');
            $cmd += ['limit' => null, 'reported_available' => null];
            foreach (['limit', 'reported_available'] as $field) {
                self::require(null === $cmd[$field] || (is_int($cmd[$field]) && $cmd[$field] >= 0), $field);
            }
            $account = $group->accounts()->find($cmd['account_id']);
            self::require($account && in_array($account->accountType->type, [Type::ASSET->value, Type::CREDITCARD->value,
                Type::DEBT->value, Type::LOAN->value, Type::LIABILITY_CREDIT->value], true), 'account_id');
            foreach ($facts as $fact) {
                if ('credit' === $fact['kind']) {
                    self::require(($fact['ref'] === $ref) === ($fact['data']['account_id'] === $cmd['account_id']), 'account_id');
                }
            }
        } else {
            self::require('refund' === $kind && 2 === count($cmd) && !isset($facts[$ref]), 'refund');
            self::validateRefund($group, $cmd, $facts);
        }

        return [compact('ref', 'kind') + ['data' => $cmd]];
    }

    private static function validateRefund(UserGroup $group, array $cmd, array $facts): void
    {
        $purchase = $cmd['purchase_id'];
        $deposits = [$cmd['journal_id']];
        foreach ($facts as $fact) {
            if ('refund' === $fact['kind']) {
                self::require($fact['data']['journal_id'] !== $cmd['journal_id'], 'journal_id');
                if ($fact['data']['purchase_id'] === $purchase) {
                    $deposits[] = $fact['data']['journal_id'];
                }
            }
        }
        $books = $group->transactionJournals()->with(['transactionType', 'transactions', 'budgets'])
            ->whereKey([$purchase, ...$deposits])->get()->keyBy('id');
        $original = $books->get($purchase);
        self::require($original && 'Withdrawal' === $original->transactionType->type && 1 === $original->budgets->count()
            && $original->budgets->first()->user_group_id === $group->id, 'purchase_id');
        $currency = Amount::getPrimaryCurrencyByUserGroup($group);
        $amount = static function ($journal) use ($currency): int {
            self::require(2 === $journal->transactions->count(), 'journal_id');
            $legs = [];
            foreach ($journal->transactions as $leg) {
                self::require($leg->transaction_currency_id === $currency->id, 'currency');
                $legs[] = Positions::minor($leg->amount, $currency->decimal_places);
            }
            self::require(!in_array(null, $legs, true) && 0 === array_sum($legs) && max($legs) > 0, 'journal_id');

            return max($legs);
        };
        $left = $amount($original);
        foreach ($deposits as $id) {
            $deposit = $books->get($id);
            if (!$deposit && $id !== $cmd['journal_id']) {
                continue; // An earlier refund was deleted natively.
            }
            self::require($deposit && 'Deposit' === $deposit->transactionType->type
                && $deposit->date->toDateString() >= $original->date->toDateString(), 'journal_id');
            $left -= $amount($deposit);
            self::require($left >= 0, 'journal_id');
        }
    }

    public static function render(UserGroup $group, array $facts, array $journals, string $asOf, string $through, int $revision, array &$out): void
    {
        $rows = static fn (string $table): array => array_filter(History::rows($group->id, $revision, $table),
            static fn ($row) => null === ($row['deleted_at'] ?? null));
        $budgets = array_column($rows('budgets'), 'name', 'id');
        $periods = $limits = $assigned = $purchases = [];
        foreach ($rows('budget_limits') as $limit) {
            $budget = $limit['budget_id'];
            $start = substr($limit['start_date'], 0, 10);
            $end = substr($limit['end_date'], 0, 10);
            if (!isset($budgets[$budget]) || $start > $through) {
                continue;
            }
            // Currency codes and scale are pinned installation metadata, not current budget preferences.
            $currency ??= $out['currency_id'] ?? Amount::getTransactionCurrencyByCode($out['currency'])->id;
            $expected = Positions::minor((string) $limit['amount'], $out['scale']);
            self::require($currency === $limit['transaction_currency_id'] && null !== $expected && $expected >= 0, 'budget_limit');
            $id = $limit['id'];
            $limits[$budget][] = $id;
            $periods[$id] = [
                'id' => $id, 'budget_id' => $budget, 'name' => $budgets[$budget], 'start' => $start, 'end' => $end,
                'expected' => $expected, 'gross' => 0, 'refunded' => 0, 'expired' => $end < $asOf, 'journal_ids' => [],
            ];
        }
        foreach ($rows('budget_transaction_journal') as $pivot) {
            if (isset($budgets[$pivot['budget_id']])) {
                $assigned[$pivot['transaction_journal_id']][$pivot['budget_id']] = true;
            }
        }
        $accounts = array_column($out['accounts'], null, 'id');
        $settled = array_column($out['allocations'] ?? [], 'journal_id', 'journal_id');
        foreach ($assigned as $id => $links) {
            $journal = $journals[$id] ?? null;
            if (!$journal || 'withdrawal' !== strtolower($journal['type']) || $journal['date'] > $asOf || isset($settled[$id])
                || isset($accounts[$journal['destination_id']]) && Type::EXPENSE->value !== ($accounts[$journal['destination_id']]['type'] ?? null)) {
                continue;
            }
            $matches = [];
            foreach (array_keys($links) as $budget) {
                foreach ($limits[$budget] ?? [] as $limit) {
                    if ($periods[$limit]['start'] <= $journal['date'] && $journal['date'] <= $periods[$limit]['end']) {
                        $matches[] = $limit;
                    }
                }
            }
            if (1 !== count($matches)) {
                $out['review'][] = ['journal_id' => $id, 'reason' => 'unresolved_spending_period'];
                continue;
            }
            $period = $purchases[$id] = $matches[0];
            $periods[$period]['journal_ids'][] = $id;
            $periods[$period]['gross'] += $journal['amount'];
            self::require(is_int($periods[$period]['gross']), 'gross');
        }
        $out['credit'] = $out['refunds'] = [];
        self::relationships($facts, $accounts, $journals, $asOf, $purchases, $periods, $out);
        foreach ($periods as $period) {
            $period['spent'] = $period['gross'] - $period['refunded'];
            $period['variance'] = $period['spent'] - $period['expected'];
            $period['remaining'] = $period['expired'] ? 0 : max(0, -$period['variance']);
            $out['spending_periods'][] = $period;
        }
        $out['spending_periods'] ??= [];
    }

    private static function relationships(array $facts, array $accounts, array $journals, string $asOf, array $purchases, array &$periods, array &$out): void
    {
        $returned = [];
        foreach ($facts as $fact) {
            $ref = $fact['ref'];
            $data = $fact['data'];
            if ('credit' === $fact['kind']) {
                $balance = $accounts[$data['account_id']]['balance'] ?? null;
                if (null === $balance) {
                    $out['review'][] = ['ref' => $ref, 'reason' => 'missing_credit_account'];
                    continue;
                }
                $debt = max(0, -$balance);
                self::require(is_int($debt), 'debt');
                $available = null === $data['limit'] ? null : max(0, $data['limit'] - $debt);
                $out['credit'][] = compact('ref', 'balance', 'debt', 'available') + $data;
            } elseif ('refund' === $fact['kind']) {
                $purchase = $data['purchase_id'];
                $deposit = $journals[$data['journal_id']] ?? null;
                if ($deposit && $deposit['date'] > $asOf) {
                    continue;
                }
                $period = $purchases[$purchase] ?? null;
                $restored = false;
                if (null === $period || !$deposit || 'deposit' !== strtolower($deposit['type'])
                    || $deposit['date'] < $journals[$purchase]['date'] || $deposit['amount'] <= 0
                    || $deposit['amount'] > $journals[$purchase]['amount'] - ($returned[$purchase] ?? 0)) {
                    $out['review'][] = ['ref' => $ref, 'reason' => 'unresolved_refund'] + $data;
                } else {
                    $returned[$purchase] = ($returned[$purchase] ?? 0) + $deposit['amount'];
                    // A subsequent read after expiry must preserve the original in-period net spend.
                    if ($deposit['date'] <= $periods[$period]['end']) {
                        $periods[$period]['refunded'] += $deposit['amount'];
                        $restored = true;
                    }
                }
                $out['refunds'][] = compact('ref', 'restored') + $data + ['date' => $deposit['date'] ?? null, 'amount' => $deposit['amount'] ?? null];
            }
        }
    }
}
