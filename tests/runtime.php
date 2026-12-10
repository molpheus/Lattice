<?php
declare(strict_types=1);
namespace Lattice\RuntimeTests;

use Lattice\Application;
use Lattice\Example\Runtime\Task;
use Lattice\Exception\ConstraintViolation;
use Lattice\Runtime\Codec;
use Lattice\Runtime\Io;
use Lattice\Runtime\Job;
use Lattice\Runtime\Loop;
use Lattice\Runtime\ProcessExecutor;
use Lattice\Runtime\Protocol;
use Lattice\Runtime\RemoteExecutionException;
use Lattice\Runtime\RemoteExecutor;
use Lattice\Runtime\Resettable;
use Lattice\Runtime\Worker;
use Lattice\Http\Request;
use function Lattice\Example\Runtime\application as example;
use function Lattice\Example\Runtime\codec;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/RuntimeFixtures.php';
require dirname(__DIR__) . '/examples/RuntimeApplication.php';
function check(bool $ok, string $message = 'Runtime assertion failed'): void { if (!$ok) { throw new \RuntimeException($message); } }
function raises(string $type, callable $action): \Throwable
{
    try { $action(); } catch (\Throwable $error) { check($error instanceof $type, (string) $error); return $error; }
    throw new \RuntimeException('Expected ' . $type);
}
function sockets(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error); check(is_resource($server));
    $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false)); $peer = stream_socket_accept($server, 2); fclose($server);
    check(is_resource($client) && is_resource($peer)); return [$client, $peer];
}
$root = dirname(__DIR__); $temp = sys_get_temp_dir() . '/lattice-runtime-' . bin2hex(random_bytes(6)); mkdir($temp);
$tests = [];
$tests['Fiber scheduling overlaps cooperative waits, respects limits and preserves result keys'] = static function (): void {
    $events = [];
    $task = static function (string $name) use (&$events): string { $events[] = 'start-' . $name; Io::sleep(0.01); $events[] = 'end-' . $name; return $name; };
    check(Loop::all(['a' => fn () => $task('a'), 'b' => fn () => $task('b')]) === ['a' => 'a', 'b' => 'b']);
    check(array_slice($events, 0, 2) === ['start-a', 'start-b']);
    $events = []; Loop::all([fn () => $task('a'), fn () => $task('b')], 1);
    check($events === ['start-a', 'end-a', 'start-b', 'end-b']);
    check(Loop::all([]) === []);
    raises(\LogicException::class, fn () => Loop::run(fn () => Loop::run(fn () => 1)));
    raises(\LogicException::class, fn () => Loop::run(fn () => \Fiber::suspend('unsupported')));
    $cleaned = false;
    raises(\RuntimeException::class, static function () use (&$cleaned): void { Loop::all([
        static function () use (&$cleaned): void { try { Io::sleep(1); } finally { $cleaned = true; } },
        static function (): void { throw new \RuntimeException('failed'); },
    ]); });
    check($cleaned && Loop::run(fn () => 42) === 42);
};
$tests['real socket I/O supports fragmented frames, deadlines and subsequent reuse'] = static function (): void {
    [$a, $b] = sockets();
    try {
        $result = Loop::all([
            static fn (): string => Protocol::readLine($a, Io::deadline(2)),
            static function () use ($b): void { Io::sleep(0.01); Io::write($b, 'hel'); Io::sleep(0.01); Io::write($b, "lo\nnext\n"); },
        ]);
        check($result[0] === 'hello' && Protocol::readLine($a, Io::deadline(1)) === 'next');
        raises(\RuntimeException::class, fn () => Loop::run(fn () => Io::read($a, 1, 0.01)));
        Io::write($b, "ok\n"); check(Protocol::readLine($a, Io::deadline(1)) === 'ok');
        Io::write($b, "123456\n"); raises(\RuntimeException::class, fn () => Protocol::readLine($a, Io::deadline(1), 3));
    } finally { fclose($a); fclose($b); }
};
$tests['concurrent plans preserve guards, shared Facts and plan-order Effects in both modes'] = static function () use ($temp): void {
    foreach ([false, true] as $compiled) {
        [$app, $trace] = application(); if ($compiled) { $app->build($temp . '/graph.php'); }
        raises(ConstraintViolation::class, fn () => $app->runConcurrent('test', new Input(false)));
        check($trace->events === [] && $trace->writes === []);
        check($app->runConcurrent('test', new Input()) instanceof Done);
        check(array_slice($trace->events, 0, 2) === ['start-a', 'start-b']);
        check(count(array_filter($trace->events, static fn ($e) => $e === 'start-a')) === 1);
        check($trace->writes === ['a', 'a2', 'b'], 'Effects must follow plan order, across concurrent waves.');
        check($app->plan('test')->isCompiled() === $compiled);
        raises(\Lattice\Exception\InputException::class, fn () => $app->runConcurrent('test'));
        [$late, $log] = application(true);
        if ($compiled) { $late->build($temp . '/late.php'); }
        raises(ConstraintViolation::class, fn () => $late->runConcurrent('test', new Input(true, false)));
        check($log->events !== [] && $log->writes === []);
    }
};
$tests['wire codecs reject class injection, objects, invalid mappers and non-JSON values'] = static function (): void {
    $codec = codec(); $task = new Task(21, 0);
    check($codec->decode($codec->encode($task)) == $task);
    raises(\InvalidArgumentException::class, fn () => $codec->decode(['type' => '\\stdClass', 'value' => []]));
    raises(\InvalidArgumentException::class, fn () => $codec->decode(['type' => 'task', 'value' => ['value' => new \stdClass(), 'delayMs' => 0]]));
    raises(\InvalidArgumentException::class, fn () => $codec->register('task', Input::class, fn () => [], fn () => new Input()));
    $bad = new Codec(); $bad->register('bad', Input::class, fn () => ['bad' => NAN], fn () => new Task(1));
    raises(\InvalidArgumentException::class, fn () => $bad->encode(new Input()));
    raises(\InvalidArgumentException::class, fn () => $bad->decode(['type' => 'bad', 'value' => []]));
    $job = new Job('calculate', [$task]);
    raises(\RuntimeException::class, fn () => Protocol::response('{"version":1,"id":"other","ok":true}', $job, $codec));
};
$tests['worker Context and reset hooks isolate successive successful and failed jobs'] = static function (): void {
    $worker = new Worker(example(), codec(), true);
    $call = static fn (Task $task): array => $worker->handle(Protocol::request(new Job('calculate', [$task]), codec()));
    foreach ([new Task(21, 0), new Task(-1, 0), new Task(22, 0)] as $i => $task) {
        $response = $call($task);
        if ($i === 1) { check(!$response['ok'] && $response['error']['code'] === 'forbidden'); }
        else { check($response['ok'] && codec()->decode($response['result'])->jobCount === 1); }
    }
    $bad = Protocol::request(new Job('calculate', [new Task(1, 0)]), codec()); $bad['inputs'][0]['type'] = 'unknown';
    check($worker->handle($bad)['error']['code'] === 'invalid_request');
    check($worker->handle(Protocol::request(new Job('missing'), codec()))['error']['code'] === 'invalid_input');
    $app = example(); $a = new class implements Resettable { public int $calls = 0; public function reset(): void { ++$this->calls; throw new \RuntimeException('private reset error'); } };
    $trace = new Trace(); $app->resource($a::class, $a); $app->resource(Trace::class, $trace); $app->resource(Resettable::class, $trace);
    $poisoned = new Worker($app, codec());
    $response = $poisoned->handle(Protocol::request(new Job('calculate', [new Task(1, 0)]), codec()));
    check($response['error']['code'] === 'reset_failed' && !$poisoned->healthy() && $a->calls === 1 && $trace->resets === 1);
    check(!str_contains(json_encode($response), 'private'));
};
$tests['worker NDJSON framing continues after malformed requests and honors job limits'] = static function () use ($root, $temp): void {
    $process = proc_open([PHP_BINARY, $root . '/bin/lattice', 'worker', '--bootstrap=' . $root . '/examples/worker.php', '--max-jobs=2'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temp);
    check(is_resource($process));
    $job = new Job('calculate', [new Task(21, 0)]);
    fwrite($pipes[0], "{invalid}\n" . Protocol::encode(Protocol::request($job, codec())) . "\n"); fclose($pipes[0]);
    $lines = explode("\n", trim(stream_get_contents($pipes[1]))); $errors = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($process) === 0 && count($lines) === 2 && $errors === '');
    check(json_decode($lines[0], true)['error']['code'] === 'invalid_request');
    check(Protocol::response($lines[1], $job, codec())->value === 42);
};
$tests['worker distinguishes internal contract failures from invalid caller input'] = static function (): void {
    $codec = new Codec(); $codec->register('input', Input::class, fn (Input $i) => [], fn (array $v) => new Input());
    foreach ([false, true] as $concurrent) {
        $app = new Application(); $app->register(InvalidOutcome::class); $app->intent('broken')->input(Input::class)->result(Done::class);
        $worker = new Worker($app, $codec, $concurrent);
        check($worker->handle(Protocol::request(new Job('broken', [new Input()]), $codec))['error']['code'] === 'execution_failed');
        check($worker->handle(Protocol::request(new Job('broken'), $codec))['error']['code'] === 'invalid_input');
        check($worker->handle(Protocol::request(new Job('missing'), $codec))['error']['code'] === 'invalid_input');
    }
};
$tests['persistent workers survive idle periods beyond the socket read timeout'] = static function () use ($root, $temp): void {
    $bootstrap = $temp . '/idle-worker.php';
    file_put_contents($bootstrap, '<?php ini_set("default_socket_timeout", "1"); return require ' . var_export($root . '/examples/worker.php', true) . ';');
    $pool = new ProcessExecutor($bootstrap, codec(), workers: 1, timeout: 3);
    try {
        $first = $pool->run('calculate', new Task(1, 0)); Io::sleep(1.2);
        $second = $pool->run('calculate', new Task(2, 0));
        check($first->pid === $second->pid && $second->value === 4 && $second->jobCount === 1);
    } finally { $pool->close(); }
};
$tests['worker suppresses incidental output and safely continues after an Operation failure'] = static function (): void {
    $app = new Application(); $app->register(Bomb::class); $app->intent('bomb')->input(Input::class)->result(Done::class); $app->intent('identity')->input(Input::class)->result(Input::class);
    $codec = new Codec(); $codec->register('input', Input::class, fn (Input $i) => [], fn (array $v) => new Input());
    $worker = new Worker($app, $codec); $job = new Job('bomb', [new Input()]);
    ob_start(); $response = $worker->handle(Protocol::request($job, $codec)); $noise = ob_get_clean();
    check($noise === '' && $response['error']['code'] === 'execution_failed' && !str_contains(json_encode($response), 'private'));
    check($worker->healthy() && $worker->handle(Protocol::request(new Job('identity', [new Input()]), $codec))['ok']);
};
$tests['process pool reuses independent compiled workers and preserves batch order'] = static function () use ($root, $temp): void {
    $app = example(); $app->build($temp . '/worker-plan.php');
    $previous = getenv('LATTICE_RUNTIME_CACHE'); putenv('LATTICE_RUNTIME_CACHE=' . $temp . '/worker-plan.php');
    $pool = new ProcessExecutor($root . '/examples/worker.php', codec(), workers: 2);
    try {
        $jobs = array_map(static fn (int $n): Job => new Job('calculate', [new Task($n, 5)]), [1, 2, 3, 4]);
        $results = $pool->runMany($jobs);
        check(array_column($results, 'value') === [2, 4, 6, 8]);
        check(count(array_unique(array_column($results, 'pid'))) === 2 && !in_array(getmypid(), array_column($results, 'pid'), true));
        check($results[0]->pid === $results[2]->pid && $results[1]->pid === $results[3]->pid);
        check(array_column($results, 'jobCount') === [1, 1, 1, 1]);
        check($pool->runMany([]) === []);
        raises(\InvalidArgumentException::class, fn () => $pool->runMany([$jobs[0], $jobs[0]]));
        $failure = raises(RemoteExecutionException::class, fn () => $pool->run('calculate', new Task(-1, 0)));
        check($failure->reason === 'forbidden' && $pool->run('calculate', new Task(5, 0))->value === 10);
    } finally { $pool->close(); putenv($previous === false ? 'LATTICE_RUNTIME_CACHE' : 'LATTICE_RUNTIME_CACHE=' . $previous); }
};
$tests['timed out child work is terminated and never automatically retried'] = static function () use ($root): void {
    $pool = new ProcessExecutor($root . '/examples/worker.php', codec(), workers: 1, timeout: 0.05);
    try {
        $first = $pool->run('calculate', new Task(1, 0));
        raises(\RuntimeException::class, fn () => $pool->run('calculate', new Task(1, 200)));
        $next = $pool->run('calculate', new Task(2, 0));
        check($next->pid !== $first->pid && $next->value === 4);
    } finally { $pool->close(); }
};
$tests['DB worker reset rolls back unfinished work and lazily opens a fresh connection'] = static function () use ($temp): void {
    if (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) { echo "SKIP DB reset: enable pdo_sqlite.\n"; return; }
    $db = new \Lattice\Database\Connection('sqlite:' . $temp . '/worker.sqlite');
    $db->execute('CREATE TABLE items (name TEXT)'); $old = $db->pdo(); $old->beginTransaction(); $db->execute('INSERT INTO items VALUES (?)', ['Uncommitted']);
    $db->reset(); check(!$old->inTransaction() && $db->pdo() !== $old && (int) $db->query('SELECT COUNT(*) FROM items')->fetchColumn() === 0);
};
$tests['concurrent Effects commit and roll back together using the existing transaction boundary'] = static function () use ($temp): void {
    if (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) { echo "SKIP concurrent transaction: enable pdo_sqlite.\n"; return; }
    require __DIR__ . '/Phase4Fixtures.php';
    foreach ([false, true] as $compiled) {
        $db = new \Lattice\Database\Connection('sqlite::memory:'); $db->execute('CREATE TABLE items (name TEXT PRIMARY KEY)'); $db->execute('CREATE TABLE outbox (name TEXT PRIMARY KEY)');
        $app = \Lattice\Phase4Tests\application($db); if ($compiled) { $app->build($temp . '/transaction.php'); }
        $app->runConcurrent('item.create', new \Lattice\Phase4Tests\Name('Alice'), new \Lattice\Phase4Tests\Access(true));
        check((int) $db->query('SELECT COUNT(*) FROM outbox')->fetchColumn() === 1);
        $db->execute('INSERT INTO outbox VALUES (?)', ['Collision']);
        raises(\Lattice\Exception\EffectException::class, fn () => $app->runConcurrent('item.create', new \Lattice\Phase4Tests\Name('Collision'), new \Lattice\Phase4Tests\Access(true)));
        check((int) $db->query('SELECT COUNT(*) FROM items WHERE name = ?', ['Collision'])->fetchColumn() === 0);
    }
};
$tests['HTTP worker authentication, media validation and domain errors use the same protocol'] = static function (): void {
    $worker = new Worker(example(), codec(), true); $token = str_repeat('a', 64);
    check($worker->http(new Request('POST', '/'), $token)->status === 401);
    check($worker->http(new Request('HEAD', '/'), $token)->body === '');
    check($worker->http(new Request('HEAD', '/', ['Authorization' => 'Bearer ' . $token]), $token)->body === '');
    check($worker->http(new Request('GET', '/', ['Authorization' => 'Bearer ' . $token]), $token)->status === 405);
    check($worker->http(new Request('POST', '/', ['Authorization' => 'Bearer ' . $token], '{}'), $token)->status === 415);
    $job = new Job('calculate', [new Task(21, 0)]);
    $request = new Request('POST', '/', ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], Protocol::encode(Protocol::request($job, codec())));
    $response = $worker->http($request, $token);
    check($response->status === 200 && Protocol::response($response->body, $job, codec())->value === 42);
};
$tests['remote delegation uses real HTTP and rejects authentication failures and redirects'] = static function () use ($root, $temp): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error); check(is_resource($server)); $address = stream_socket_get_name($server, false); fclose($server);
    $router = $temp . '/remote.php';
    file_put_contents($router, '<?php if ($_SERVER["REQUEST_URI"] === "/redirect") { header("Location: http://127.0.0.1:1/", true, 302); return; } require ' . var_export($root . '/examples/worker-http.php', true) . ';');
    $token = bin2hex(random_bytes(32)); $env = getenv(); $env['LATTICE_WORKER_TOKEN'] = $token;
    $process = proc_open([PHP_BINARY, '-S', $address, $router], [0 => ['pipe', 'r'], 1 => ['file', $temp . '/server.log', 'a'], 2 => ['file', $temp . '/server.log', 'a']], $pipes, $root, $env, ['bypass_shell' => true]);
    check(is_resource($process)); fclose($pipes[0]);
    try {
        $deadline = Io::deadline(5);
        do { $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1); if ($probe !== false) { fclose($probe); break; } Io::sleep(0.01); } while (Loop::now() < $deadline);
        check($probe !== false, 'HTTP worker did not start.');
        $remote = new RemoteExecutor('http://' . $address . '/worker', $token, codec(), timeout: 2);
        $result = $remote->run('calculate', new Task(21, 0)); check($result->value === 42 && $result->pid !== getmypid());
        check(raises(RemoteExecutionException::class, fn () => $remote->run('calculate', new Task(-1, 0)))->reason === 'forbidden');
        raises(\RuntimeException::class, fn () => (new RemoteExecutor('http://' . $address . '/', str_repeat('b', 64), codec()))->run('calculate', new Task(1, 0)));
        raises(\RuntimeException::class, fn () => (new RemoteExecutor('http://' . $address . '/redirect', $token, codec()))->run('calculate', new Task(1, 0)));
    } finally { proc_terminate($process, 9); proc_close($process); }
};

$failures = 0;
try {
    foreach ($tests as $name => $test) { try { $test(); echo "PASS $name\n"; } catch (\Throwable $error) { ++$failures; fwrite(STDERR, "FAIL $name\n$error\n"); } }
    printf("\n%d runtime tests, %d failures\n", count($tests), $failures);
} finally {
    $resolved = realpath($temp);
    if ($resolved !== false && str_starts_with(basename($resolved), 'lattice-runtime-')) {
        foreach (new \DirectoryIterator($resolved) as $file) { if (!$file->isDot() && $file->isFile()) { unlink($file->getPathname()); } } rmdir($resolved);
    }
}
exit($failures === 0 ? 0 : 1);
