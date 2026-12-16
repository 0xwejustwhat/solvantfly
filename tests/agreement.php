<?php

declare(strict_types=1);

use FireflyIII\Financial\Agreement;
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

function checkValue(mixed $want, mixed $got): void
{
    if ($got !== $want) {
        throw new RuntimeException(var_export(compact('want', 'got'), true));
    }
}

function submit(array $facts, array $cmd): array
{
    $handler = in_array($cmd['type'], Schedule::TYPES, true) ? Schedule::class : Agreement::class;
    return array_column($handler::apply(new UserGroup(), $cmd, $facts), null, 'ref') + $facts;
}

function snapshot(array $facts, string $through = '2026-02-28', int $paid = 0): array
{
    $out = ['occurrences' => [], 'agreements' => []];
    Schedule::render($facts, '2026-01-01', $through, $out);
    foreach ($out['occurrences'] as $i => $item) {
        if ('card@2026-01-01' === $item['id']) {
            $out['occurrences'][$i]['remaining'] -= $paid;
        }
    }
    Agreement::render($facts, '2026-01-01', $through, $out);
    return $out;
}

function invalid(array $facts, array $cmd): void
{
    try {
        submit($facts, $cmd);
    } catch (ValidationException) {
        return;
    }
    throw new RuntimeException('Unexpected acceptance '.json_encode($cmd));
}

$bill = ['type' => 'schedule', 'ref' => 'rent', 'direction' => 'out', 'name' => 'Rent',
    'amount' => 60000, 'anchor' => '2026-01-01'];
$base = submit([], $bill);
$split = ['type' => 'arrangement', 'ref' => 'split', 'occurrence' => 'rent@2026-01-01',
    'status' => 'proposed', 'covered' => 60000, 'installments' => [
        ['amount' => 30000, 'date' => '2026-01-02'], ['amount' => 30000, 'date' => '2026-02-02'],
    ], 'fee' => ['amount' => 1000, 'date' => '2026-01-02']];
$proposal = submit($base, $split);
checkValue([60000], array_column(snapshot($proposal)['occurrences'], 'remaining'));
$confirm = ['type' => 'confirm_arrangement', 'ref' => 'split'];
$confirmed = submit($proposal, $confirm);
checkValue(61000, array_sum(array_column(snapshot($confirmed)['occurrences'], 'remaining')));
invalid($confirmed, $confirm);
invalid($confirmed, ['ref' => 'other', 'status' => 'confirmed'] + $split);
invalid($base, ['covered' => 59999] + $split);
invalid($base, ['occurrence' => 'rent@2026-01-02'] + $split);
$partial = submit($base, ['status' => 'confirmed', 'covered' => 40000, 'installments' => [
    ['amount' => 9500, 'date' => '2026-01-01'], ['amount' => 30500, 'date' => '2026-05-01'],
]] + $split);
$read = snapshot($partial);
checkValue(30500, $read['agreements'][0]['installments'][1]['amount']);
checkValue(30500, array_sum(array_column($read['occurrences'], 'remaining')));
checkValue(20000, array_column($read['occurrences'], 'remaining', 'id')[$split['occurrence']]);
checkValue(20000, array_column($read['occurrences'], 'arithmetic_amount', 'id')[$split['occurrence']]);
$legacy = $partial;
$legacy['rent']['data']['amount'] = 30000;
$changed = snapshot($legacy);
checkValue(0, array_column($changed['occurrences'], 'remaining', 'id')[$split['occurrence']]);
checkValue('target_changed', $changed['review'][0]['reason']);
$edit = ['type' => 'schedule_exception', 'ref' => 'rent', 'original_date' => '2026-01-01', 'amount' => 65000];
invalid(submit($proposal, $edit), $confirm);
invalid($partial, ['amount' => 30000] + $edit);
invalid($partial, ['type' => 'schedule_end', 'ref' => 'rent', 'effective_from' => '2026-01-01']);
invalid($partial, ['ref' => 'split-part-0'] + $edit);
print "arrangements passed\n";

$card = submit([], ['ref' => 'card', 'amount' => 25000] + $bill);
$calc = ['basis' => 25000, 'rate_bps' => 200, 'period' => 'single', 'precision' => 'minor', 'rounding' => 'half_up'];
$charge = ['type' => 'charge', 'ref' => 'interest', 'category' => 'interest', 'occurrence' => 'card@2026-01-01',
    'date' => '2026-01-15', 'status' => 'assessed'];
$interest = submit($card, $charge + ['calculation' => $calc]);
checkValue(500, $interest['interest']['data']['amount']);
$fee = ['ref' => 'fee', 'category' => 'fee', 'amount' => 300] + $charge;
$charged = submit($interest, $fee);
checkValue(20800, array_sum(array_column(snapshot($charged, '2026-02-01', 5000)['occurrences'], 'remaining')));
invalid($charged, $fee);
foreach (array_keys($calc) as $key) {
    invalid($card, $charge + ['calculation' => array_diff_key($calc, [$key => true])]);
}
$estimated = submit($card, ['status' => 'estimated', 'calculation' => ['basis' => 25] + $calc] + $charge);
checkValue(1, $estimated['interest']['data']['amount']);
checkValue(25000, array_sum(array_column(snapshot($estimated)['occurrences'], 'remaining')));
print "charges passed\n";

$option = ['total' => 25000, 'condition' => 'requires approval', 'installments' => [
    ['amount' => 5000, 'date' => '2026-01-05'], ['amount' => 20000, 'date' => '2026-04-01'],
]];
$terms = ['type' => 'agreement', 'ref' => 'terms', 'schedule' => 'card', 'product' => 'card',
    'effective_from' => '2026-01-01', 'effective_to' => '2026-03-01', 'minimum' => 5000,
    'statement_balance' => 25000, 'unsupported' => ['variable grace'], 'alternatives' => [$option]];
$read = snapshot(submit($card, $terms));
checkValue([25000], array_column($read['occurrences'], 'remaining'));
checkValue(['terms'], $read['occurrences'][0]['agreement_refs']);
checkValue(null, $read['agreements'][0]['apr_bps']);
checkValue(null, $read['agreements'][0]['reported_available']);
checkValue(['variable grace'], $read['agreements'][0]['unsupported']);
checkValue([$option], $read['agreements'][0]['alternatives']);
invalid($card, ['alternatives' => [['total' => 24999] + $option]] + $terms);
invalid($card, ['alternatives' => [['latest' => '2026-03-01'] + $option]] + $terms);
invalid($card, ['effective_to' => '2025-11-01'] + $terms);
invalid($card, ['minimum' => -1] + $terms);
invalid($card, ['schedule' => 'unknown'] + $terms);
$future = snapshot(submit($card, ['effective_from' => '2026-01-02'] + $terms));
checkValue(false, $future['agreements'][0]['active']);
checkValue([], $future['occurrences'][0]['agreement_refs'] ?? []);
print "terms passed\n";
