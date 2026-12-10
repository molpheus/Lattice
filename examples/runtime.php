<?php
declare(strict_types=1);
use Lattice\Example\Runtime\Task;
use Lattice\Runtime\Job;
use Lattice\Runtime\ProcessExecutor;
use function Lattice\Example\Runtime\codec;

$app = require __DIR__ . '/runtime-bootstrap.php';
$start = hrtime(true); $result = $app->run('calculate', new Task(21));
printf("Sequential: %.2f ms, value=%d\n", (hrtime(true) - $start) / 1e6, $result->value); $app->reset();
$start = hrtime(true); $result = $app->runConcurrent('calculate', new Task(21));
printf("Concurrent I/O: %.2f ms, value=%d\n", (hrtime(true) - $start) / 1e6, $result->value); $app->reset();
$pool = new ProcessExecutor(__DIR__ . '/worker.php', codec(), workers: 2);
try {
    $start = hrtime(true);
    $results = $pool->runMany([new Job('calculate', [new Task(21)]), new Job('calculate', [new Task(22)]), new Job('calculate', [new Task(23)]), new Job('calculate', [new Task(24)])]);
    printf("Process pool (4 jobs): %.2f ms\n", (hrtime(true) - $start) / 1e6);
    foreach ($results as $result) { echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL; }
} finally { $pool->close(); }
