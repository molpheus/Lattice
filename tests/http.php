<?php

declare(strict_types=1);

namespace Lattice\HttpTests;

use Lattice\Application;
use Lattice\Benchmarks\Seed;
use Lattice\Benchmarks\Shared;
use Lattice\Exception\DefinitionException;
use Lattice\Http\Request;
use Lattice\Http\Response;
use Lattice\Http\Router;

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/benchmarks/Workload.php';
require __DIR__ . '/HttpFixture.php';

function check(bool $condition): void
{
    if (!$condition) {
        throw new \RuntimeException('HTTP adapter assertion failed.');
    }
}

function raises(string $type, callable $action): void
{
    try {
        $action();
    } catch (\Throwable $error) {
        check($error instanceof $type);
        return;
    }
    throw new \RuntimeException("Expected {$type}.");
}

$router = Fixture::router();
$cases = 0;
foreach ([['single', 42], ['diamond', 84]] as [$path, $expected]) {
    $response = $router->handle(new Request('GET', "/{$path}/21?ignored=1"));
    check($response->status === 200 && $response->body === '{"value":' . $expected . '}');
    check($response->headers['Content-Type'] === 'application/json');
    ++$cases;
}
check($router->handle(new Request('GET', '/single/22'))->body === '{"value":44}');
++ $cases;
foreach (['abc', '0', '-1', '1000001', '999999999999999999999', '%2F', '1.2', '%20'] as $value) {
    $response = $router->handle(new Request('GET', '/single/' . $value));
    check($response->status === 422 && $response->body === '{"error":"Invalid input."}');
    ++$cases;
}
check($router->handle(new Request('GET', '/single/1000000'))->body === '{"value":2000000}');
++ $cases;
check($router->handle(new Request('GET', '/single/%32%31'))->body === '{"value":42}');
++ $cases;
foreach (['/missing', '/single/1/extra', '/single/'] as $path) {
    $response = $router->handle(new Request('GET', $path));
    check($response->status === 404 && $response->body === '{"error":"Not found."}');
    ++$cases;
}
$response = $router->handle(new Request('POST', '/single/21'));
check($response->status === 405 && $response->headers['Allow'] === 'GET, HEAD');
++ $cases;
foreach ([['/single/21', 200], ['/single/no', 422], ['/missing', 404]] as [$path, $status]) {
    $head = $router->handle(new Request('HEAD', $path));
    $get = $router->handle(new Request('GET', $path));
    check($head->status === $status && $head->body === '');
    check((int) $head->headers['Content-Length'] === strlen($get->body));
    ++$cases;
}

$app = Fixture::application();
$invalid = new Router($app);
$invalid->get('/incomplete/{value}')->intent('single');
raises(DefinitionException::class, fn () => $invalid->compile());
$invalid = new Router($app);
$route = $invalid->get('/value/{value}')->intent('single');
raises(DefinitionException::class, fn () => $route->bind('unknown', Seed::class, Fixture::seed(...)));
raises(DefinitionException::class, fn () => $invalid->get('/value/{renamed}'));
raises(DefinitionException::class, fn () => $invalid->get('/{value}/{value}'));
raises(DefinitionException::class, fn () => $invalid->get('/bad/{value'));
raises(DefinitionException::class, fn () => $invalid->get('/bad?query=1'));
$route->bind('value', Seed::class, Fixture::seed(...));
raises(DefinitionException::class, fn () => $route->bind('value', Seed::class, Fixture::seed(...)));
$invalid->compile();
$route->intent('unknown');
check($invalid->handle(new Request('GET', '/value/21'))->status === 500);
$cases += 8;

$wrong = new Router(Fixture::application());
$wrong->get('/wrong/{value}')->intent('single')->bind('value', Seed::class, static fn (string $value): Shared => new Shared(1));
check($wrong->handle(new Request('GET', '/wrong/21'))->body === '{"error":"Internal server error."}');
++ $cases;

$failing = new Router(Fixture::application());
$failing->get('/fail/{value}')->intent('single')->bind('value', Seed::class, static function (string $value): Seed {
    throw new \RuntimeException('secret stack details');
});
$error = $failing->handle(new Request('GET', '/fail/21'));
check($error->status === 500 && !str_contains($error->body, 'secret'));
++ $cases;

raises(\InvalidArgumentException::class, fn () => new Response('bad', 999));
raises(\InvalidArgumentException::class, fn () => new Response('', headers: ['X-Test' => "value\r\nInjected: yes"]));
raises(\InvalidArgumentException::class, fn () => new Response('', headers: ["Bad\nName" => 'value']));
raises(\InvalidArgumentException::class, fn () => new Request('GET', 'relative'));
$cases += 4;

// A custom output formatter can render HTML while preserving GET/HEAD handling.
$htmlRouter = new Router(Fixture::application());
$htmlRoute = $htmlRouter->get('/html/{value}')->intent('single')->bind('value', Seed::class, Fixture::seed(...));
$htmlRoute->output(static fn (Shared $result): Response => new Response('<p>' . $result->value . '</p>', headers: ['Content-Type' => 'text/html; charset=UTF-8']));
$html = $htmlRouter->handle(new Request('GET', '/html/21'));
check($html->body === '<p>42</p>' && $html->status === 200);
$htmlHead = $htmlRouter->handle(new Request('HEAD', '/html/21'));
check($htmlHead->body === '' && (int) $htmlHead->headers['Content-Length'] === strlen($html->body));
$htmlRoute->output(static fn (Shared $result): string => 'invalid return type');
check($htmlRouter->handle(new Request('GET', '/html/21'))->status === 500);
$htmlRoute->output(static function (Shared $result): Response { throw new \RuntimeException('private formatter failure'); });
check($htmlRouter->handle(new Request('GET', '/html/21'))->body === '{"error":"Internal server error."}');
$cases += 4;
echo "PASS {$cases} HTTP adapter checks\n";
