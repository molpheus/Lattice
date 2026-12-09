<?php

declare(strict_types=1);

namespace Lattice\Tests;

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
    public function __construct(public Shared $shared)
    {
    }
}

final readonly class Right
{
    public function __construct(public Shared $shared)
    {
    }
}

final readonly class Result
{
    public function __construct(public Left $left, public Right $right)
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
        return 2 * $value;
    }
}

final class Graph
{
    public int $calls = 0;

    // Deliberately declared in reverse dependency order.
    #[Operation]
    public function finish(Left $left, Right $right): Result
    {
        return new Result($left, $right);
    }

    #[Operation]
    public function right(Shared $shared): Right
    {
        return new Right($shared);
    }

    #[Operation]
    public function left(Shared $shared): Left
    {
        return new Left($shared);
    }

    #[Operation]
    public function shared(Seed $seed, Multiplier $multiplier): Shared
    {
        ++$this->calls;
        return new Shared($multiplier->apply($seed->value));
    }
}

final class OtherShared
{
    #[Operation]
    public function execute(Seed $seed): Shared
    {
        return new Shared($seed->value);
    }
}

final class CycleA
{
}

final class CycleB
{
}

final class Cycle
{
    #[Operation]
    public function a(CycleB $b): CycleA
    {
        return new CycleA();
    }

    #[Operation]
    public function b(CycleA $a): CycleB
    {
        return new CycleB();
    }
}

final class Unreachable
{
    #[Operation]
    public function execute(CycleA $a): CycleB
    {
        throw new \LogicException('Unreachable operation was executed.');
    }
}

final class Throwing
{
    #[Operation]
    public function execute(Seed $seed): Shared
    {
        if ($seed->value < 0) {
            throw new \DomainException('negative seed');
        }
        return new Shared($seed->value);
    }
}

final class NeedsConstruction
{
    public function __construct(private int $offset)
    {
    }

    #[Operation]
    public function execute(Seed $seed): Shared
    {
        return new Shared($seed->value + $this->offset);
    }
}

interface InputContract
{
}

final class ContractFact implements InputContract
{
}
