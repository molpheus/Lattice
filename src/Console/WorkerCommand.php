<?php
declare(strict_types=1);
namespace Lattice\Console;

use Lattice\Runtime\Worker;

final class WorkerCommand
{
    public function run(array $arguments): int
    {
        $options = ['bootstrap' => 'worker.php', 'max-jobs' => '0']; $seen = [];
        foreach ($arguments as $argument) {
            if (!str_starts_with($argument, '--') || !str_contains($argument, '=')) { throw new \InvalidArgumentException('worker accepts --key=value options.'); }
            [$key, $value] = explode('=', substr($argument, 2), 2);
            if (!in_array($key, ['bootstrap', 'max-jobs', 'connect', 'token-env'], true) || isset($seen[$key]) || $value === '' || str_contains($value, "\0")) { throw new \InvalidArgumentException('Unknown, duplicate or empty worker option.'); }
            $options[$key] = $value; $seen[$key] = true;
        }
        if (!preg_match('/^[0-9]{1,9}$/D', $options['max-jobs'])) { throw new \InvalidArgumentException('Invalid maximum jobs.'); }
        if (str_contains($options['bootstrap'], '://')) { throw new \InvalidArgumentException('A local worker bootstrap is required.'); }
        $file = realpath($options['bootstrap']);
        if ($file === false || !is_file($file)) { throw new \RuntimeException('Worker bootstrap not found.'); }
        $level = ob_get_level(); ob_start();
        try { $worker = (static fn ($path) => require $path)($file); }
        finally { while (ob_get_level() > $level) { ob_end_clean(); } }
        if (!$worker instanceof Worker) { throw new \RuntimeException('Worker bootstrap must return Lattice\\Runtime\\Worker.'); }
        $stream = null;
        if (isset($options['connect']) || isset($options['token-env'])) {
            if (!isset($options['connect'], $options['token-env']) || !preg_match('~^tcp://127\.0\.0\.1:([0-9]{1,5})$~D', $options['connect'], $match) || (int) $match[1] < 1 || (int) $match[1] > 65535 || !preg_match('/^[A-Z_][A-Z0-9_]*$/D', $options['token-env'])) { throw new \InvalidArgumentException('Invalid private worker connection.'); }
            $token = getenv($options['token-env']);
            if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) { throw new \RuntimeException('Worker authentication token is missing.'); }
            $stream = @stream_socket_client($options['connect'], $errno, $error, 10);
            if ($stream === false) { throw new \RuntimeException('Cannot connect private worker.'); }
            fwrite($stream, json_encode(['token' => $token], JSON_THROW_ON_ERROR) . "\n"); fflush($stream);
        }
        try { return $worker->serve($stream ?? STDIN, $stream ?? STDOUT, (int) $options['max-jobs']); }
        finally { if (is_resource($stream)) { fclose($stream); } }
    }
}
