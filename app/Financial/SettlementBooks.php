<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;
use Illuminate\Validation\ValidationException;

use FireflyIII\Support\Facades\Amount;
use Illuminate\Support\Facades\DB;

/** Read the same household legs as Snapshot, including earlier writes in this batch. */
final class SettlementBooks
{
    public static function read(UserGroup $group): array
    {
        $revision = History::current($group->id);
        $rows = static fn (string $table): array => array_filter(History::rows($group->id, $revision, $table),
            static fn ($row) => null === ($row['deleted_at'] ?? null));
        $currency = Amount::getPrimaryCurrencyByUserGroup($group);
        $out = ['currency' => $currency->code, 'scale' => $currency->decimal_places, 'as_of' => '9999-12-31', 'through' => '9999-12-31'];
        $journals = Positions::describe(
            $rows('accounts'), $rows('transaction_journals'), $rows('transactions'),
            DB::table('account_types')->pluck('type', 'id')->all(), DB::table('transaction_types')->pluck('type', 'id')->all(),
            $currency->id, $out,
        );

        return [$journals, array_column($out['accounts'], 'type', 'id')];
    }
}
