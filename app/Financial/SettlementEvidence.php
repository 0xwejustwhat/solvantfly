<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;

/** Observations are evidence, not postings. Only review/post can create money movements. */
final class SettlementEvidence
{
    public static function apply(UserGroup $group, array $cmd, array $facts, array $journals, ?array $movement): array
    {
        $ref = $cmd['ref'];
        $version = $cmd['version'] ?? null;
        Settlement::require(is_int($version) && $version > 0, 'version');
        $fact = $facts[$ref] ?? null;
        Settlement::require(null === $fact || 'observation' === $fact['kind'], 'ref');
        $old = $fact['data'] ?? null;
        $writes = [];
        if ('observe' === $cmd['type']) {
            $status = $cmd['status'] ?? null;
            Settlement::require(in_array($status, ['pending', 'posted', 'withdrawn'], true), 'status');
            foreach (['provider', 'source'] as $field) {
                Settlement::require(is_string($cmd[$field] ?? null) && '' !== trim($cmd[$field]), $field);
            }
            $identity = ['provider' => $cmd['provider'], 'source' => $cmd['source'],
                'account_id' => 'deposit' === $movement['type'] ? $movement['destination_id'] : $movement['source_id']];
            foreach ($facts as $other) {
                if ('observation' === $other['kind']) {
                    $same = $identity === array_replace($identity, array_intersect_key($other['data'], $identity));
                    Settlement::require($same === ($other['ref'] === $ref), 'source', 409);
                }
            }
            $input = $identity + compact('version', 'status', 'movement');
            if ($version === ($old['version'] ?? null)) {
                Settlement::require(Batch::digest($input) === Batch::digest(array_intersect_key($old, $input)), 'version', 409);

                return [];
            }
            Settlement::require($version > ($old['version'] ?? 0), 'version', 409);
            $first = 'posted' === $status && !($old['seen_posted'] ?? false) && 'withdrawn' !== ($old['status'] ?? null);
            $data = $input + ['journal_id' => null, 'payment_ref' => $old['payment_ref'] ?? null,
                'seen_posted' => 'pending' !== $status || ($old['seen_posted'] ?? false)];
            if ($first) {
                $ids = self::candidates($movement, $journals);
                if (1 === count($ids) && self::available($ids[0], $facts, $journals, $ref)) {
                    $data['journal_id'] = $ids[0];
                }
            }
        } else {
            Settlement::require(null !== $old && $old['version'] === $version && 'posted' === $old['status'], 'version', 409);
            $data = $old;
            if ('release' === $cmd['action']) {
                $data['journal_id'] = null;
            } elseif ('confirm' === $cmd['action']) {
                $id = $cmd['journal_id'] ?? null;
                Settlement::require(is_int($id) && in_array($id, self::candidates($data['movement'], $journals), true), 'journal_id');
                Settlement::require(self::available($id, $facts, $journals, $ref), 'journal_id', 409);
                $data['journal_id'] = $id;
            } else {
                Settlement::require(null === $data['journal_id'] && null === $data['payment_ref'], 'payment_ref', 409);
                $payment = $data['movement'];
                $payment['posting'] = $payment['type'];
                $payment['type'] = 'payment';
                $payment['ref'] = $cmd['payment_ref'] ?? null;
                $payment['allocations'] = $cmd['allocations'] ?? null;
                $writes = Settlement::apply($group, $payment, $facts);
                $data['journal_id'] = $writes[0]['data']['journal_id'];
                $data['payment_ref'] = $payment['ref'];
            }
        }
        $writes[] = ['kind' => 'observation', 'ref' => $ref, 'data' => $data];

        return $writes;
    }

    private static function candidates(array $movement, array $journals): array
    {
        $ids = [];
        foreach ($journals as $id => $journal) {
            if (Settlement::matches($movement, $journal)) {
                $ids[] = $id;
            }
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private static function available(int $id, array $facts, array $journals, string $ref): bool
    {
        foreach ($facts as $fact) {
            if ('observation' === $fact['kind'] && $fact['ref'] !== $ref && $id === $fact['data']['journal_id']
                && Settlement::current($fact['data'], $journals)) {
                return false;
            }
        }

        return true;
    }

    public static function render(array $facts, array $journals, array &$out): void
    {
        $out['evidence'] = [];
        foreach ($facts as $fact) {
            if ('observation' !== $fact['kind']) {
                continue;
            }
            $data = $fact['data'];
            $current = Settlement::current($data, $journals);
            $posted = 'posted' === $data['status'];
            $ids = $posted ? self::candidates($data['movement'], $journals) : [];
            $row = ['ref' => $fact['ref'], 'journal_id' => $current ? $data['journal_id'] : null, 'candidates' => $ids] + $data;
            $out['evidence'][] = $row;
            if ($posted && !$current) {
                $row['reason'] = match (true) {
                    null !== $data['journal_id'] => 'journal_changed',
                    count($ids) > 1 => 'ambiguous',
                    [] === $ids => 'unmatched',
                    default => 'confirmation_required',
                };
                $out['review'][] = $row;
            }
        }
    }
}
