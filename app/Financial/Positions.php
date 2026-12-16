<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use Illuminate\Validation\ValidationException;

/** Read native signed legs, never infer an account position from allocations. */
final class Positions
{
    public static function minor(string $amount, int $scale): ?int
    {
        $units = bcmul($amount, '1'.str_repeat('0', $scale), 32);
        $integer = (int) bcadd($units, '0', 0);

        return 0 === bccomp((string) $integer, $units, 32) ? $integer : null;
    }

    public static function describe(array $accounts, array $books, array $legs, array $types, array $actions, int $currency, array &$out): array
    {
        $positions = $pairs = $journals = [];
        $books = array_column($books, null, 'id');
        foreach ($accounts as $account) {
            $id = $account['id'];
            $basis = self::minor((string) ($account['virtual_balance'] ?? '0'), $out['scale']);
            $positions[$id] = [
                'id' => $id, 'name' => $account['name'], 'active' => (bool) $account['active'],
                'type' => $types[$account['account_type_id']], 'currency' => $out['currency'],
                'opening_basis' => 'native_virtual_balance', 'opening' => $basis, 'balance' => $basis,
                'reconciliation_cutoff' => null, 'movement_ids' => [], 'reconciled_leg_ids' => [],
            ];
        }
        foreach ($legs as $leg) {
            $id = $leg['account_id'];
            $journal = $leg['transaction_journal_id'];
            if (!isset($positions[$id], $books[$journal])) {
                continue;
            }
            $amount = self::minor((string) $leg['amount'], $out['scale']);
            if (null === $amount || $currency !== $leg['transaction_currency_id']) {
                throw ValidationException::withMessages(['currency' => 'Unsupported currency or fractional minor unit.']);
            }
            $pairs[$journal][] = [$id, $amount];
            if (substr($books[$journal]['date'], 0, 10) <= $out['as_of']) {
                $positions[$id]['balance'] += $amount;
                $positions[$id]['movement_ids'][] = $journal;
                if ($leg['reconciled'] ?? false) {
                    $positions[$id]['reconciled_leg_ids'][] = $leg['id'];
                }
            }
        }
        foreach ($pairs as $id => $pair) {
            $book = $books[$id];
            if (2 !== count($pair) || 0 !== $pair[0][1] + $pair[1][1]) {
                throw ValidationException::withMessages(['journal' => 'Incomplete native journal.'])->status(409);
            }
            [$debit, $credit] = $pair[0][1] < 0 ? $pair : array_reverse($pair);
            $date = substr($book['date'], 0, 10);
            $journals[$id] = [
                'id' => $id, 'source_id' => $debit[0], 'destination_id' => $credit[0],
                'amount' => $credit[1], 'date' => $date, 'description' => $book['description'],
                'type' => strtolower($actions[$book['transaction_type_id']]), 'reflected' => $date <= $out['as_of'],
                'currency' => $out['currency'], 'group_id' => $book['transaction_group_id'] ?? null,
            ];
            if ($date > $out['as_of'] && $date <= $out['through']) {
                $out['future_movements'][] = $journals[$id];
            }
        }
        foreach ($positions as $position) {
            if (!is_int($position['opening']) || !is_int($position['balance'])) {
                throw ValidationException::withMessages(['balance' => 'Unsupported native precision or range.']);
            }
        }
        $out['accounts'] = array_values($positions);
        $out['journals'] = array_values($journals);

        return $journals;
    }
}
