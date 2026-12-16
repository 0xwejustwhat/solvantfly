<?php

declare(strict_types=1);

use FireflyIII\Financial\Batch;

require 'vendor/autoload.php';
assert(class_exists(Batch::class), 'Commitment batch coordinator missing');
$first = ['request_id' => 'example', 'expected_revision' => 0, 'commands' => [['type' => 'wallet'], ['type' => 'other']]];
$second = array_reverse($first, true);
assert(Batch::digest($first) === Batch::digest($second));
$second['commands'] = array_reverse($second['commands']);
assert(Batch::digest($first) !== Batch::digest($second));
$first['expected_revision'] = '0';
assert(Batch::digest($first) !== Batch::digest(array_reverse($second, true)));
print "Request identity checks passed\n";
