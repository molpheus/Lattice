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
    echo "Usage: php benchmarks/compiled.php [--iterations=10000] [--warmup=1000] [--format=text|json]\n";
    exit(0);
}
$runner = new Runner($options);
$report = [
    'schema_version' => 1,
    'measured_at_utc' => gmdate('c'),
    'environment' => environment(),
    'config' => [
        'iterations' => $options->iterations, 'warmup' => $options->warmup,
        'latency_unit' => 'microseconds', 'percentile_method' => 'nearest_rank',
        'scope' => 'in_process_cli',
    ],
    'cases' => [],
    'notes' => [
        'Warm runs exclude build/load; bootstrap cases include registration, compile/load and file I/O.',
        'compiled bootstrap verifies sources; compiled-contracts bootstrap checks contracts and artifact integrity only.',
        'All cases exclude PHP process startup, HTTP and application I/O; class loading is already warm.',
        'Latency includes callback/timer overhead; serial it/s also includes sample recording.',
    ],
];
foreach (['single' => false, 'diamond' => true] as $name => $diamond) {
    $file = sys_get_temp_dir() . '/lattice-compiled-bench-' . bin2hex(random_bytes(8)) . '.php';
    try {
        $interpreted = Workload::application($diamond)->compile();
        Workload::application($diamond)->build($file);
        $compiled = Workload::application($diamond)->loadCompiled($file);
        $input = new Seed(21);
        foreach (['interpreted' => $interpreted, 'compiled' => $compiled] as $mode => $app) {
            if ($app->plan('benchmark')->isCompiled() !== ($mode === 'compiled') || $app->run('benchmark', $input)->value !== ($diamond ? 84 : 42)) {
                throw new \RuntimeException('Benchmark plan mode or result is incorrect.');
            }
            $report['cases'][] = ['name' => "{$name}.{$mode}.run", 'workload' => $name, 'mode' => $mode, 'includes_bootstrap' => false, ...$runner->measure(static fn (): object => $app->run('benchmark', $input))];
        }
        foreach (['interpreted', 'compiled', 'compiled-contracts'] as $mode) {
            $operation = static function () use ($diamond, $mode, $file, $input): object {
                $app = Workload::application($diamond);
                if ($mode === 'interpreted') { $app->compile(); } else { $app->loadCompiled($file, verifySources: $mode === 'compiled'); }
                return $app->run('benchmark', $input);
            };
            $report['cases'][] = ['name' => "{$name}.{$mode}.bootstrap", 'workload' => $name, 'mode' => $mode, 'includes_bootstrap' => true, ...$runner->measure($operation)];
        }
    } finally {
        if (is_file($file)) { unlink($file); }
    }
}
$report['process_peak_memory_bytes'] = memory_get_peak_usage(true);
echo $options->format === 'json'
    ? json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL
    : renderText($report);
