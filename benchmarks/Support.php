<?php

declare(strict_types=1);

namespace Lattice\Benchmarks;

final readonly class Options
{
    public function __construct(
        public int $iterations = 10000,
        public int $warmup = 1000,
        public string $format = 'text',
        public bool $help = false,
    ) {
        if ($iterations < 1 || $iterations > 1000000 || $warmup < 0 || $warmup > 1000000) {
            throw new \InvalidArgumentException('iterations must be 1..1000000; warmup must be 0..1000000.');
        }
        if (!in_array($format, ['text', 'json'], true)) {
            throw new \InvalidArgumentException('format must be text or json.');
        }
    }

    /** @param list<string> $arguments */
    public static function parse(array $arguments): self
    {
        $values = [];
        foreach ($arguments as $argument) {
            if ($argument === '--help') {
                $values['help'] = true;
                continue;
            }
            if (!preg_match('/^--(iterations|warmup|format)=(.+)$/D', $argument, $match)) {
                throw new \InvalidArgumentException("Unknown option: {$argument}. Use --help.");
            }
            [, $name, $value] = $match;
            if (isset($values[$name])) {
                throw new \InvalidArgumentException("Duplicate option: --{$name}");
            }
            if ($name !== 'format') {
                if (!preg_match('/^[0-9]{1,7}$/D', $value)) {
                    throw new \InvalidArgumentException("--{$name} must be an integer in the supported range.");
                }
                $value = (int) $value;
            }
            $values[$name] = $value;
        }
        return new self(...$values);
    }
}

final class Statistics
{
    /**
     * Percentiles use nearest rank. Durations are per invocation in nanoseconds.
     * @param non-empty-list<int> $durations
     * @return array<string, int|float>
     */
    public static function summarize(array $durations, int $wallNanoseconds): array
    {
        if ($durations === [] || $wallNanoseconds <= 0) {
            throw new \InvalidArgumentException('Measurements and positive elapsed wall time are required.');
        }
        foreach ($durations as $duration) {
            if (!is_int($duration) || $duration < 0) {
                throw new \InvalidArgumentException('Durations must be non-negative integer nanoseconds.');
            }
        }
        sort($durations, SORT_NUMERIC);
        $count = count($durations);
        $percentile = static fn (float $fraction): float => $durations[(int) ceil($count * $fraction) - 1] / 1000;
        return [
            'iterations' => $count,
            'min_us' => $durations[0] / 1000,
            'mean_us' => array_sum($durations) / $count / 1000,
            'p50_us' => $percentile(0.50),
            'p95_us' => $percentile(0.95),
            'p99_us' => $percentile(0.99),
            'max_us' => $durations[$count - 1] / 1000,
            'wall_ms' => $wallNanoseconds / 1000000,
            'serial_iterations_per_second' => $count * 1000000000 / $wallNanoseconds,
        ];
    }
}

/** Standalone harness; no instrumentation is added to the runtime's hot path. */
final readonly class Runner
{
    public function __construct(private Options $options)
    {
    }

    /** @return array<string, int|float> */
    public function measure(callable $operation): array
    {
        for ($i = 0; $i < $this->options->warmup; ++$i) {
            $operation();
        }
        gc_collect_cycles();
        $durations = [];
        $wallStart = hrtime(true);
        for ($i = 0; $i < $this->options->iterations; ++$i) {
            $start = hrtime(true);
            $operation();
            $durations[] = hrtime(true) - $start;
        }
        $wallNanoseconds = hrtime(true) - $wallStart;

        return Statistics::summarize($durations, $wallNanoseconds);
    }
}

/** @return array<string, mixed> */
function environment(): array
{
    $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    $cpu = getenv('PROCESSOR_IDENTIFIER') ?: null;
    if (is_readable('/proc/cpuinfo')) {
        $info = file_get_contents('/proc/cpuinfo');
        if ($info !== false && preg_match('/^model name\s*:\s*(.+)$/m', $info, $match)) {
            $cpu = trim($match[1]);
        }
    }
    return [
        'php_version' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'os' => php_uname('s') . ' ' . php_uname('r'),
        'architecture' => php_uname('m'),
        'cpu' => $cpu,
        'opcache_enabled' => $opcache !== false && ($opcache['opcache_enabled'] ?? false),
        'jit' => $opcache === false ? null : ($opcache['jit'] ?? null),
        'xdebug_loaded' => extension_loaded('xdebug'),
        'gc_enabled' => gc_enabled(),
        'clock' => 'hrtime(true)',
    ];
}

/** @param array<string, mixed> $report */
function renderText(array $report): string
{
    $env = $report['environment'];
    $lines = [
        'Lattice intent latency benchmark',
        sprintf('PHP %s | %s | %s | OPcache %s | Xdebug %s', $env['php_version'], $env['sapi'], $env['architecture'], $env['opcache_enabled'] ? 'on' : 'off', $env['xdebug_loaded'] ? 'on' : 'off'),
        'OS: ' . $env['os'],
        'CPU: ' . ($env['cpu'] ?? 'unknown'),
        sprintf('Iterations: %d per case | Warmup: %d | Latency unit: microseconds (us)', $report['config']['iterations'], $report['config']['warmup']),
        '',
        sprintf('%-30s %10s %10s %10s %10s %10s %12s', 'Case', 'mean us', 'p50 us', 'p95 us', 'p99 us', 'max us', 'serial it/s'),
    ];
    foreach ($report['cases'] as $case) {
        $lines[] = sprintf('%-30s %10.3f %10.3f %10.3f %10.3f %10.3f %12.0f', $case['name'], $case['mean_us'], $case['p50_us'], $case['p95_us'], $case['p99_us'], $case['max_us'], $case['serial_iterations_per_second']);
    }
    $lines[] = '';
    foreach ($report['notes'] ?? [
        'In-process CLI microbenchmark; excludes HTTP, I/O, process startup and autoload.',
        'Latency includes callback/timer overhead; serial it/s also includes sample recording.',
    ] as $note) {
        $lines[] = $note;
    }
    return implode(PHP_EOL, $lines) . PHP_EOL;
}
