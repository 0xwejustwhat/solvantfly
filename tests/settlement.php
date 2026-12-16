<?php

declare(strict_types=1);

namespace FireflyIII\Financial;

use FireflyIII\Models\UserGroup;
use Illuminate\Validation\ValidationException;
use RuntimeException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (\Throwable $e): never {
    fwrite(STDERR, (string) $e);
    exit(1);
});

// Standalone domain test. Replace only the transactional posting adapter.
final class Native
{
    public static array $rows = [];
    private static int $next = 1;

    public static function post(UserGroup $group, array $cmd): int
    {
        $id = self::$next++;
        self::$rows[$id] = compact('id') + $cmd;
        return $id;
    }

    public static function reverse(UserGroup $group, int $id): void
    {
        unset(self::$rows[$id]);
    }

}

final class SettlementBooks
{
    public static function read(UserGroup $group): array
    {
        return [Native::$rows, [1 => 'Asset account', 2 => 'Revenue account', 3 => 'Debt', 4 => 'Expense account', 5 => 'Debt']];
    }
}

function check(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

function submit(array $cmd): array
{
    global $facts;
    $writes = Settlement::apply(new UserGroup(), $cmd, $facts);
    foreach ($writes as $fact) {
        $facts[$fact['ref']] = $fact;
    }
    return $writes;
}

function reject(array $cmd): void
{
    $before = Native::$rows;
    try {
        submit($cmd);
    } catch (ValidationException) {
        check($before === Native::$rows, 'validation before native effects');
        return;
    }
    throw new RuntimeException('unexpected acceptance: '.json_encode($cmd));
}

function snapshot(string $day = '2026-02-01'): array
{
    global $facts;
    $out = ['occurrences' => [], 'allocations' => [], 'review' => [], 'incomplete' => []];
    Schedule::render($facts, $day, '2026-02-28', $out);
    Settlement::render($facts, Native::$rows, $day, '2026-02-28', $out);
    $out['due'] = array_column($out['occurrences'], 'remaining', 'id');
    return $out;
}

$facts = ['bill' => ['kind' => 'schedule', 'ref' => 'bill', 'data' => [
    'direction' => 'out', 'account_id' => 1, 'name' => 'Power', 'anchor' => '2026-01-01',
    'cadence' => 'monthly', 'amount' => 9000,
]]];
$invoice = ['type' => 'invoice', 'ref' => 'inv', 'occurrence_id' => 'bill@2026-01-01',
    'source_id' => 3, 'destination_id' => 4, 'date' => '2026-01-01', 'due' => '2026-01-10',
    'amount' => 8200, 'description' => 'Power'];
submit($invoice);
check(snapshot()['due'] === ['bill@2026-02-01' => 9000, 'inv' => 8200], 'only January replaced');
reject(['ref' => 'other'] + $invoice);
$payment = ['type' => 'payment', 'ref' => 'p', 'source_id' => 1, 'destination_id' => 3,
    'amount' => 3000, 'date' => '2026-01-02', 'description' => 'Payment',
    'allocations' => [['target' => 'inv', 'amount' => 3000]]];
submit($payment);
check(snapshot()['due']['inv'] === 5200, 'partial payment');
check(snapshot('2026-01-01')['due']['inv'] === 8200, 'cutoff');
reject(['ref' => 'too', 'amount' => 6000, 'allocations' => [['target' => 'inv', 'amount' => 6000]]] + $payment);
reject(['ref' => 'wrong', 'destination_id' => 5] + $payment);
submit(['type' => 'correct_payment', 'amount' => 4000, 'allocations' => [['target' => 'inv', 'amount' => 4000]]] + $payment);
check(count(Native::$rows) === 2 && snapshot()['due']['inv'] === 4200, 'replace payment');
unset($invoice['occurrence_id']);
submit(['ref' => 'other', 'amount' => 4800] + $invoice);
submit(['ref' => 'split', 'amount' => 9000, 'allocations' => [
    ['target' => 'inv', 'amount' => 4200], ['target' => 'other', 'amount' => 4800],
]] + $payment);
check(snapshot()['due']['inv'] === 0 && snapshot()['due']['other'] === 0, 'split');
submit(['type' => 'reverse_payment', 'ref' => 'split']);
check(snapshot()['due']['inv'] === 4200 && snapshot()['due']['other'] === 4800, 'reopen both');
reject(['type' => 'reverse_payment', 'ref' => 'split']);
reject(['ref' => 'bad', 'allocations' => [['target' => 'bill@2026-01-01', 'amount' => 3000]]] + $payment);
reject(['ref' => 'bad', 'allocations' => [['target' => 'inv', 'amount' => 3000], ['target' => 'other', 'amount' => 1]]] + $payment);
$journal = $facts['p']['data']['journal_id'];
Native::$rows[$journal]['amount']++;
check(8200 === snapshot()['due']['inv'] && [] !== snapshot()['review'], 'native edit invalidates payment');
Native::$rows[$journal]['amount']--;

$before = Native::$rows;
$observe = ['type' => 'observe', 'ref' => 'bank1', 'provider' => 'bank', 'source' => 'event',
    'version' => 1, 'status' => 'pending', 'amount' => 4000, 'date' => '2026-01-02',
    'source_id' => 1, 'destination_id' => 3, 'description' => 'Bank debit'];
submit($observe);
check(null === snapshot()['evidence'][0]['journal_id'], 'pending not linked');
$posted = ['version' => 2, 'status' => 'posted'] + $observe;
submit($posted);
check($journal === snapshot()['evidence'][0]['journal_id'], 'first posted uniquely linked');
check([] === submit($posted), 'unchanged replay');
reject(['ref' => 'duplicate'] + $posted);
reject(['amount' => 3900] + $posted);
$review = ['type' => 'review', 'ref' => 'bank1', 'version' => 2, 'action' => 'release'];
submit($review);
check(null === snapshot()['evidence'][0]['journal_id'], 'release');
submit(['action' => 'confirm', 'journal_id' => $journal] + $review);
submit(['version' => 3, 'amount' => 3900] + $posted);
reject($review);
submit(['version' => 4, 'status' => 'withdrawn'] + $posted);
submit(['version' => 5] + $posted);
check(null === snapshot()['evidence'][0]['journal_id'] && $before === Native::$rows, 'restored needs review; cash unchanged');
submit(['ref' => 'p2', 'amount' => 4000, 'allocations' => []] + $payment);
submit(['ref' => 'bank2', 'source' => 'two'] + $posted);
$ambiguous = snapshot()['evidence'][1];
check(null === $ambiguous['journal_id'] && 2 === count($ambiguous['candidates']), 'no tie-breaking');
submit(['action' => 'confirm', 'ref' => 'bank2', 'journal_id' => $journal] + $review);
reject(['action' => 'confirm', 'version' => 5, 'journal_id' => $journal] + $review);
Native::$rows[$journal]['amount']++;
check(null === snapshot()['evidence'][1]['journal_id'], 'native drift invalidates link');
Native::$rows[$journal]['amount']--;

$facts['pay'] = ['kind' => 'schedule', 'ref' => 'pay', 'data' => ['anchor' => '2026-01-01',
    'cadence' => 'monthly', 'direction' => 'in', 'amount' => 20000, 'account_id' => 1]];
$deposit = ['type' => 'observe', 'ref' => 'bank3', 'provider' => 'bank', 'source' => 'three',
    'version' => 1, 'status' => 'posted', 'amount' => 7000, 'date' => '2026-01-03',
    'source_id' => 2, 'destination_id' => 1, 'description' => 'Payroll', 'posting' => 'deposit'];
submit($deposit);
$jan = 'pay@2026-01-01';
$feb = 'pay@2026-02-01';
check(20000 === snapshot()['due'][$jan], 'observation not income');
$receipt = ['type' => 'review', 'ref' => 'bank3', 'version' => 1, 'action' => 'post',
    'payment_ref' => 'salary', 'allocations' => [['target' => $jan, 'amount' => 7000, 'full' => true]]];
submit($receipt);
check(0 === snapshot()['due'][$jan] && 20000 === snapshot()['due'][$feb], 'replacement for January alone');
reject(['payment_ref' => 'again'] + $receipt);
$id = $facts['salary']['data']['journal_id'];
reject(['type' => 'link_payment', 'ref' => 'again', 'journal_id' => $id, 'allocations' => []]);
$allocate = ['type' => 'allocate', 'ref' => 'salary', 'allocations' => []];
submit($allocate);
check(20000 === snapshot()['due'][$jan], 'unlink reopens');
submit(['allocations' => [['target' => $jan, 'amount' => 7000]]] + $allocate);
check(13000 === snapshot()['due'][$jan], 'partial receipt');
submit(['action' => 'release', 'ref' => 'bank3', 'version' => 1] + $review);
reject(['payment_ref' => 'again'] + $receipt);
check(isset(Native::$rows[$id]), 'receipt survives release');
print "settlement OK\n";
