<?php

declare(strict_types=1);

namespace Lattice\Phase4Tests;

use Lattice\Application;
use Lattice\Console\Adapter;
use Lattice\Console\Arguments;
use Lattice\Console\Result;
use Lattice\Database\Connection;
use Lattice\Example\Compiled\DoubleNumber;
use Lattice\Example\Compiled\Doubled;
use Lattice\Example\Compiled\Number;
use Lattice\Exception\DatabaseException;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\EffectException;
use Lattice\Exception\InputException;
use Lattice\Http\HttpException;
use Lattice\Http\Json;
use Lattice\Http\Request;
use Lattice\Http\Response;
use Lattice\Http\Router;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/Phase4Fixtures.php';
$unused = require dirname(__DIR__) . '/examples/bootstrap.php';

function check(bool $condition, string $message = 'Phase 4 assertion failed'): void
{
    if (!$condition) { throw new \RuntimeException($message); }
}
function raises(string $type, callable $action, ?int $status = null): void
{
    try { $action(); } catch (\Throwable $error) {
        check($error instanceof $type && ($status === null || ($error instanceof HttpException && $error->status === $status)), "Expected {$type} / {$status}; got {$error}");
        return;
    }
    throw new \RuntimeException("Expected {$type}.");
}
function math(): Application
{
    $app = new Application();
    $app->register(DoubleNumber::class);
    $app->intent('double')->input(Number::class)->result(Doubled::class);
    return $app;
}
function number(mixed $value): Number
{
    if (!is_int($value)) { throw new InputException('Expected integer.'); }
    return new Number($value);
}

$temp = sys_get_temp_dir() . '/lattice-phase4-' . bin2hex(random_bytes(6));
mkdir($temp);
$root = realpath($temp);
$tests = [];
$tests['query, header, JSON and form inputs remain explicit values'] = static function (): void {
    $request = new Request('post', '/items?page=2&tags[]=a&tags[]=b', ['CONTENT-TYPE' => 'application/json; charset=UTF-8', 'X-Test' => 'value'], '{"value":21}');
    check($request->method === 'POST' && $request->query('page') === '2' && $request->query('tags') === ['a', 'b']);
    check($request->header('x-test') === 'value' && $request->json() === ['value' => 21]);
    check((new Request('POST', '/', ['Content-Type' => 'application/vnd.example+json'], '{}'))->json() === []);
    check((new Request('POST', '/', ['Content-Type' => 'application/x-www-form-urlencoded'], 'name=Alice+Smith&tags[]=one'))->form() === ['name' => 'Alice Smith', 'tags' => ['one']]);
    raises(HttpException::class, fn () => (new Request('POST', '/', ['Content-Type' => 'application/json'], '{invalid'))->json(), 400);
    raises(HttpException::class, fn () => (new Request('POST', '/', ['Content-Type' => 'application/json'], '[1]'))->json(), 400);
    raises(HttpException::class, fn () => (new Request('POST', '/', [], '{}'))->json(), 415);
    raises(HttpException::class, fn () => (new Request('POST', '/', ['Content-Type' => 'multipart/form-data']))->form(), 415);
    raises(HttpException::class, fn () => new Request('POST', '/', body: '12345', maxBodyBytes: 4), 413);
    raises(HttpException::class, fn () => new Request('BAD METHOD', '/'), 400);
    raises(HttpException::class, fn () => new Request('GET', "/bad\npath"), 400);
    raises(HttpException::class, fn () => new Request('GET', '/', ['X-Test' => 'one', 'x-test' => 'two']), 400);
};
$tests['HTTP methods share a path, return accurate Allow and suppress empty bodies'] = static function (): void {
    $app = math();
    $http = new Router($app);
    foreach (['get', 'post', 'put', 'patch', 'delete', 'options'] as $method) {
        $route = $http->{$method}('/value')->intent('double')->input(Number::class, static fn (Request $request): Number => new Number(21));
        if ($method === 'post') { $route->status(201); }
        if ($method === 'delete') { $route->status(204); }
    }
    check($http->handle(new Request('POST', '/value'))->status === 201);
    check($http->handle(new Request('PUT', '/value'))->body === '{"value":42}');
    check($http->handle(new Request('PATCH', '/value'))->body === '{"value":42}');
    check($http->handle(new Request('OPTIONS', '/value'))->body === '{"value":42}');
    check($http->handle(new Request('DELETE', '/value'))->body === '');
    $head = $http->handle(new Request('HEAD', '/value'));
    check($head->status === 200 && $head->body === '' && (int) $head->headers['Content-Length'] === strlen('{"value":42}'));
    $bad = $http->handle(new Request('TRACE', '/value'));
    check($bad->status === 405 && $bad->headers['Allow'] === 'GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS');
    $postOnly = new Router($app);
    $postOnly->post('/post')->intent('double')->input(Number::class, static fn () => new Number(1));
    check($postOnly->handle(new Request('HEAD', '/post'))->status === 405);
    raises(DefinitionException::class, fn () => $http->get('/value'));
    raises(DefinitionException::class, fn () => $http->map([], '/none'));
    raises(DefinitionException::class, fn () => $http->map('CONNECT', '/none'));
    $empty = new Response('ignored', 204, ['content-length' => '100']);
    check($empty->body === '' && !isset($empty->headers['content-length']) && !isset($empty->withoutBody()->headers['Content-Length']));
};
$tests['empty statuses and HEAD transformations agree across header casing and repeated calls'] = static function (): void {
    check((new Response('ignored', 205))->body === '');
    check(Json::response(INF, 205)->body === '');
    $head = (new Response('abc', headers: ['content-length' => '99']))->withoutBody();
    check($head->headers === ['Content-Length' => '3'] && $head->withoutBody()->headers === $head->headers);
    $chunked = (new Response('abc', headers: ['Transfer-Encoding' => 'chunked', 'content-length' => '3']))->withoutBody();
    check($chunked->headers === ['Transfer-Encoding' => 'chunked']);
    $json = Json::response([], headers: ['Content-Type' => 'text/plain', 'content-type' => 'text/html', 'Cache-Control' => 'public', 'cache-control' => 'public']);
    check(!isset($json->headers['content-type']) && $json->headers['Content-Type'] === 'application/json');
    check(!isset($json->headers['cache-control']) && $json->headers['Cache-Control'] === 'no-cache, private');
    raises(\InvalidArgumentException::class, fn () => new Response('', headers: ['X-Test' => "a\0b"]));
    raises(HttpException::class, fn () => new Request('GET', '/', ['X-Test' => "a\x01b"]), 400);
};
$tests['whole-request mapping combines route, query, headers and JSON'] = static function (): void {
    $http = new Router(math());
    $http->post('/sum/{value}')->intent('double')->input(Number::class, static function (Request $request, array $params): Number {
        return new Number((int) $params['value'] + (int) $request->query('extra') + (int) $request->header('X-Extra') + number($request->json()['value'] ?? null)->value);
    });
    check($http->handle(new Request('POST', '/sum/1?extra=2', ['Content-Type' => 'application/json', 'X-Extra' => '3'], '{"value":4}'))->body === '{"value":20}');
    check($http->handle(new Request('POST', '/sum/1', ['Content-Type' => 'application/json'], '{"value":false}'))->status === 422);
    check($http->handle(new Request('POST', '/sum/1', ['Content-Type' => 'application/json'], 'oops'))->status === 400);
    check($http->handle(new Request('POST', '/sum/1', [], '{}'))->status === 415);
    $duplicate = new Router(math());
    $duplicate->post('/double/{id}')->intent('double')->bind('id', Number::class, static fn (string $value) => new Number((int) $value))->input(Number::class, static fn () => new Number(1));
    raises(DefinitionException::class, fn () => $duplicate->compile());
};
$tests['global request errors and error-handler failures stay controlled'] = static function (): void {
    $server = $_SERVER;
    try {
        $_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/', 'CONTENT_LENGTH' => '9999999'];
        check((new Router(math()))->handleGlobals()->status === 413);
        $_SERVER['CONTENT_LENGTH'] = 'not a number';
        check((new Router(math()))->handleGlobals()->status === 400);
        $_SERVER = ['REQUEST_METHOD' => 'HEAD', 'REQUEST_URI' => 'relative'];
        $response = (new Router(math()))->handleGlobals();
        check($response->status === 400 && $response->body === '');
    } finally { $_SERVER = $server; }
    $http = new Router(math());
    $http->get('/error')->intent('double')->input(Number::class, static function (): Number { throw new \DomainException('private detail'); });
    check($http->handle(new Request('GET', '/error'))->body === '{"error":"Internal server error."}');
    $http->onError(static fn (\Throwable $error, ?Request $request): ?Response => $error instanceof \DomainException ? Json::response(['error' => 'Conflict.'], 409) : null);
    check($http->handle(new Request('GET', '/error'))->status === 409);
    $http->onError(static function (): ?Response { throw new \RuntimeException('secret'); });
    check($http->handle(new Request('GET', '/error'))->status === 500);
};
$tests['CLI arguments, options, help and output formatters are deterministic'] = static function (): void {
    $app = math();
    $cli = new Adapter($app);
    $cli->command('double {value}')->intent('double')->option('offset')->option('negate', false)
        ->input(Number::class, static function (Arguments $arguments): Number {
            if (!preg_match('/^-?[0-9]+$/D', $arguments->argument('value'))) { throw new InputException('Expected integer.'); }
            $value = (int) $arguments->argument('value') + (int) $arguments->option('offset', 0);
            return new Number($arguments->option('negate', false) ? -$value : $value);
        });
    check($cli->handle(['double', '20', '--offset', '1'])->stdout === '{"value":42}' . PHP_EOL);
    check($cli->handle(['double', '--offset=1', '20', '--negate'])->stdout === '{"value":-42}' . PHP_EOL);
    check($cli->handle(['double', '--', '-2'])->stdout === '{"value":-4}' . PHP_EOL);
    foreach ([['double'], ['double', '1', '2'], ['double', '1', '--bad'], ['double', '1', '--offset'], ['double', '1', '--negate=false'], ['double', '1', '--offset=1', '--offset=2'], ['unknown']] as $arguments) {
        $result = $cli->handle($arguments);
        check($result->exitCode === 2 && $result->stdout === '' && $result->stderr !== '');
    }
    check($cli->handle([])->exitCode === 0 && str_contains($cli->handle(['double', '--help'])->stdout, '--negate'));
    $cli->command('text {value}')->intent('double')->bind('value', Number::class, static fn (string $value) => new Number((int) $value))->output(static fn (Doubled $value): string => (string) $value->value);
    check($cli->handle(['text', '21'])->stdout === '42' . PHP_EOL);
    raises(DefinitionException::class, fn () => $cli->command('double {other}'));
    raises(DefinitionException::class, fn () => $cli->command('bad {same} {same}'));
};
$tests['CLI error responses do not leak internal exceptions'] = static function (): void {
    $cli = new Adapter(math());
    $cli->command('bad')->intent('double')->input(Number::class, static function (): Number { throw new \RuntimeException('private password'); });
    $result = $cli->handle(['bad']);
    check($result->exitCode === 1 && $result->stdout === '' && !str_contains($result->stderr, 'password'));
    $cli->onError(static fn (\Throwable $error): Result => new Result('', 'Unavailable.' . PHP_EOL, 4));
    check($cli->handle(['bad'])->exitCode === 4);
    $cli->onError(static function (): Result { throw new \RuntimeException('more secrets'); });
    check($cli->handle(['bad'])->exitCode === 1);
};
$tests['CLI launcher forwards command help and reports proper process exit codes'] = static function () use ($temp): void {
    $script = dirname(__DIR__) . '/bin/lattice';
    $bootstrap = dirname(__DIR__) . '/examples/console.php';
    $cases = [
        [['run', '--bootstrap=' . $bootstrap, 'number:double', '21'], 0, '{"value":42}'],
        [['run', '--bootstrap', $bootstrap, '--', 'number:text', '21'], 0, '42'],
        [['run', '--bootstrap=' . $bootstrap, 'number:text', '--help'], 0, 'number:text {value}'],
        [['run', '--bootstrap=' . $bootstrap, 'number:double', 'bad'], 2, ''],
        [['run', '--help'], 0, 'Usage:'],
    ];
    foreach ($cases as [$arguments, $expected, $contains]) {
        $process = proc_open([PHP_BINARY, $script, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temp);
        check(is_resource($process));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        check(proc_close($process) === $expected && str_contains($stdout, $contains), $stderr);
    }
};
$tests['database construction is lazy and connection errors hide credentials'] = static function () use ($temp): void {
    if (!class_exists(\PDO::class)) { echo "SKIP PDO adapter: enable PDO.\n"; return; }
    $db = new Connection('missingdriver:private-dsn', 'private-user', 'private-password');
    $app = math();
    $app->resource(Connection::class, $db)->transaction($db)->build($temp . '/lazy.php');
    check(!str_contains(file_get_contents($temp . '/lazy.php'), 'private-password'));
    try { $db->pdo(); throw new \RuntimeException('Expected connection failure.'); } catch (DatabaseException $error) {
        check($error->getMessage() === 'Database connection failed.' && $error->getPrevious() instanceof \PDOException);
    }
};
$tests['HTTP and CLI use the same compiled constraints and transactional database'] = static function () use ($temp): void {
    if (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) { echo "SKIP SQLite integration: enable pdo_sqlite.\n"; return; }
    foreach ([false, true] as $compiled) {
        $db = new Connection('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
        check($db->pdo() === $db->pdo() && $db->pdo()->getAttribute(\PDO::ATTR_ERRMODE) === \PDO::ERRMODE_EXCEPTION);
        $db->execute('CREATE TABLE items (name TEXT PRIMARY KEY)');
        $db->execute('CREATE TABLE outbox (name TEXT PRIMARY KEY)');
        $app = application($db);
        if ($compiled) { $app->build($temp . '/integration.php'); } else { $app->compile(); }
        $http = http($app); $console = console($app);
        $denied = $http->handle(new Request('POST', '/items', ['Content-Type' => 'application/json'], '{"name":"Denied"}'));
        check($denied->status === 403 && $console->handle(['item:create', 'Denied'])->exitCode === 3);
        check((int) $db->query('SELECT COUNT(*) FROM items')->fetchColumn() === 0);
        $created = $http->handle(new Request('POST', '/items', ['Content-Type' => 'application/json', 'X-Allowed' => 'yes'], '{"name":"Alice"}'));
        check($created->status === 201 && $created->body === '{"name":"Alice"}');
        check($console->handle(['item:create', 'Bob', '--allowed'])->exitCode === 0);
        check($app->plan('item.create')->isCompiled() === $compiled);
        $db->execute('INSERT INTO outbox VALUES (?)', ['Collision']);
        check($console->handle(['item:create', 'Collision', '--allowed'])->exitCode === 1);
        check((int) $db->query('SELECT COUNT(*) FROM items WHERE name = ?', ['Collision'])->fetchColumn() === 0);
        check($db->query('SELECT name FROM items ORDER BY name')->fetchAll() === [['name' => 'Alice'], ['name' => 'Bob']]);
        $db->pdo()->beginTransaction();
        raises(EffectException::class, fn () => $db->begin());
        check($db->pdo()->inTransaction()); $db->pdo()->rollBack();
    }
};

$failures = 0;
try {
    foreach ($tests as $name => $test) {
        try { $test(); echo "PASS {$name}\n"; } catch (\Throwable $error) { ++$failures; fwrite(STDERR, "FAIL {$name}\n{$error}\n"); }
    }
    printf("\n%d Phase 4 tests, %d failures\n", count($tests), $failures);
} finally {
    if (is_string($root) && realpath($temp) === $root) {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if (!str_starts_with($file->getPathname(), $root . DIRECTORY_SEPARATOR)) { throw new \RuntimeException('Unsafe cleanup.'); }
            if ($file->isDir() && !$file->isLink()) { rmdir($file->getPathname()); } else { unlink($file->getPathname()); }
        }
        rmdir($root);
    }
}
exit($failures === 0 ? 0 : 1);
