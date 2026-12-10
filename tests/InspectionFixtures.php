<?php

declare(strict_types=1);

namespace Lattice\InspectionTests;

use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Decision;
use Lattice\Outcome;

final readonly class Input {}
final readonly class Missing {}
final readonly class Left {}
final readonly class Right {}
final readonly class Result {}
final readonly class Unused {}
final readonly class Effect {}
interface Store {}
final class Resource implements Store { public string $secret = 'never-serialize-resource-secret'; }
final class Allowed
{
    #[Constraint]
    public function check(Input $input): Decision { throw new \RuntimeException('Constraint must not run'); }
}
final class Split
{
    #[Operation(requires: [Allowed::class])]
    public function left(Input $input, Store $store): Left { throw new \RuntimeException('Operation must not run'); }
    #[Operation]
    public function right(Left $left): Right { throw new \RuntimeException('Operation must not run'); }
    #[Operation(produces: Result::class)]
    public function join(Left $left, Right $right): Outcome { throw new \RuntimeException('Operation must not run'); }
    #[Operation]
    public function unused(): Unused { throw new \RuntimeException('Operation must not run'); }
}
final class Alternate
{
    #[Operation]
    public function left(Input $input): Left { throw new \RuntimeException('Operation must not run'); }
}
final class Cycle
{
    #[Operation]
    public function left(Right $right): Left { throw new \RuntimeException('Operation must not run'); }
    #[Operation]
    public function right(Left $left): Right { throw new \RuntimeException('Operation must not run'); }
}
function application(bool $reverse = false): Application
{
    $app = new Application();
    $app->register(...($reverse ? [Split::class, Allowed::class] : [Allowed::class, Split::class]));
    $app->resource(Store::class, new Resource());
    $app->effect(Effect::class, static function () use ($app): void { throw new \RuntimeException('Handler must not run'); });
    $app->intent('join')->input(Input::class)->require(Allowed::class)->result(Result::class);
    $app->intent('terminal')->input(Input::class)->require(Allowed::class)->result(Input::class);
    return $app;
}
