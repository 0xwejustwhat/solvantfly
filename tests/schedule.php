<?php

declare(strict_types=1);

use FireflyIII\Financial\Schedule;
use FireflyIII\Models\UserGroup;
use Illuminate\Validation\ValidationException;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, (string) $e);
    exit(1);
});

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(json_encode(compact('expected', 'actual')));
    }
}

function save(array $cmd, array $facts = []): array
{
    $writes = Schedule::apply(new UserGroup(), $cmd, $facts);
    same(1, count($writes));
    same('schedule', $writes[0]['kind']);
    return array_column($writes, null, 'ref') + $facts;
}

function viewSchedule(array $facts, string $through, string $asOf = '2026-01-01'): array
{
    $out = ['occurrences' => []];
    Schedule::render($facts, $asOf, $through, $out);
    return $out;
}

$pay = ['type' => 'schedule', 'ref' => 'pay', 'direction' => 'in', 'name' => 'Payday',
    'amount' => 41000, 'anchor' => '2026-01-31', 'cadence' => 'monthly'];
$original = save($pay);
$rows = viewSchedule($original, '2026-03-31')['occurrences'];
same(['pay@2026-01-31', 'pay@2026-02-28', 'pay@2026-03-31'], array_column($rows, 'id'));
same([41000, 41000, 41000], array_column($rows, 'remaining'));

foreach ([
    ['once', [], ['2026-01-31']],
    ['weekly', [], ['2026-01-31', '2026-02-07', '2026-02-14', '2026-02-21', '2026-02-28']],
    ['fortnightly', [], ['2026-01-31', '2026-02-14', '2026-02-28']],
    ['twice_monthly', ['days' => [15, 31]], ['2026-01-31', '2026-02-15', '2026-02-28']],
    ['irregular', ['dates' => ['2026-01-31', '2026-02-03', '2026-03-01']], ['2026-01-31', '2026-02-03']],
] as [$cadence, $options, $expected]) {
    $series = save(compact('cadence') + $options + $pay);
    same($expected, array_column(viewSchedule($series, '2026-02-28')['occurrences'], 'date'));
}
same(120, count(viewSchedule($original, '2035-12-31')['occurrences']));

$move = ['type' => 'schedule_exception', 'ref' => 'pay', 'original_date' => '2026-02-28',
    'date' => '2026-02-27', 'amount' => 26000];
$moved = save($move, $original);
$early = viewSchedule($moved, '2026-02-27')['occurrences'];
same(['2026-01-31', '2026-02-27'], array_column($early, 'date'));
same('pay@2026-02-28', $early[1]['id']);
$change = ['type' => 'schedule_change', 'ref' => 'pay', 'effective_from' => '2026-02-01', 'amount' => 42000];
$changed = save($change, $moved);
$ended = save(['type' => 'schedule_end', 'ref' => 'pay', 'effective_from' => '2026-04-01'], $changed);
$past = viewSchedule($ended, '2026-06-30', '2026-05-01')['occurrences'];
same([41000, 26000, 42000], array_column($past, 'remaining'));
same(['2026-01-31', '2026-02-27', '2026-03-31'], array_column($past, 'date'));
same($rows, viewSchedule($original, '2026-03-31')['occurrences']);

$bill = ['type' => 'schedule', 'ref' => 'power', 'direction' => 'out', 'name' => 'Power'];
$unknown = viewSchedule(save($bill), '2026-03-31');
same([], $unknown['occurrences']);
same('Power', $unknown['undated'][0]['name']);
same(['date', 'amount', 'account_id'], $unknown['incomplete'][0]['missing']);
$due = save(['anchor' => '2026-03-31', 'amount' => null] + $bill);
foreach (['2026-04-01', '2026-04-02'] as $today) {
    $snapshot = viewSchedule($due, $today, $today);
    same([null], array_column($snapshot['occurrences'], 'remaining'));
    same(0, $snapshot['occurrences'][0]['arithmetic_amount']);
    same('overdue', $snapshot['occurrences'][0]['status']);
}
same('missed_income', $past[0]['status']);

function rejects(callable $action): void
{
    try {
        $action();
    } catch (ValidationException) {
        return;
    }
    throw new RuntimeException('Invalid schedule accepted');
}
foreach ([['amount' => 1.5], ['amount' => -1], ['anchor' => '2026-02-29'], ['direction' => 'credit'],
    ['cadence' => 'daily'], ['cadence' => 'twice_monthly', 'days' => [30, 31]],
    ['cadence' => 'irregular', 'dates' => ['2026-01-31', '2026-01-31']], ['account_id' => 'foreign'],
    ['exceptions' => []], ['ref' => 'pay@2026-01-31']] as $bad) {
    rejects(fn () => save($bad + $pay));
}
rejects(fn () => save($pay, $original));
rejects(fn () => save(['original_date' => '2026-02-24'] + $move, $original));
rejects(fn () => save($move));
rejects(fn () => save(['anchor' => '2026-04-04'] + $change, $original));
rejects(fn () => viewSchedule($original, '2025-12-31'));

$boundary = save(['cadence' => 'irregular', 'anchor' => '2026-03-31',
    'dates' => ['2026-03-31', '2026-04-01']] + $pay);
same(['2026-03-31'], array_column(viewSchedule($boundary, '2026-03-31')['occurrences'], 'date'));
$late = save(['date' => '2026-03-02'] + $move, $original);
same(['2026-01-31'], array_column(viewSchedule($late, '2026-02-28')['occurrences'], 'date'));
same(['2026-01-31', '2026-03-02', '2026-03-31'], array_column(viewSchedule($late, '2026-03-31')['occurrences'], 'date'));
$resolved = save(['type' => 'schedule_change', 'ref' => 'power', 'effective_from' => '2026-03-31',
    'anchor' => '2026-03-31', 'amount' => 9300], save($bill));
same([9300], array_column(viewSchedule($resolved, '2026-03-31')['occurrences'], 'remaining'));
print "schedule passed\n";
