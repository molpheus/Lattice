<?php
declare(strict_types=1);
$app = require __DIR__ . '/runtime-bootstrap.php';
return new \Lattice\Runtime\Worker($app, \Lattice\Example\Runtime\codec(), concurrent: true);
