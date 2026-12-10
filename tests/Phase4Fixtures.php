<?php

declare(strict_types=1);

namespace Lattice\Phase4Tests;

use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Console\Adapter;
use Lattice\Console\Arguments;
use Lattice\Database\Connection;
use Lattice\Decision;
use Lattice\Exception\InputException;
use Lattice\Http\Request;
use Lattice\Http\Router;
use Lattice\Outcome;

final readonly class Name
{
    public function __construct(public string $value) {}
}
final readonly class Access
{
    public function __construct(public bool $allowed) {}
}
final readonly class Saved
{
    public function __construct(public string $name) {}
}
final readonly class SaveItem
{
    public function __construct(public string $name) {}
}
final readonly class QueueItem
{
    public function __construct(public string $name) {}
}
final class WriteAllowed
{
    #[Constraint]
    public function verify(Access $access): Decision { return Decision::from($access->allowed); }
}
final class CreateItem
{
    #[Operation(produces: Saved::class, requires: [WriteAllowed::class])]
    public function execute(Name $name): Outcome
    {
        if ($name->value === '') { throw new InputException('A name is required.'); }
        return Outcome::of(new Saved($name->value))->effect(new SaveItem($name->value))->effect(new QueueItem($name->value));
    }
}

function application(Connection $db): Application
{
    $app = new Application();
    $app->register(WriteAllowed::class, CreateItem::class);
    $app->resource(Connection::class, $db);
    $app->intent('item.create')->input(Name::class, Access::class)->require(WriteAllowed::class)->result(Saved::class);
    $app->effect(SaveItem::class, static fn (SaveItem $effect) => $db->execute('INSERT INTO items (name) VALUES (?)', [$effect->name]));
    $app->effect(QueueItem::class, static fn (QueueItem $effect) => $db->execute('INSERT INTO outbox (name) VALUES (?)', [$effect->name]));
    $app->transaction($db);
    return $app;
}

function http(Application $app): Router
{
    $http = new Router($app);
    $http->post('/items')->intent('item.create')->status(201)
        ->input(Name::class, static function (Request $request): Name {
            $name = $request->json()['name'] ?? null;
            if (!is_string($name)) { throw new InputException('name must be a string.'); }
            return new Name($name);
        })
        ->input(Access::class, static fn (Request $request): Access => new Access($request->header('X-Allowed') === 'yes'));
    return $http;
}

function console(Application $app): Adapter
{
    $console = new Adapter($app);
    $console->command('item:create {name}')->intent('item.create')->option('allowed', false)
        ->input(Name::class, static fn (Arguments $arguments): Name => new Name($arguments->argument('name')))
        ->input(Access::class, static fn (Arguments $arguments): Access => new Access($arguments->option('allowed', false)));
    return $console;
}
