<?php

declare(strict_types=1);

use FireflyIII\Financial\Native;
use FireflyIII\User;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
assert(app()->environment('testing') && DB::connection()->getDatabaseName() === '/tmp/native.sqlite');
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, (string) $e);
    exit(1);
});
$user = User::sole();
auth()->setUser($user);
$group = $user->userGroup;
DB::beginTransaction();
$wallet = Native::wallet($group);
assert(Native::wallet($group) === $wallet);
assert($group->accounts()->findOrFail($wallet)->name === 'Cash on hand');
assert(!$group->transactionJournals()->exists());
print "Wallet passed\n";

$currency = FireflyIII\Support\Facades\Amount::getPrimaryCurrencyByUserGroup($group);
$repo = app(FireflyIII\Repositories\Account\AccountRepositoryInterface::class);
$repo->setUser($user);
$repo->setUserGroup($group);
$account = static function (string $name, string $type, array $extra = []) use ($repo, $currency): int {
    $request = FireflyIII\Api\V1\Requests\Models\Account\StoreRequest::create('/', 'POST', $extra + [
        'name' => $name, 'type' => $type, 'active' => true, 'currency_id' => $currency->id,
    ]);

    return $repo->store($request->getAllAccountData())->id;
};
$checking = $account('Checking', 'asset', ['account_role' => 'defaultAsset']);
$debt = $account('Payable', 'liability', ['liability_type' => 'debt', 'liability_direction' => 'debit']);
$expense = $account('Utility', 'expense');
$budget = $group->budgets()->create(['name' => 'Utilities', 'active' => true, 'user_id' => $user->id]);
$invoice = ['type' => 'withdrawal', 'source_id' => $debt, 'destination_id' => $expense,
    'amount' => 12345, 'date' => '2026-03-04', 'description' => 'Invoice', 'budget_id' => $budget->id];
$id = Native::post($group, $invoice);
$journal = $group->transactionJournals()->findOrFail($id);
assert($journal->budgets->modelKeys() === [$budget->id]);
assert($journal->transactionType->type === 'Withdrawal');
$balance = static fn (int $id) => $group->accounts()->findOrFail($id)->transactions()->sum('amount');
assert(bccomp((string) $balance($debt), '-123.45', 12) === 0);
assert(bccomp((string) $balance($expense), '123.45', 12) === 0);
print "Invoice passed\n";

$payment = ['type' => 'withdrawal', 'source_id' => $checking, 'destination_id' => $debt,
    'amount' => 5000, 'date' => '2026-03-05', 'description' => 'Payment'];
$old = Native::post($group, $payment);
$paid = $group->transactionJournals()->findOrFail($old);
assert($paid->transactionType->type === 'Withdrawal' && $paid->budgets->isEmpty());
assert(bccomp((string) $balance($checking), '-50', 12) === 0);
assert(bccomp((string) $balance($debt), '-73.45', 12) === 0);
Native::reverse($group, $old);
assert(!$group->transactionJournals()->find($old) && !$paid->transactions()->exists());
assert(!$group->transactionGroups()->find($paid->transaction_group_id));
assert(bccomp((string) $balance($checking), '0', 12) === 0);
assert(bccomp((string) $balance($debt), '-123.45', 12) === 0);
$new = Native::post($group, ['amount' => 4500] + $payment);
assert($new !== $old && $journal->fresh()->budgets->modelKeys() === [$budget->id]);
assert(bccomp((string) $balance($checking), '-45', 12) === 0);
assert(bccomp((string) $balance($debt), '-78.45', 12) === 0);
print "Correction passed\n";
