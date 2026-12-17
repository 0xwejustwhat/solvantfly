<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Api\V1\Requests\Models\Account\StoreRequest as AccountRequest;
use FireflyIII\Api\V1\Requests\Models\Transaction\StoreRequest;
use FireflyIII\Enums\AccountTypeEnum as Type;
use FireflyIII\Enums\UserRoleEnum;
use FireflyIII\Models\UserGroup;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FireflyIII\Support\Facades\Amount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Native
{
    private static function check(bool $valid, string $reason, int $status = 422): void
    {
        if (!$valid) {
            throw ValidationException::withMessages(['native' => $reason])->status($status);
        }
    }

    private static function authorize(UserGroup $group, UserRoleEnum $role): void
    {
        $user = auth()->user();
        self::check($user && $user->user_group_id === $group->id && $user->hasRoleInGroupOrOwner($group, $role), 'Unauthorized household write.', 403);
    }

    private static function accounts(UserGroup $group): AccountRepositoryInterface
    {
        $repo = app(AccountRepositoryInterface::class);
        $repo->setUser(auth()->user());
        $repo->setUserGroup($group);

        return $repo;
    }

    private static function transactions(UserGroup $group): TransactionGroupRepositoryInterface
    {
        self::authorize($group, UserRoleEnum::MANAGE_TRANSACTIONS);
        $repo = app(TransactionGroupRepositoryInterface::class);
        $repo->setUser(auth()->user());
        $repo->setUserGroup($group);

        return $repo;
    }

    public static function post(UserGroup $group, array $cmd): int
    {
        return DB::transaction(static function () use ($group, $cmd): int {
            $repo = self::transactions($group);
            $currency = Amount::getPrimaryCurrencyByUserGroup($group);
            $scale = $currency->decimal_places;
            $row = self::postingRow($group, $cmd, $currency->id);
            $row['currency_code'] = $currency->code;
            $row['amount'] = bcdiv((string) $cmd['amount'], '1'.str_repeat('0', $scale), $scale);
            $input = StoreRequest::create('/', 'POST', [
                'transactions' => [$row], 'apply_rules' => false, 'fire_webhooks' => false,
            ]);
            $result = $repo->store($input->getAll() + ['user' => auth()->user(), 'user_group' => $group]);

            $native = $group->transactionGroups()->find($result->id);
            $journal = $native?->transactionJournals()->get()->sole();
            self::check($journal && $journal->user_group_id === $group->id
                && $journal->transactionType->type === ucfirst($cmd['type'])
                && $journal->transaction_currency_id === $currency->id
                && $journal->date->toDateString() === $cmd['date']
                && $journal->description === $cmd['description']
                && $journal->budgets->modelKeys() === (isset($cmd['budget_id']) ? [$cmd['budget_id']] : [])
                && 2 === $journal->transactions->count(), 'Native journal mismatch.', 409);
            foreach ([$cmd['source_id'] => -$cmd['amount'], $cmd['destination_id'] => $cmd['amount']] as $id => $minor) {
                $leg = $journal->transactions->firstWhere('account_id', $id);
                self::check($leg?->transaction_currency_id === $currency->id
                    && Positions::minor((string) $leg->amount, $scale) === $minor, 'Native posting mismatch.', 409);
            }

            return $journal->id;
        });
    }

    private static function postingRow(UserGroup $group, array $cmd, int $currencyId): array
    {
        foreach (['source_id', 'destination_id', 'amount'] as $key) {
            self::check(is_int($cmd[$key] ?? null) && $cmd[$key] > 0, 'Invalid posting identifier or amount.');
        }
        self::check(is_string($cmd['date'] ?? null) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $cmd['date'], $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]), 'Invalid posting date.');
        self::check(is_string($cmd['description'] ?? null) && '' !== trim($cmd['description'])
            && mb_strlen($cmd['description']) <= 255, 'Invalid posting description.');
        $accounts = $group->accounts()->whereIn('id', [$cmd['source_id'], $cmd['destination_id']])
            ->where('active', true)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        self::check(2 === $accounts->count(), 'Expected two distinct active household accounts.');
        $repo = self::accounts($group);
        $roles = [];
        foreach ([$cmd['source_id'], $cmd['destination_id']] as $id) {
            $account = $accounts->get($id);
            $type = Type::tryFrom($account->accountType->type);
            if (in_array($type, [Type::ASSET, Type::DEBT, Type::LOAN, Type::MORTGAGE], true)) {
                self::check($repo->getAccountCurrency($account)?->id === $currencyId, 'Expected household currency.');
            }
            $roles[] = in_array($type, [Type::LOAN, Type::MORTGAGE], true) ? Type::DEBT : $type;
        }
        $expected = match ($roles) {
            [Type::ASSET, Type::EXPENSE], [Type::DEBT, Type::EXPENSE], [Type::ASSET, Type::DEBT] => 'withdrawal',
            [Type::REVENUE, Type::ASSET] => 'deposit',
            [Type::ASSET, Type::ASSET] => 'transfer',
            default => null,
        };
        self::check(null !== $expected && $expected === ($cmd['type'] ?? null), 'Invalid posting direction.');
        if (array_key_exists('budget_id', $cmd)) {
            self::check(Type::EXPENSE === $roles[1] && is_int($cmd['budget_id']) && $cmd['budget_id'] > 0
                && $group->budgets()->where('active', true)->lockForUpdate()->find($cmd['budget_id']), 'Invalid expense budget.');
        }

        return array_intersect_key($cmd, array_flip(['type', 'source_id', 'destination_id', 'date', 'description', 'budget_id']));
    }

    public static function reverse(UserGroup $group, int $journalId): void
    {
        DB::transaction(static function () use ($group, $journalId): void {
            $repo = self::transactions($group);
            $journal = $group->transactionJournals()->lockForUpdate()->find($journalId);
            self::check(null !== $journal && in_array($journal->transactionType->type, ['Withdrawal', 'Deposit', 'Transfer'], true),
                'Missing or unsupported household journal.', 409);
            $native = $group->transactionGroups()->lockForUpdate()->find($journal->transaction_group_id);
            self::check($native && $native->transactionJournals()->lockForUpdate()->get()->modelKeys() === [$journalId],
                'Cannot reverse a split or detached journal.', 409);
            $repo->destroy($native);
            self::check(!$group->transactionGroups()->whereKey($native->id)->exists()
                && !$group->transactionJournals()->whereKey($journalId)->exists()
                && !$journal->transactions()->exists(), 'Native reversal mismatch.', 409);
        });
    }

    /** Called under the batch's household lock, before settlement reads the books. */
    public static function createPayee(UserGroup $group, string $name): int
    {
        self::authorize($group, UserRoleEnum::FULL);
        $name = trim($name);
        Settlement::require('' !== $name && mb_strlen($name) <= 1024 && !preg_match('/[\p{Cc}\p{Cf}]/u', $name), 'new_payee');
        $request = AccountRequest::create('/', 'POST', [
            'name' => $name, 'type' => 'expense', 'active' => true,
            'currency_id' => Amount::getPrimaryCurrencyByUserGroup($group)->id,
        ]);
        $data = $request->getAllAccountData();
        // Firefly's factory can return an existing account. This option is create-only.
        $key = static fn (string $value): string => mb_convert_case(Str::squish($value), MB_CASE_FOLD);
        $wanted = $key($name);
        Settlement::require('' !== $wanted && $name === $data['name']
            && !$group->accounts()->pluck('name')->contains(static fn ($existing) => $key($existing) === $wanted), 'new_payee');
        $account = self::accounts($group)->store($data);
        Settlement::require($account->wasRecentlyCreated, 'new_payee');
        self::check($account->user_group_id === $group->id && $account->active && $account->name === $name
            && Type::EXPENSE->value === $account->accountType->type, 'Invalid native payee.', 409);
        return $account->id;
    }

    public static function wallet(UserGroup $group): int
    {
        return DB::transaction(static function () use ($group): int {
            self::authorize($group, UserRoleEnum::FULL);
            $group->newQuery()->lockForUpdate()->findOrFail($group->id);
            $repo = self::accounts($group);
            $currency = Amount::getPrimaryCurrencyByUserGroup($group);
            $wallets = $group->accounts()->with(['accountMeta', 'accountType'])->get()->filter(
                static fn ($account) => 'cashWalletAsset' === $repo->getMetaValue($account, 'account_role') || 'Cash on hand' === $account->name
            );
            self::check($wallets->count() <= 1, 'Ambiguous physical wallet.', 409);
            $wallet = $wallets->first();
            if (null === $wallet) {
                $request = AccountRequest::create('/', 'POST', [
                    'name' => 'Cash on hand', 'type' => 'asset', 'account_role' => 'cashWalletAsset',
                    'currency_id' => $currency->id, 'active' => true, 'include_net_worth' => true,
                ]);
                $id = $repo->store($request->getAllAccountData())->id;
                $wallet = $group->accounts()->findOrFail($id);
            }
            self::check($wallet->active && Type::ASSET->value === $wallet->accountType->type
                && 'cashWalletAsset' === $repo->getMetaValue($wallet, 'account_role')
                && $repo->getAccountCurrency($wallet)?->id === $currency->id, 'Invalid physical wallet.', 409);

            return $wallet->id;
        });
    }
}
