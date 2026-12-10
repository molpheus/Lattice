<?php
declare(strict_types=1);
namespace Lattice\Benchmarks;

use Lattice\Example\Runtime\Task;
use Lattice\Runtime\Job;
use Lattice\Runtime\ProcessExecutor;
use function Lattice\Example\Runtime\application;
use function Lattice\Example\Runtime\codec;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/Support.php';
require dirname(__DIR__) . '/examples/RuntimeApplication.php';
$args = array_slice($argv, 1);
foreach (['iterations' => 20, 'warmup' => 2] as $key => $default) {
    if (!array_filter($args, static fn (string $arg): bool => str_starts_with($arg, '--' . $key . '='))) { $args[] = '--' . $key . '=' . $default; }
}
try { $options = Options::parse($args); } catch (\InvalidArgumentException $error) { fwrite(STDERR, $error->getMessage() . PHP_EOL); exit(2); }
if ($options->help) { echo "Usage: php benchmarks/runtime.php [--iterations=20] [--warmup=2] [--format=text|json]\n"; exit(0); }
$runner = new Runner($options); $app = application()->compile();
$jobs = array_map(static fn (int $value): Job => new Job('calculate', [new Task($value, 10)]), [21, 22, 23, 24]);
$pool = new ProcessExecutor(dirname(__DIR__) . '/examples/worker.php', codec(), workers: 2);
$report = ['schema_version' => 1, 'measured_at_utc' => gmdate('c'), 'environment' => environment(),
    'config' => ['iterations' => $options->iterations, 'warmup' => $options->warmup, 'latency_unit' => 'microseconds', 'scope' => 'four_intent_batch', 'jobs_per_batch' => 4, 'workers' => 2, 'waits_per_intent' => 2, 'wait_ms' => 10],
    'cases' => [], 'notes' => [
        'Every sample runs four Intents, each with two independent cooperative 10 ms waits; this models I/O latency, not CPU work or an HTTP service.',
        'Process pool cases include JSON encoding, socket transport, worker reset and decoding; startup is recorded separately and excluded from warm samples.',
        'Sequential and concurrent cases include Application::reset() after each Intent. Concurrent I/O still processes the four Intents serially.',
        'The process pool has two workers, each using concurrent I/O within its Intent. Results are validated and no speed threshold determines test success.',
    ]];
try {
    $start = hrtime(true); $warm = $pool->runMany($jobs); $report['pool_first_batch_including_startup_ms'] = (hrtime(true) - $start) / 1e6;
    $report['worker_pids'] = array_values(array_unique(array_column($warm, 'pid')));
    $check = static function (array $results): void {
        if (array_column($results, 'value') !== [42, 44, 46, 48] || array_column($results, 'jobCount') !== [1, 1, 1, 1]) { throw new \RuntimeException('Runtime benchmark result mismatch.'); }
    };
    $check($warm);
    foreach (['sequential', 'concurrent_io', 'process_pool'] as $mode) {
        $operation = static function () use ($mode, $jobs, $app, $pool, $check): void {
            if ($mode === 'process_pool') { $results = $pool->runMany($jobs); }
            else {
                $results = [];
                foreach ($jobs as $job) {
                    try { $results[] = $mode === 'sequential' ? $app->run($job->intent, ...$job->inputs) : $app->runConcurrent($job->intent, ...$job->inputs); }
                    finally { $app->reset(); }
                }
            }
            $check($results);
        };
        $report['cases'][] = ['name' => 'batch.' . $mode, ...$runner->measure($operation)];
    }
    $report['process_peak_memory_bytes'] = memory_get_peak_usage(true);
} finally { $pool->close(); }
echo $options->format === 'json' ? json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    : renderText($report) . sprintf("First batch including process startup: %.2f ms\n", $report['pool_first_batch_including_startup_ms']);
