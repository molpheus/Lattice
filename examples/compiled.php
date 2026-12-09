<?php

declare(strict_types=1);

$app = require __DIR__ . '/bootstrap.php';
$app->loadCompiled($argv[1] ?? dirname(__DIR__) . '/generated/plans.php');

echo json_encode(
    $app->run('number.double', new \Lattice\Example\Compiled\Number(21)),
    JSON_THROW_ON_ERROR,
) . PHP_EOL;
