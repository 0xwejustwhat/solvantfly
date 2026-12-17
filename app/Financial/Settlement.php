<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;
use Illuminate\Validation\ValidationException;

use FireflyIII\Enums\AccountTypeEnum as Account;

final class Settlement
{
    public const TYPES = ['invoice', 'payment', 'correct_payment', 'reverse_payment', 'allocate', 'link_payment', 'observe', 'review'];
    private const MOVEMENT = ['source_id', 'destination_id', 'amount', 'date', 'description', 'budget_id', 'posting'];

    public static function apply(UserGroup $group, array $cmd, array $facts): array
    {
        $ref = $cmd['ref'] ?? null;
        self::reference($ref);
        $type = $cmd['type'] ?? null;
        $fields = match ($type) {
            'invoice' => [...self::MOVEMENT, 'due', 'occurrence_id', 'account_id'],
            'payment' => [...self::MOVEMENT, 'allocations', 'new_payee'],
            'correct_payment' => [...self::MOVEMENT, 'allocations'],
            'allocate' => ['allocations'],
            'link_payment' => ['journal_id', 'allocations'],
            'reverse_payment' => [],
            'observe' => [...self::MOVEMENT, 'provider', 'source', 'version', 'status'],
            'review' => match ($cmd['action'] ?? null) {
                'confirm' => ['version', 'action', 'journal_id'],
                'post' => ['version', 'action', 'payment_ref', 'allocations'],
                'release' => ['version', 'action'],
                default => self::require(false, 'action'),
            },
            default => self::require(false, 'type'),
        };
        foreach (array_diff(array_keys($cmd), ['ref', 'type'], $fields) as $key) {
            self::require(false, (string) $key);
        }
        if (array_key_exists('new_payee', $cmd)) {
            self::require(!array_key_exists('destination_id', $cmd) && 'withdrawal' === ($cmd['posting'] ?? 'withdrawal')
                && !empty($cmd['allocations']) && is_string($cmd['new_payee']), 'new_payee');
            $cmd['destination_id'] = Native::createPayee($group, $cmd['new_payee']);
        }
        [$journals, $accounts] = SettlementBooks::read($group);
        $movement = in_array('posting', $fields, true) ? self::movement($cmd, $accounts) : null;
        if (in_array($type, ['observe', 'review'], true)) {
            return SettlementEvidence::apply($group, $cmd, $facts, $journals, $movement);
        }
        $old = $facts[$ref] ?? null;
        if (in_array($type, ['allocate', 'correct_payment', 'reverse_payment'], true)) {
            self::require('payment' === ($old['kind'] ?? null) && !($old['data']['reversed'] ?? false), 'ref');
            $previous = $old['data'];
            $id = $previous['journal_id'];
            if ('allocate' === $type) {
                // Explicit reallocation accepts the current journal after a native edit.
                self::require(isset($journals[$id]), 'journal_id');
                $movement = self::fromJournal($journals[$id]);
            } else {
                self::require(self::current($previous, $journals), 'journal_id', 409);
            }
            unset($facts[$ref]);
        } else {
            self::require(null === $old, 'ref');
        }
        if ('invoice' === $type) {
            self::date($cmd['due'] ?? null, 'due');
            self::require('withdrawal' === $movement['type'] && in_array($accounts[$movement['source_id']],
                [Account::DEBT->value, Account::LOAN->value, Account::MORTGAGE->value], true), 'source_id');
            self::require(Account::EXPENSE->value === $accounts[$movement['destination_id']], 'destination_id');
            $cycle = $cmd['occurrence_id'] ?? null;
            $payer = $cmd['account_id'] ?? null;
            if (null !== $cycle) {
                $row = self::cycle($facts, $cycle);
                self::require(0 === Agreement::covered($facts, $cycle), 'occurrence_id');
                self::require('out' === $row['direction'], 'occurrence_id');
                self::require(null === $payer || null === $row['account_id'] || $row['account_id'] === $payer, 'account_id');
                $payer ??= $row['account_id'];
                foreach ($facts as $fact) {
                    $data = $fact['data'];
                    self::require('invoice' !== $fact['kind'] || ($data['occurrence_id'] ?? null) !== $cycle, 'occurrence_id');
                    self::require('payment' !== $fact['kind'] || ($data['reversed'] ?? false)
                        || !in_array($cycle, array_column($data['allocations'], 'target'), true), 'occurrence_id');
                }
            }
            self::require(null === $payer || (is_int($payer) && isset($accounts[$payer])), 'account_id');
            $data = ['due' => $cmd['due'], 'occurrence_id' => $cycle, 'account_id' => $payer,
                'movement' => $movement, 'journal_id' => Native::post($group, $movement)];

            return [['kind' => 'invoice', 'ref' => $ref, 'data' => $data]];
        }
        if ('reverse_payment' === $type) {
            Native::reverse($group, $id);
            $old['data']['reversed'] = true;

            return [$old];
        }
        if ('link_payment' === $type) {
            $id = $cmd['journal_id'] ?? null;
            self::require(is_int($id) && isset($journals[$id]), 'journal_id');
            foreach ($facts as $fact) {
                self::require(!in_array($fact['kind'], ['invoice', 'payment'], true) || $id !== $fact['data']['journal_id'], 'journal_id');
            }
            $movement = self::fromJournal($journals[$id]);
        }
        $allocations = $cmd['allocations'] ?? null;
        self::validateAllocations($allocations, $movement, $facts, $journals);
        if ('correct_payment' === $type) {
            Native::reverse($group, $id);
        }
        if (in_array($type, ['payment', 'correct_payment'], true)) {
            $id = Native::post($group, $movement);
        }

        return [['kind' => 'payment', 'ref' => $ref, 'data' => ['journal_id' => $id, 'movement' => $movement, 'allocations' => $allocations]]];
    }

    public static function require(bool $valid, string $field, int $status = 422): void
    {
        if (!$valid) {
            throw ValidationException::withMessages([$field => 'Invalid or conflicting settlement field.'])->status($status);
        }
    }

    private static function reference(mixed $ref): void
    {
        self::require(is_string($ref) && preg_match('/^[a-zA-Z0-9._:-]{1,255}$/D', $ref), 'ref');
    }

    private static function date(mixed $day, string $key): void
    {
        self::require(is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]), $key);
    }

    private static function movement(array $cmd, array $accounts): array
    {
        foreach (['source_id', 'destination_id'] as $key) {
            self::require(is_int($cmd[$key] ?? null) && isset($accounts[$cmd[$key]]), $key);
        }
        self::require($cmd['source_id'] !== $cmd['destination_id'], 'destination_id');
        self::require(is_int($cmd['amount'] ?? null) && $cmd['amount'] > 0, 'amount');
        self::require(is_string($cmd['description'] ?? null) && '' !== trim($cmd['description']), 'description');
        self::date($cmd['date'] ?? null, 'date');
        $type = $cmd['posting'] ?? 'withdrawal';
        self::require(in_array($type, ['deposit', 'withdrawal', 'transfer'], true), 'posting');
        if (isset($cmd['budget_id'])) {
            self::require(is_int($cmd['budget_id']) && $cmd['budget_id'] > 0 && 'withdrawal' === $type, 'budget_id');
        }
        unset($cmd['posting']);

        return compact('type') + array_intersect_key($cmd, array_flip(self::MOVEMENT));
    }

    private static function fromJournal(array $row): array
    {
        self::require(in_array($row['type'], ['deposit', 'withdrawal', 'transfer'], true) && $row['amount'] > 0, 'journal_id');

        return array_intersect_key($row, array_flip(['type', ...self::MOVEMENT]));
    }

    public static function matches(array $movement, array $journal): bool
    {
        foreach (['type', 'source_id', 'destination_id', 'amount', 'date'] as $key) {
            if ($movement[$key] !== $journal[$key]) {
                return false;
            }
        }

        return true;
    }

    public static function current(array $data, array $journals): bool
    {
        $id = $data['journal_id'] ?? null;

        return !($data['reversed'] ?? false) && isset($journals[$id]) && self::matches($data['movement'], $journals[$id]);
    }

    public static function cycle(array $facts, mixed $target): array
    {
        self::require(is_string($target) && 1 === substr_count($target, '@'), 'target');
        [$ref, $day] = explode('@', $target);
        self::date($day, 'target');
        self::require('schedule' === ($facts[$ref]['kind'] ?? null), 'target');
        $limit = $facts[$ref]['data']['exceptions'][$day]['date'] ?? $day;
        $out = ['occurrences' => []];
        Schedule::render([$facts[$ref]], $limit, $limit, $out);
        $row = array_column($out['occurrences'], null, 'id')[$target] ?? null;
        self::require(null !== $row, 'target');

        return $row;
    }

    private static function validateAllocations(mixed $rows, array $movement, array $facts, array $journals): void
    {
        self::require(is_array($rows) && array_is_list($rows), 'allocations');
        $left = $movement['amount'];
        $seen = [];
        foreach ($rows as $row) {
            self::require(is_array($row) && !array_diff(array_keys($row), ['target', 'amount', 'full']), 'allocations');
            $target = $row['target'] ?? null;
            $amount = $row['amount'] ?? null;
            self::require(is_string($target) && !isset($seen[$target]), 'target');
            $seen[$target] = true;
            self::require(is_int($amount) && $amount > 0 && $amount <= $left, 'amount');
            $left -= $amount;
            self::require(!array_key_exists('full', $row) || is_bool($row['full']), 'full');
            $full = $row['full'] ?? false;
            $invoice = 'invoice' === ($facts[$target]['kind'] ?? null);
            if ($invoice) {
                $data = $facts[$target]['data'];
                self::require(self::current($data, $journals) && $movement['date'] >= $data['movement']['date'], 'target');
                self::require('withdrawal' === $movement['type'] && $movement['destination_id'] === $data['movement']['source_id'], 'destination_id');
                $account = $data['account_id'];
                $limit = $data['movement']['amount'];
            } else {
                $cycle = self::cycle($facts, $target);
                $account = $cycle['account_id'];
                $limit = $cycle['amount'];
                self::require(('in' === $cycle['direction'] ? 'deposit' : 'withdrawal') === $movement['type'], 'posting');
            }
            $funding = 'deposit' === $movement['type'] ? 'destination_id' : 'source_id';
            self::require(null === $account || $movement[$funding] === $account, $funding);
            [$limit, $covered] = self::available($facts, $journals, $target, $limit);
            // A replacement may change an estimate, never forgive booked or rearranged principal.
            self::require($full && ($invoice || $covered > 0) ? $amount === $limit : ($full || null === $limit || $amount <= $limit), 'amount');
        }
    }

    // Reserve all current allocations, including future postings not yet reflected in cash.
    public static function available(array $facts, array $journals, string $target, ?int $limit): array
    {
        $covered = Agreement::covered($facts, $target);
        if (null !== $limit) {
            $limit -= $covered;
        }
        foreach ($facts as $fact) {
            $data = $fact['data'];
            self::require('invoice' !== $fact['kind'] || $data['occurrence_id'] !== $target, 'target');
            if ('payment' !== $fact['kind'] || !self::current($data, $journals)) {
                continue;
            }
            foreach ($data['allocations'] as $other) {
                if ($other['target'] === $target) {
                    self::require(!($other['full'] ?? false), 'target');
                    if (null !== $limit) {
                        $limit -= $other['amount'];
                    }
                }
            }
        }

        return [$limit, $covered];
    }

    public static function render(array $facts, array $journals, string $asOf, string $through, array &$out): void
    {
        $rows = array_column($out['occurrences'], null, 'id');
        $replaced = [];
        foreach ($facts as $fact) {
            $data = $fact['data'];
            $id = $fact['ref'];
            if ('invoice' !== $fact['kind']) {
                continue;
            }
            if (!self::current($data, $journals)) {
                $out['review'][] = ['ref' => $id, 'reason' => 'invoice_changed', 'journal_id' => $data['journal_id']];
                continue;
            }
            $movement = $data['movement'];
            if ($movement['date'] > $through) {
                continue;
            }
            $cycle = $data['occurrence_id'];
            if (null !== $cycle) {
                $replaced[$cycle] = true;
                unset($rows[$cycle]);
            }
            if ($data['due'] > $through) {
                continue;
            }
            $rows[$id] = [
                'id' => $id, 'ref' => $id, 'source' => 'invoice', 'direction' => 'out', 'name' => $movement['description'],
                'date' => $data['due'], 'original_date' => null === $cycle ? $data['due'] : explode('@', $cycle)[1],
                'occurrence_id' => $cycle, 'journal_id' => $data['journal_id'], 'account_id' => $data['account_id'],
                'amount' => $movement['amount'], 'remaining' => $movement['amount'], 'arithmetic_amount' => $movement['amount'],
                'status' => $data['due'] < $asOf ? 'overdue' : 'open',
            ];
            if (null === $data['account_id']) {
                $out['incomplete'][] = ['id' => $id, 'missing' => ['account_id']];
            }
        }
        $out['incomplete'] = array_values(array_filter($out['incomplete'], static fn ($row) => !isset($replaced[$row['id'] ?? ''])));
        foreach ($facts as $fact) {
            $data = $fact['data'];
            if ('payment' !== $fact['kind'] || ($data['reversed'] ?? false)) {
                continue;
            }
            $link = ['ref' => $fact['ref'], 'journal_id' => $data['journal_id']];
            if (!self::current($data, $journals)) {
                $out['review'][] = $link + ['reason' => 'payment_changed'];
                continue;
            }
            $movement = $data['movement'];
            if ($movement['date'] > $through) {
                continue;
            }
            $left = $movement['amount'];
            foreach ($data['allocations'] as $allocation) {
                $id = $allocation['target'];
                $left -= $allocation['amount'];
                $reflected = $movement['date'] <= $asOf;
                if ('invoice' === ($facts[$id]['kind'] ?? null) && !self::current($facts[$id]['data'], $journals)) {
                    $out['review'][] = $link + ['target' => $id, 'reason' => 'target_changed'];
                    continue;
                }
                $out['allocations'][] = $link + $allocation + ['reflected' => $reflected, 'date' => $movement['date']];
                if (!$reflected || !isset($rows[$id])) {
                    continue;
                }
                $row = &$rows[$id];
                if ($allocation['full'] ?? false) {
                    $row['remaining'] = 0;
                } elseif (null !== $row['remaining']) {
                    $row['remaining'] = max(0, $row['remaining'] - $allocation['amount']);
                }
                $row['arithmetic_amount'] = $row['remaining'] ?? 0;
                if (0 === $row['remaining']) {
                    $row['status'] = 'settled';
                }
                unset($row);
            }
            if ($left > 0) {
                $out['review'][] = $link + ['reason' => 'unallocated', 'amount' => $left];
            }
        }
        $out['occurrences'] = array_values($rows);
        SettlementEvidence::render($facts, $journals, $out);
    }
}
