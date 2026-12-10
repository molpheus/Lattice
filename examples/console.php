<?php

declare(strict_types=1);

use Lattice\Console\Adapter;
use Lattice\Console\Arguments;
use Lattice\Example\Compiled\Doubled;
use Lattice\Example\Compiled\Number;
use function Lattice\Example\Adapters\number;

$app = require __DIR__ . '/bootstrap.php';
require __DIR__ . '/AdapterInput.php';
$cache = getenv('LATTICE_PLAN_CACHE');
if (is_string($cache) && $cache !== '') { $app->loadCompiled($cache); }
$console = new Adapter($app);
$console->command('number:double {value}')->intent('number.double')
    ->option('negate', false)
    ->input(Number::class, static function (Arguments $arguments): Number {
        $number = number($arguments->argument('value'));
        return $arguments->option('negate', false) ? new Number(-$number->value) : $number;
    });
$console->command('number:text {value}')->intent('number.double')
    ->bind('value', Number::class, number(...))
    ->output(static fn (Doubled $result): string => (string) $result->value);
return $console;
