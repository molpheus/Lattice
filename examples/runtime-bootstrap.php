<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/RuntimeApplication.php';
$app = \Lattice\Example\Runtime\application();
$cache = getenv('LATTICE_RUNTIME_CACHE');
if (is_string($cache) && $cache !== '') { $app->loadCompiled($cache); }
return $app;
