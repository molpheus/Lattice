<?php

declare(strict_types=1);

namespace Lattice\Benchmarks;

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/benchmarks/Support.php';
require dirname(__DIR__) . '/benchmarks/Workload.php';

function check(bool $condition): void
{
    if (!$condition) {
        throw new \RuntimeException('Benchmark assertion failed.');
    }
}

$summary = Statistics::summarize([5000, 1000, 4000, 2000, 3000], 1000000);
check($summary['min_us'] == 1 && $summary['mean_us'] == 3 && $summary['p50_us'] == 3);
check($summary['p95_us'] == 5 && $summary['p99_us'] == 5 && $summary['max_us'] == 5);
check($summary['serial_iterations_per_second'] == 5000 && $summary['wall_ms'] == 1);
check(Statistics::summarize([1000], 2000)['p99_us'] == 1);

$invalidCases = [
    fn () => Statistics::summarize([], 1000),
    fn () => Statistics::summarize([-1], 1000),
    fn () => Statistics::summarize([1], 0),
    fn () => Options::parse(['--iterations=0']),
    fn () => Options::parse(['--iterations=1000001']),
    fn () => Options::parse(['--iterations=9999999999999999999']),
    fn () => Options::parse(['--warmup=-1']),
    fn () => Options::parse(['--format=xml']),
    fn () => Options::parse(['--unknown=1']),
    fn () => Options::parse(['--iterations=10', '--iterations=20']),
];
foreach ($invalidCases as $action) {
    try {
        $action();
        throw new \RuntimeException('Expected invalid measurement/option to be rejected.');
    } catch (\InvalidArgumentException) {
    }
}
$options = Options::parse(['--iterations=7', '--warmup=3', '--format=json']);
check($options->iterations === 7 && $options->warmup === 3 && $options->format === 'json');
check(Options::parse(['--help'])->help);
$calls = 0;
$measurement = (new Runner($options))->measure(static function () use (&$calls): void { ++$calls; });
check($calls === 10 && $measurement['iterations'] === 7);
check($measurement['min_us'] <= $measurement['p50_us']);
check($measurement['p50_us'] <= $measurement['p95_us'] && $measurement['p95_us'] <= $measurement['max_us']);

foreach ([false, true] as $diamond) {
    foreach (Workload::cases($diamond) as $stage => $operation) {
        $output = $operation();
        if ($stage === 'compile') {
            $output = $output->run('benchmark', new Seed(21));
        }
        check($output->value === ($diamond ? 84 : 42));
    }
}
echo "PASS benchmark statistics, options, iteration counts and workload parity\n";
