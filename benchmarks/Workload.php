<?php

declare(strict_types=1);

namespace Lattice\Benchmarks;

use Lattice\Application;
use Lattice\Attribute\Operation;

final readonly class Seed
{
    public function __construct(public int $value)
    {
    }
}

final readonly class Shared
{
    public function __construct(public int $value)
    {
    }
}

final readonly class Left
{
    public function __construct(public int $value)
    {
    }
}

final readonly class Right
{
    public function __construct(public int $value)
    {
    }
}

final readonly class Result
{
    public function __construct(public int $value)
    {
    }
}

interface Multiplier
{
    public function apply(int $value): int;
}

final class DoubleValue implements Multiplier
{
    public function apply(int $value): int
    {
        return $value * 2;
    }
}

final class Operations
{
    #[Operation]
    public function shared(Seed $seed, Multiplier $multiplier): Shared
    {
        return new Shared($multiplier->apply($seed->value));
    }

    #[Operation]
    public function left(Shared $shared): Left
    {
        return new Left($shared->value + 1);
    }

    #[Operation]
    public function right(Shared $shared): Right
    {
        return new Right($shared->value - 1);
    }

    #[Operation]
    public function result(Left $left, Right $right): Result
    {
        return new Result($left->value + $right->value);
    }
}

final class Workload
{
    public static function application(bool $diamond): Application
    {
        $app = new Application();
        $app->register(Operations::class);
        $app->resource(Multiplier::class, DoubleValue::class);
        $app->intent('benchmark')->input(Seed::class)->result($diamond ? Result::class : Shared::class);
        return $app;
    }

    /** @return array<string, \Closure(): mixed> */
    public static function cases(bool $diamond): array
    {
        $app = self::application($diamond)->compile();
        $plan = $app->plan('benchmark');
        $compileApp = self::application($diamond);
        $seed = new Seed(21);
        $operations = new Operations();
        $multiplier = new DoubleValue();

        return [
            'direct' => static function () use ($diamond, $seed, $operations, $multiplier): object {
                $shared = $operations->shared($seed, $multiplier);
                return $diamond
                    ? $operations->result($operations->left($shared), $operations->right($shared))
                    : $shared;
            },
            'plan.execute' => static fn (): object => $plan->execute($seed),
            'app.run' => static fn (): object => $app->run('benchmark', $seed),
            'compile' => static fn (): Application => $compileApp->compile(),
            // Class loading is already warm; this is not a fresh PHP process.
            'bootstrap.run' => static fn (): object => self::application($diamond)->run('benchmark', $seed),
        ];
    }
}
