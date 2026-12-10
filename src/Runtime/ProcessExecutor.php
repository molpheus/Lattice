<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** Whole-Intent CPU parallelism through persistent, independently bootstrapped PHP processes. */
final class ProcessExecutor
{
    private array $children = [];
    private string $bootstrap;

    public function __construct(string $bootstrap, private readonly Codec $codec, private readonly int $workers = 2, private readonly float $timeout = 30, private readonly float $startupTimeout = 10)
    {
        $file = realpath($bootstrap);
        if ($file === false || !is_file($file) || str_contains($bootstrap, '://') || $workers < 1 || $workers > 64 || !function_exists('proc_open')) { throw new \InvalidArgumentException('A local bootstrap, proc_open and 1..64 workers are required.'); }
        Io::deadline($timeout); Io::deadline($startupTimeout); $this->bootstrap = $file;
    }

    public function run(string $intent, object ...$inputs): object { return $this->runMany([new Job($intent, $inputs)])[0]; }

    /** @param list<Job> $jobs @return list<object> */
    public function runMany(array $jobs): array
    {
        if (!array_is_list($jobs)) { throw new \InvalidArgumentException('Jobs must be a list.'); }
        $frames = []; $ids = [];
        foreach ($jobs as $job) {
            if (!$job instanceof Job || isset($ids[$job->id])) { throw new \InvalidArgumentException('Jobs need unique identities.'); }
            $ids[$job->id] = true; $frames[] = Protocol::encode(Protocol::request($job, $this->codec)) . "\n";
        }
        $count = min($this->workers, count($jobs));
        try {
            for ($i = 0; $i < $count; ++$i) { if (!isset($this->children[$i])) { $this->children[$i] = $this->start(); } }
            $results = [];
            foreach (array_chunk(array_keys($jobs), $this->workers) as $wave) {
                $tasks = [];
                foreach ($wave as $slot => $index) {
                    $tasks[$index] = function () use ($slot, $index, $jobs, $frames): object {
                        $stream = $this->children[$slot]['socket']; $deadline = Io::deadline($this->timeout);
                        Io::writeUntil($stream, $frames[$index], $deadline);
                        return Protocol::response(Protocol::readLine($stream, $deadline), $jobs[$index], $this->codec);
                    };
                }
                $results += Loop::all($tasks, $this->workers);
            }
            ksort($results, SORT_NUMERIC); return array_values($results);
        } catch (\Throwable $error) {
            // No retry: any dispatched job may already have committed its Effects.
            $this->close(); throw $error;
        }
    }

    private function start(): array
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($server === false) { throw new \RuntimeException('Cannot create private worker socket.'); }
        $process = null; $socket = null;
        try {
            stream_set_blocking($server, false);
            $address = stream_socket_get_name($server, false);
            $token = bin2hex(random_bytes(32));
            $environment = getenv();
            if (!is_array($environment)) { $environment = []; }
            $environment['LATTICE_PRIVATE_WORKER_TOKEN'] = $token;
            $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/lattice', 'worker', '--bootstrap=' . $this->bootstrap, '--connect=tcp://' . $address, '--token-env=LATTICE_PRIVATE_WORKER_TOKEN'], [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $environment, ['bypass_shell' => true]);
            if (!is_resource($process)) { throw new \RuntimeException('Cannot start PHP worker.'); }
            fclose($pipes[0]); $deadline = Io::deadline($this->startupTimeout);
            while (($socket = @stream_socket_accept($server, 0)) === false) {
                if (!proc_get_status($process)['running']) { throw new \RuntimeException('Worker bootstrap failed.'); }
                if (Loop::now() >= $deadline) { throw new \RuntimeException('Worker startup deadline exceeded.'); }
                Io::sleep(0.01);
            }
            $hello = json_decode(Protocol::readLine($socket, $deadline, 256), true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($hello) || !is_string($hello['token'] ?? null) || !hash_equals($token, $hello['token'])) { throw new \RuntimeException('Private worker authentication failed.'); }
            return ['process' => $process, 'socket' => $socket];
        } catch (\Throwable $error) {
            if (is_resource($socket)) { fclose($socket); }
            if (is_resource($process)) { proc_terminate($process, 9); proc_close($process); }
            throw $error;
        } finally { fclose($server); }
    }

    public function close(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['socket'])) { fclose($child['socket']); }
            if (is_resource($child['process'])) {
                if (proc_get_status($child['process'])['running']) { proc_terminate($child['process'], 9); }
                proc_close($child['process']);
            }
        }
        $this->children = [];
    }

    public function __destruct() { $this->close(); }
}
