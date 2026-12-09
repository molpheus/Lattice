<?php

declare(strict_types=1);

namespace Lattice\Example;

use Lattice\Application;
use Lattice\Attribute\Operation;

require dirname(__DIR__) . '/autoload.php';

final readonly class UserId
{
    public function __construct(public int $value)
    {
    }
}

final readonly class UserProfile
{
    public function __construct(public int $id, public string $name, public string $email)
    {
    }
}

interface UserStorage
{
    public function find(int $id): UserProfile;
}

final class InMemoryUserStorage implements UserStorage
{
    public function find(int $id): UserProfile
    {
        return match ($id) {
            1 => new UserProfile(1, 'Alice', 'alice@example.com'),
            2 => new UserProfile(2, 'Bob', 'bob@example.com'),
            default => throw new \OutOfBoundsException("Unknown user {$id}"),
        };
    }
}

final class FetchUser
{
    #[Operation]
    public function execute(UserId $id, UserStorage $storage): UserProfile
    {
        return $storage->find($id->value);
    }
}

$app = new Application();
$app->register(FetchUser::class);
$app->resource(UserStorage::class, InMemoryUserStorage::class);
$app->intent('user.profile')->input(UserId::class)->result(UserProfile::class);
$app->compile();

foreach ($app->plan('user.profile')->steps as $index => $step) {
    printf("%02d %s -> %s\n", $index + 1, $step->id(), $step->output);
}

// Reuses the execution plan, while creating an independent Context for each run.
foreach ([1, 2] as $id) {
    echo json_encode($app->run('user.profile', new UserId($id)), JSON_THROW_ON_ERROR) . PHP_EOL;
}
