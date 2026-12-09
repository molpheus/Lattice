<?php

declare(strict_types=1);

namespace Lattice\Benchmarks;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/Support.php';
require __DIR__ . '/Workload.php';

try {
    $options = Options::parse(array_slice($argv, 1));
} catch (\InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
}

if ($options->help) {
    echo "Usage: php benchmarks/run.php [--iterations=10000] [--warmup=1000] [--format=text|json]\n";
    echo "Measures single-operation and diamond (4-operation) graphs without external I/O.\n";
    exit(0);
}

$runner = new Runner($options);
$report = [
    'schema_version' => 1,
    'measured_at_utc' => gmdate('c'),
    'environment' => environment(),
    'config' => [
        'iterations' => $options->iterations,
        'warmup' => $options->warmup,
        'percentile_method' => 'nearest_rank',
        'latency_unit' => 'microseconds',
        'scope' => 'in_process_cli_no_io',
    ],
    'cases' => [],
];
foreach (['single' => false, 'diamond' => true] as $name => $diamond) {
    foreach (Workload::cases($diamond) as $stage => $operation) {
        // Check fixture correctness outside the measured interval.
        $output = $operation();
        if ($stage === 'compile') {
            $output = $output->run('benchmark', new Seed(21));
        }
        if ($output->value !== ($diamond ? 84 : 42)) {
            throw new \RuntimeException("Incorrect output for {$name}.{$stage}");
        }
        $report['cases'][] = [
            'name' => "{$name}.{$stage}",
            'workload' => $name,
            'stage' => $stage,
            'executed_operations' => $stage === 'compile' ? 0 : ($diamond ? 4 : 1),
            ...$runner->measure($operation),
        ];
    }
}
$report['process_peak_memory_bytes'] = memory_get_peak_usage(true);

echo $options->format === 'json'
    ? json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL
    : renderText($report);
