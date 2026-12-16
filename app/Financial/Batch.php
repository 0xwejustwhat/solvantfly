<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Batch
{
    public static function digest(array $request): string
    {
        $canonical = static function (mixed $value) use (&$canonical): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($canonical, $value);
        };

        return hash('sha256', json_encode($canonical($request), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function facts(array $rows): array
    {
        $facts = [];
        foreach ($rows as $row) {
            $facts[$row['ref']] = [
                'ref' => $row['ref'], 'kind' => $row['kind'],
                'data' => json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR),
            ];
        }

        return $facts;
    }

    public static function commit(UserGroup $group, array $request): array
    {
        return DB::transaction(static function () use ($group, $request): array {
            UserGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            $key = ['user_group_id' => $group->id, 'request_id' => $request['request_id']];
            $receipt = DB::table('sf_receipts')->where($key)->first();
            $digest = self::digest($request);
            if (null !== $receipt) {
                if ($receipt->digest !== $digest) {
                    throw ValidationException::withMessages(['request_id' => 'Request already used.'])->status(409);
                }

                return json_decode($receipt->response, true, flags: JSON_THROW_ON_ERROR);
            }
            $previous = History::current($group->id);
            if ($previous !== $request['expected_revision']) {
                throw ValidationException::withMessages(['expected_revision' => 'Household changed.'])->status(409);
            }
            $facts = self::facts(History::rows($group->id, $previous, 'sf_facts'));
            $changes = [];
            foreach ($request['commands'] as $index => $command) {
                try {
                    $updates = self::dispatch($group, $command, $facts);
                    foreach ($updates as $fact) {
                        $ref = $fact['ref'];
                        if (strlen($ref) > 255 || (isset($facts[$ref]) && $facts[$ref]['kind'] !== $fact['kind'])) {
                            throw ValidationException::withMessages(['ref' => 'Invalid or conflicting reference.']);
                        }
                        if (($facts[$ref] ?? null) === $fact) {
                            continue;
                        }
                        DB::table('sf_facts')->updateOrInsert(['user_group_id' => $group->id, 'ref' => $ref], [
                            'kind' => $fact['kind'], 'data' => json_encode($fact['data'], JSON_THROW_ON_ERROR),
                        ]);
                        $facts[$ref] = $fact;
                        $changes[] = ['index' => $index] + $fact;
                    }
                } catch (ValidationException $error) {
                    $errors = [];
                    foreach ($error->errors() as $field => $messages) {
                        $errors["commands.{$index}.{$field}"] = $messages;
                    }
                    throw ValidationException::withMessages($errors)->status($error->status);
                }
            }
            $response = [
                'request_id' => $request['request_id'], 'previous_revision' => $previous,
                'revision' => History::current($group->id), 'changes' => $changes,
            ];
            DB::table('sf_receipts')->insert($key + ['digest' => $digest, 'response' => json_encode($response, JSON_THROW_ON_ERROR)]);

            return $response;
        });
    }

    private static function dispatch(UserGroup $group, array $command, array $facts): array
    {
        if ('wallet' === $command['type']) {
            if (1 !== count($command)) {
                throw ValidationException::withMessages(['wallet' => 'Wallet takes no arguments.']);
            }

            return [['kind' => 'wallet', 'ref' => '_wallet', 'data' => ['account_id' => Native::wallet($group)]]];
        }
        foreach ([Schedule::class, Settlement::class, Spending::class, Agreement::class, Checkpoint::class] as $handler) {
            if (in_array($command['type'], $handler::TYPES, true)) {
                return $handler::apply($group, $command, $facts);
            }
        }

        throw ValidationException::withMessages(['type' => 'Unknown command.']);
    }
}
