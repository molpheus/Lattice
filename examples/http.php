<?php

declare(strict_types=1);

use Lattice\Example\Compiled\Number;
use Lattice\Http\Request;
use Lattice\Http\Router;
use function Lattice\Example\Adapters\number;

$app = require __DIR__ . '/bootstrap.php';
require __DIR__ . '/AdapterInput.php';
$cache = getenv('LATTICE_PLAN_CACHE');
if (is_string($cache) && $cache !== '') { $app->loadCompiled($cache); }
$http = new Router($app);
$http->get('/double/{value}')->intent('number.double')->bind('value', Number::class, number(...));
$http->post('/double')->intent('number.double')
    ->input(Number::class, static fn (Request $request): Number => number($request->json()['value'] ?? null));
$http->post('/double/form')->intent('number.double')
    ->input(Number::class, static fn (Request $request): Number => number($request->form()['value'] ?? null));
$http->get('/double')->intent('number.double')
    ->input(Number::class, static fn (Request $request): Number => number($request->query('value')));
$http->handleGlobals()->send();
