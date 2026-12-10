<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** Bounded Fiber scheduling for cooperative I/O, never CPU parallelism. */
final class Loop
{
    private static bool $active = false;
    private static bool $cancelling = false;

    public static function now(): float { return hrtime(true) / 1e9; }

    public static function run(\Closure $task): mixed { return self::all([$task])[0]; }

    /** @param array<array-key, \Closure> $tasks */
    public static function all(array $tasks, int $concurrency = 64): array
    {
        if (self::$active || $concurrency < 1) { throw new \LogicException('A positive concurrency and a non-nested event loop are required.'); }
        foreach ($tasks as $task) { if (!$task instanceof \Closure) { throw new \InvalidArgumentException('Loop tasks must be closures.'); } }
        $keys = array_keys($tasks); $tasks = array_values($tasks);
        $fibers = []; $waits = []; $results = []; $next = 0;
        self::$active = true;
        $advance = static function (int $id, ?\Throwable $error = null) use (&$fibers, &$waits, &$results): void {
            $fiber = $fibers[$id];
            $wait = !$fiber->isStarted() ? $fiber->start() : ($error === null ? $fiber->resume() : $fiber->throw($error));
            if ($fiber->isTerminated()) { $results[$id] = $fiber->getReturn(); unset($fibers[$id], $waits[$id]); }
            elseif ($wait instanceof Wait) { $waits[$id] = $wait; }
            else { throw new \LogicException('Suspend through Lattice Runtime Io only.'); }
        };
        try {
            while ($next < count($tasks) || $fibers !== []) {
                while ($next < count($tasks) && count($fibers) < $concurrency) {
                    $id = $next++; $fibers[$id] = new \Fiber($tasks[$id]); $advance($id);
                }
                if ($fibers === []) { continue; }
                $read = []; $write = []; $deadline = INF;
                foreach ($waits as $id => $wait) {
                    $deadline = min($deadline, $wait->deadline);
                    if ($wait->stream === null) { continue; }
                    if (!is_resource($wait->stream) || get_resource_type($wait->stream) !== 'stream') { throw new \RuntimeException('A waiting stream was closed.'); }
                    if ($wait->write) { $write[(int) $wait->stream] = $wait->stream; }
                    else { $read[(int) $wait->stream] = $wait->stream; }
                }
                $seconds = max(0.0, $deadline - self::now());
                if ($read === [] && $write === []) { if ($seconds > 0) { usleep((int) min($seconds * 1e6, 1000000)); } }
                else {
                    $except = null; $whole = (int) min($seconds, 1); $micros = $seconds >= 1 ? 0 : (int) ($seconds * 1e6);
                    if (@stream_select($read, $write, $except, $whole, $micros) === false) { throw new \RuntimeException('Cannot poll I/O streams.'); }
                }
                $readyRead = array_fill_keys(array_map(static fn ($s): int => (int) $s, $read), true);
                $readyWrite = array_fill_keys(array_map(static fn ($s): int => (int) $s, $write), true);
                foreach ($waits as $id => $wait) {
                    $ready = $wait->stream !== null && isset(($wait->write ? $readyWrite : $readyRead)[(int) $wait->stream]);
                    if ($ready || self::now() >= $wait->deadline) {
                        $advance($id, !$ready && $wait->stream !== null ? new \RuntimeException('I/O deadline exceeded.') : null);
                    }
                }
            }
            $ordered = [];
            foreach ($keys as $id => $key) { $ordered[$key] = $results[$id]; }
            return $ordered;
        } finally {
            self::$cancelling = true;
            foreach ($fibers as $fiber) {
                if ($fiber->isSuspended()) { try { $fiber->throw(new \RuntimeException('Concurrent execution cancelled.')); } catch (\Throwable) {} }
            }
            $fibers = []; self::$active = false; self::$cancelling = false;
        }
    }

    public static function await(Wait $wait): void
    {
        if (self::$cancelling) { throw new \RuntimeException('Concurrent execution cancelled.'); }
        if (self::$active && \Fiber::getCurrent() !== null) { \Fiber::suspend($wait); return; }
        if ($wait->stream === null) { usleep((int) max(0, ($wait->deadline - self::now()) * 1e6)); return; }
        $read = $wait->write ? [] : [$wait->stream]; $write = $wait->write ? [$wait->stream] : []; $except = null;
        $remaining = max(0.0, $wait->deadline - self::now());
        $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - floor($remaining)) * 1e6));
        if ($ready === false || $ready === 0) { throw new \RuntimeException('I/O deadline exceeded or stream polling failed.'); }
    }
}
