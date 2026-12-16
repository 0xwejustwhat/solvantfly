<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use Carbon\Carbon;
use FireflyIII\Models\UserGroup;
use FireflyIII\Support\Repositories\Recurring\CalculateRangeOccurrences;
use Generator;
use Illuminate\Validation\ValidationException;

final class Schedule
{
    use CalculateRangeOccurrences;

    public const TYPES = ['schedule', 'schedule_exception', 'schedule_change', 'schedule_end'];

    public static function apply(UserGroup $group, array $cmd, array $facts): array
    {
        $ref = $cmd['ref'] ?? null;
        $type = $cmd['type'] ?? null;
        self::require(is_string($ref) && preg_match('/^[a-zA-Z0-9._:-]{1,255}$/D', $ref), 'ref');
        self::require(in_array($type, self::TYPES, true), 'type');
        unset($cmd['ref'], $cmd['type']);
        $terms = ['name', 'amount', 'account_id', 'source', 'payee', 'required'];
        $allowed = match ($type) {
            'schedule' => [...$terms, 'anchor', 'cadence', 'direction', 'days', 'dates'],
            'schedule_change' => [...$terms, 'effective_from', 'anchor'],
            'schedule_exception' => [...$terms, 'original_date', 'date'],
            'schedule_end' => ['effective_from'],
        };
        foreach ($cmd as $field => $value) {
            self::require(in_array($field, $allowed, true), (string) $field);
            if (in_array($field, ['name', 'source', 'payee'], true) && null !== $value) {
                self::require(is_string($value) && '' !== trim($value), $field);
            }
        }
        if (isset($cmd['amount'])) {
            self::require(is_int($cmd['amount']) && $cmd['amount'] >= 0, 'amount');
        }
        if (isset($cmd['required'])) {
            self::require(is_bool($cmd['required']), 'required');
        }
        if (isset($cmd['account_id'])) {
            $id = $cmd['account_id'];
            self::require(is_int($id) && $id > 0 && $group->accounts()->whereKey($id)->exists(), 'account_id');
        }
        if ('schedule' === $type) {
            self::require(!isset($facts[$ref]), 'ref');
            $data = $cmd + ['anchor' => null, 'amount' => null, 'account_id' => null, 'cadence' => 'once'];
            self::validateRule($data);
        } else {
            self::require('schedule' === ($facts[$ref]['kind'] ?? null), 'ref');
            $data = self::amend($facts[$ref]['data'], $type, $cmd);
            $updated = [$ref => ['kind' => 'schedule', 'ref' => $ref, 'data' => $data]];
            foreach ($facts as $fact) {
                $plan = $fact['data'];
                // Ending a rule cannot orphan an existing settlement link.
                if ('schedule_end' === $type) {
                    $targets = match ($fact['kind']) {
                        'invoice' => [$plan['occurrence_id'] ?? ''],
                        'payment' => ($plan['reversed'] ?? false) ? [] : array_column($plan['allocations'], 'target'),
                        default => [],
                    };
                    foreach ($targets as $target) {
                        if (str_starts_with($target, $ref.'@')) {
                            self::require(substr($target, -10) < $data['end'], 'effective_from');
                        }
                    }
                }
                if ('arrangement' !== $fact['kind'] || 'confirmed' !== $plan['status']) {
                    continue;
                }
                $ids = [$plan['occurrence'], ...array_column($plan['installments'], 'id')];
                if (isset($plan['fee']['id'])) {
                    $ids[] = $plan['fee']['id'];
                }
                foreach ($ids as $id) {
                    if (str_starts_with($id, $ref.'@')) {
                        self::require(Settlement::cycle($facts, $id) === Settlement::cycle($updated, $id), 'ref');
                    }
                }
            }
        }

        return [['kind' => 'schedule', 'ref' => $ref, 'data' => $data]];
    }

    private static function require(bool $valid, string $field): void
    {
        if (!$valid) {
            throw ValidationException::withMessages([$field => 'Invalid schedule field.']);
        }
    }

    private static function date(mixed $value, string $field): void
    {
        self::require(is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]), $field);
    }

    private static function validateRule(array $rule): void
    {
        self::require(in_array($rule['direction'] ?? null, ['in', 'out'], true), 'direction');
        $cadence = $rule['cadence'];
        self::require(in_array($cadence, ['once', 'weekly', 'fortnightly', 'monthly', 'twice_monthly', 'irregular'], true), 'cadence');
        if (null !== $rule['anchor'] || 'once' !== $cadence) {
            self::date($rule['anchor'], 'anchor');
        }
        self::require(('twice_monthly' === $cadence) === array_key_exists('days', $rule), 'days');
        self::require(('irregular' === $cadence) === array_key_exists('dates', $rule), 'dates');
        if ('twice_monthly' === $cadence) {
            $days = $rule['days'];
            self::require(is_array($days) && array_is_list($days) && 2 === count($days), 'days');
            [$first, $second] = $days;
            // Both cycles must remain distinct even in a 28-day month.
            self::require(is_int($first) && is_int($second) && $first >= 1 && $first < 28
                && $first < $second && $second <= 31, 'days');
        }
        if ('irregular' === $cadence) {
            $dates = $rule['dates'];
            self::require(is_array($dates) && array_is_list($dates) && ($dates[0] ?? null) === $rule['anchor'], 'dates');
            $previous = '';
            foreach ($dates as $date) {
                self::date($date, 'dates');
                self::require($previous < $date, 'dates');
                $previous = $date;
            }
        }
    }

    private static function amend(array $rule, string $type, array $cmd): array
    {
        $exception = 'schedule_exception' === $type;
        $field = $exception ? 'original_date' : 'effective_from';
        $date = $cmd[$field] ?? null;
        self::date($date, $field);
        if (array_key_exists('anchor', $cmd)) {
            self::require(null === $rule['anchor'] && 'once' === $rule['cadence'] && $date === $cmd['anchor'], 'anchor');
            unset($cmd[$field]);

            return $cmd + $rule;
        }
        self::require(isset($rule['anchor']) && $date >= $rule['anchor'] && (!isset($rule['end']) || $date < $rule['end']), $field);
        if ('schedule_end' === $type) {
            // A cycle pulled before the cutoff may already be overdue.
            foreach ($rule['exceptions'] ?? [] as $original => $edit) {
                self::require($original < $date || ($edit['date'] ?? $original) >= $date, $field);
            }
            $rule['end'] = $date;
            return $rule;
        }
        unset($cmd[$field]);
        self::require([] !== $cmd, 'type');
        if ($exception) {
            if (array_key_exists('date', $cmd)) {
                self::date($cmd['date'], 'date');
            }
            $last = null;
            foreach (self::cycles($rule, $date) as $last) {
                // Only an actual cycle can receive an exception.
            }
            self::require($last === $date, $field);
        }
        $key = $exception ? 'exceptions' : 'changes';
        $rule[$key][$date] = $cmd + ($rule[$key][$date] ?? []);
        ksort($rule[$key]);

        return $rule;
    }

    private static function cycles(array $rule, string $through): Generator
    {
        $anchor = $rule['anchor'];
        $cadence = $rule['cadence'] ?? 'once';
        if (in_array($cadence, ['once', 'irregular'], true)) {
            foreach ($rule['dates'] ?? [$anchor] as $date) {
                if ($date <= $through) {
                    yield $date;
                }
            }
            return;
        }

        // Treat local dates as calendar labels, never convert them between zones.
        $start = Carbon::parse($anchor, 'UTC')->startOfDay();
        $end = Carbon::parse($through, 'UTC')->endOfDay();
        $native = new self();
        if (in_array($cadence, ['weekly', 'fortnightly'], true)) {
            $stride = 'weekly' === $cadence ? 1 : 2;
            // Bound native result arrays without resetting fortnightly parity.
            while ($start <= $end) {
                $next = $start->copy()->addWeeks(52);
                $until = min($end, $next->copy()->subDay()->endOfDay());
                foreach ($native->getWeeklyInRange($start, $until, $stride, $start->format('N')) as $day) {
                    yield $day->toDateString();
                }
                $start = $next;
            }
            return;
        }

        // Start on day one to avoid overflow when the first slot precedes the anchor.
        $slots = $rule['days'] ?? [$start->day];
        $start->startOfMonth();
        while ($start <= $end) {
            $next = $start->copy()->addYear();
            $until = min($end, $next->copy()->subDay()->endOfDay());
            $dates = [];
            foreach ($slots as $slot) {
                foreach ($native->getMonthlyInRange($start->copy(), $until, 1, (string) $slot) as $day) {
                    $dates[] = $day->toDateString();
                }
            }
            sort($dates);
            foreach ($dates as $date) {
                if ($date >= $anchor) {
                    yield $date;
                }
            }
            $start = $next;
        }
    }

    public static function render(array $facts, string $asOf, string $through, array &$out): void
    {
        self::date($asOf, 'as_of');
        self::date($through, 'through');
        self::require($asOf <= $through, 'through');
        foreach ($facts as $fact) {
            if ('schedule' !== $fact['kind']) {
                continue;
            }
            $rule = $fact['data'];
            if (null === ($rule['anchor'] ?? null)) {
                self::append($out, $fact['ref'], $rule, null, null, $asOf);
                continue;
            }
            $terms = $rule;
            $changes = $rule['changes'] ?? [];
            $exceptions = $rule['exceptions'] ?? [];
            // Include cycles pulled into this window from beyond its end.
            $limit = $through;
            foreach ($exceptions as $original => $edit) {
                if (($edit['date'] ?? $original) <= $through) {
                    $limit = max($limit, $original);
                }
            }
            foreach (self::cycles($rule, $limit) as $original) {
                if (isset($rule['end']) && $original >= $rule['end']) {
                    break;
                }
                while (null !== key($changes) && key($changes) <= $original) {
                    $terms = current($changes) + $terms;
                    next($changes);
                }
                $item = ($exceptions[$original] ?? []) + $terms;
                $date = $item['date'] ?? $original;
                if ($date > $through) {
                    continue;
                }
                self::append($out, $fact['ref'], $item, $original, $date, $asOf);
            }
        }
    }

    private static function append(array &$out, string $ref, array $item, ?string $original, ?string $date, string $asOf): void
    {
        $id = null === $original ? $ref : $ref.'@'.$original;
        $status = match (true) {
            null === $date => 'undated',
            $date >= $asOf => 'open',
            'in' === $item['direction'] => 'missed_income',
            default => 'overdue',
        };
        $row = [
            'id' => $id, 'ref' => $ref, 'original_date' => $original, 'date' => $date,
            'amount' => $item['amount'], 'remaining' => $item['amount'],
            'arithmetic_amount' => $item['amount'] ?? 0, 'direction' => $item['direction'],
            'account_id' => $item['account_id'] ?? null, 'name' => $item['name'] ?? null,
            'payee' => $item['payee'] ?? null, 'required' => $item['required'] ?? null,
            'source' => $item['source'] ?? 'schedule', 'status' => $status,
        ];
        $out[null === $date ? 'undated' : 'occurrences'][] = $row;
        $missing = array_keys(array_filter(array_intersect_key($row, array_flip(['date', 'amount', 'account_id'])), is_null(...)));
        if ([] !== $missing) {
            $out['incomplete'][] = compact('id', 'missing');
        }
    }
}
