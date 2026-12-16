<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;
use Illuminate\Validation\ValidationException;

final class Agreement
{
    public const TYPES = ['arrangement', 'confirm_arrangement', 'charge', 'agreement'];

    public static function apply(UserGroup $group, array $cmd, array $facts): array
    {
        $ref = $cmd['ref'] ?? null;
        $kind = $cmd['type'] ?? null;
        self::require(is_string($ref) && preg_match('/^[a-zA-Z0-9_.:-]{1,80}$/D', $ref), 'ref');
        self::require(in_array($kind, self::TYPES, true), 'type');
        unset($cmd['type'], $cmd['ref']);
        if ('confirm_arrangement' === $kind) {
            $saved = $facts[$ref] ?? null;
            self::require([] === $cmd && 'arrangement' === ($saved['kind'] ?? null) && 'proposed' === $saved['data']['status'], 'ref');
            $kind = 'arrangement';
            $cmd = ['status' => 'confirmed'] + $saved['data'];
        } else {
            self::require(!isset($facts[$ref]), 'ref');
        }

        if ('agreement' === $kind) {
            return [['kind' => $kind, 'ref' => $ref, 'data' => self::terms($group, $facts, $cmd)]];
        }
        $cycle = Settlement::cycle($facts, $cmd['occurrence'] ?? null);
        self::require('out' === $cycle['direction'], 'occurrence');
        $writes = [];
        if ('charge' === $kind) {
            self::require(in_array($cmd['status'] ?? null, ['assessed', 'estimated'], true), 'status');
            self::require(in_array($cmd['category'] ?? null, ['interest', 'fee'], true), 'category');
            if (array_key_exists('calculation', $cmd)) {
                self::require(!array_key_exists('amount', $cmd), 'amount');
                $cmd['amount'] = self::calculate($cmd['calculation']);
            }
            self::payment($cmd);
            if ('assessed' === $cmd['status']) {
                $cmd['id'] = self::schedule($group, $facts, $writes, $ref.'-charge', $cycle, $cmd);
            }
            array_unshift($writes, ['kind' => $kind, 'ref' => $ref, 'data' => $cmd]);
            return $writes;
        }
        self::require(in_array($cmd['status'] ?? null, ['confirmed', 'proposed'], true), 'status');
        self::payments($cmd['installments'] ?? null, $cmd['covered'] ?? null);
        $journals = in_array('payment', array_column($facts, 'kind'), true) ? SettlementBooks::read($group)[0] : [];
        [$remaining] = Settlement::available($facts, $journals, $cycle['id'], $cycle['amount']);
        self::require($cmd['covered'] <= $remaining, 'covered');
        $version = hash('sha256', json_encode([$cycle, $remaining], JSON_THROW_ON_ERROR));
        if (isset($saved)) {
            self::require(($saved['data']['target_version'] ?? null) === $version, 'occurrence');
        }
        $cmd['target_version'] = $version;
        if (isset($cmd['fee'])) {
            self::payment($cmd['fee']);
        }
        if ('confirmed' === $cmd['status']) {
            foreach ($cmd['installments'] as $i => $row) {
                $cmd['installments'][$i]['id'] = self::schedule($group, $facts, $writes, $ref.'-part-'.$i, $cycle, $row);
            }
            if (isset($cmd['fee'])) {
                $cmd['fee']['id'] = self::schedule($group, $facts, $writes, $ref.'-fee', $cycle, $cmd['fee']);
            }
        }
        array_unshift($writes, ['kind' => $kind, 'ref' => $ref, 'data' => $cmd]);
        return $writes;
    }

    private static function terms(UserGroup $group, array $facts, array $cmd): array
    {
        self::require(in_array($cmd['product'] ?? null, ['card', 'loan', 'advance', 'installment'], true), 'product');
        self::require(isset($cmd['schedule']) || isset($cmd['account_id']), 'schedule');
        if (isset($cmd['schedule'])) {
            $ref = $cmd['schedule'];
            self::require(is_string($ref) && 'schedule' === ($facts[$ref]['kind'] ?? null)
                && 'out' === $facts[$ref]['data']['direction'], 'schedule');
        }
        if (isset($cmd['account_id'])) {
            self::require(is_int($cmd['account_id']) && $cmd['account_id'] > 0
                && $group->accounts()->whereKey($cmd['account_id'])->exists(), 'account_id');
        }
        self::date($cmd['effective_from'] ?? null);
        foreach (['effective_to', 'statement_date', 'earliest', 'latest'] as $field) {
            if (isset($cmd[$field])) {
                self::date($cmd[$field]);
            }
        }
        self::require(!isset($cmd['effective_to']) || $cmd['effective_to'] >= $cmd['effective_from'], 'effective_to');
        self::require(!isset($cmd['earliest'], $cmd['latest']) || $cmd['latest'] >= $cmd['earliest'], 'latest');
        foreach (['principal', 'posted_interest', 'fees', 'limit', 'reported_available', 'calculated_available',
            'minimum', 'statement_balance', 'apr_bps', 'fee_cap'] as $field) {
            $cmd[$field] ??= null;
            self::require(null === $cmd[$field] || (is_int($cmd[$field]) && $cmd[$field] >= 0), $field);
        }
        $cmd['alternatives'] ??= [];
        self::require(is_array($cmd['alternatives']) && array_is_list($cmd['alternatives']), 'alternatives');
        foreach ($cmd['alternatives'] as $option) {
            self::payments($option['installments'] ?? null, $option['total'] ?? null);
            foreach (['earliest', 'latest'] as $field) {
                if (isset($option[$field])) {
                    self::date($option[$field]);
                }
            }
            foreach ($option['installments'] as $row) {
                self::require(!isset($option['earliest']) || $row['date'] >= $option['earliest'], 'earliest');
                self::require(!isset($option['latest']) || $row['date'] <= $option['latest'], 'latest');
            }
        }
        return $cmd;
    }

    private static function effective(array $data, string $day): bool
    {
        return $day >= $data['effective_from'] && (!isset($data['effective_to']) || $day <= $data['effective_to']);
    }

    private static function calculate(mixed $terms): int
    {
        self::require(is_array($terms) && 5 === count($terms)
            && 'single' === ($terms['period'] ?? null) && 'minor' === ($terms['precision'] ?? null)
            && in_array($terms['rounding'] ?? null, ['half_up', 'down', 'up'], true), 'calculation');
        $basis = $terms['basis'] ?? null;
        $bps = $terms['rate_bps'] ?? null;
        self::require(is_int($basis) && $basis > 0 && is_int($bps) && $bps > 0
            && $basis <= intdiv(PHP_INT_MAX - 9999, $bps), 'calculation');
        $offset = match ($terms['rounding']) {
            'half_up' => 5000,
            'down' => 0,
            'up' => 9999,
        };
        return intdiv($basis * $bps + $offset, 10000);
    }

    public static function covered(array $facts, string $id): int
    {
        $covered = 0;
        foreach ($facts as $fact) {
            $data = $fact['data'];
            if ('arrangement' === $fact['kind'] && 'confirmed' === $data['status'] && $id === $data['occurrence']) {
                $covered += $data['covered'];
            }
        }

        return $covered;
    }

    // Reuse ordinary one-off obligations so payments have normal allocation targets.
    private static function schedule(UserGroup $group, array $facts, array &$writes, string $ref, array $cycle, array $row): string
    {
        self::require(!isset($facts[$ref]), 'ref');
        $cmd = [
            'type' => 'schedule', 'ref' => $ref, 'name' => ($cycle['name'] ?? 'Agreement').' '.$ref,
            'direction' => 'out', 'amount' => $row['amount'], 'anchor' => $row['date'],
            'account_id' => $cycle['account_id'], 'cadence' => 'once',
        ];
        array_push($writes, ...Schedule::apply($group, $cmd, $facts));
        return $ref.'@'.$row['date'];
    }

    private static function payments(mixed $rows, mixed $total): void
    {
        self::require(is_array($rows) && array_is_list($rows) && [] !== $rows, 'installments');
        self::require(is_int($total) && $total > 0, 'total');
        foreach ($rows as $row) {
            self::payment($row);
            self::require($row['amount'] <= $total, 'total');
            $total -= $row['amount'];
        }
        self::require(0 === $total, 'total');
    }

    private static function payment(mixed $row): void
    {
        self::require(is_array($row) && is_int($row['amount'] ?? null) && $row['amount'] > 0, 'amount');
        self::date($row['date'] ?? null);
    }

    private static function date(mixed $day): void
    {
        self::require(is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]), 'date');
    }

    private static function require(bool $valid, string $field): void
    {
        if (!$valid) {
            throw ValidationException::withMessages([$field => 'Invalid contract '.$field.'.']);
        }
    }

    public static function render(array $facts, string $asOf, string $through, array &$out): void
    {
        $index = array_flip(array_column($out['occurrences'], 'id'));
        foreach ($facts as $fact) {
            if ('agreement' === $fact['kind']) {
                $data = $fact['data'];
                foreach ($out['occurrences'] as $i => $item) {
                    $day = $item['original_date'] ?? $item['date'];
                    if (isset($data['schedule'], $day) && str_starts_with($item['id'], $data['schedule'].'@')
                        && self::effective($data, $day)) {
                        $out['occurrences'][$i]['agreement_refs'][] = $fact['ref'];
                    }
                }
                $out['agreements'][] = ['ref' => $fact['ref'], 'kind' => 'agreement', 'active' => self::effective($data, $asOf)] + $data;
                continue;
            }
            if ('charge' === $fact['kind']) {
                $charge = $fact['data'];
                if (isset($charge['id'], $index[$charge['id']])) {
                    $out['occurrences'][$index[$charge['id']]]['charge_for'] = $charge['occurrence'];
                }
                $out['agreements'][] = ['ref' => $fact['ref'], 'kind' => 'charge'] + $charge;
                continue;
            }
            if ('arrangement' !== $fact['kind']) {
                continue;
            }
            $data = $fact['data'];
            $id = $data['occurrence'];
            if ('confirmed' === $data['status']) {
                if (isset($index[$id])) {
                    $original = &$out['occurrences'][$index[$id]];
                    if ($original['remaining'] < $data['covered']) {
                        $out['review'][] = ['ref' => $fact['ref'], 'target' => $id, 'reason' => 'target_changed'];
                    }
                    $original['remaining'] = max(0, $original['remaining'] - $data['covered']);
                    $original['arithmetic_amount'] = $original['remaining'];
                    $original['replaced_by'][] = $fact['ref'];
                    if (0 === $original['remaining']) {
                        $original['status'] = 'replaced';
                    }
                    unset($original);
                }
                foreach ([...$data['installments'], $data['fee'] ?? null] as $row) {
                    if (isset($row['id'], $index[$row['id']])) {
                        $out['occurrences'][$index[$row['id']]]['replaces'] = $id;
                    }
                }
            }
            $out['agreements'][] = ['ref' => $fact['ref'], 'kind' => $fact['kind']] + $data;
        }
    }
}
