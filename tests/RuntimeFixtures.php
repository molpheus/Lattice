<?php
declare(strict_types=1);
namespace Lattice\RuntimeTests;
use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Decision;
use Lattice\Outcome;
use Lattice\Runtime\Io;
use Lattice\Runtime\Resettable;

final readonly class Input { public function __construct(public bool $allowed = true, public bool $late = true) {} }
final readonly class A {}
final readonly class A2 {}
final readonly class B {}
final readonly class Done {}
final readonly class Write { public function __construct(public string $label) {} }
final class Trace implements Resettable
{
    public array $events = []; public array $writes = []; public int $resets = 0;
    public function reset(): void { ++$this->resets; }
}
final class Allowed
{
    #[Constraint]
    public function check(Input $input): Decision { return Decision::from($input->allowed); }
}
final class LateAllowed
{
    #[Constraint]
    public function check(Input $input): Decision { return Decision::from($input->late); }
}
final class Graph
{
    #[Operation(produces: A::class)]
    public function a(Input $input, Trace $trace): Outcome { $trace->events[] = 'start-a'; Io::sleep(0.02); $trace->events[] = 'end-a'; return Outcome::of(new A())->effect(new Write('a')); }
    #[Operation(produces: A2::class)]
    public function a2(A $a, Trace $trace): Outcome { $trace->events[] = 'a2'; return Outcome::of(new A2())->effect(new Write('a2')); }
    #[Operation(produces: B::class)]
    public function b(Input $input, Trace $trace): Outcome { $trace->events[] = 'start-b'; Io::sleep(0.001); $trace->events[] = 'end-b'; return Outcome::of(new B())->effect(new Write('b')); }
    #[Operation]
    public function join(A2 $a, B $b, A $shared): Done { return new Done(); }
}
final class LateGraph
{
    #[Operation(requires: [LateAllowed::class])]
    public function b(Input $input): B { return new B(); }
    #[Operation]
    public function join(A2 $a, B $b): Done { return new Done(); }
}
function application(bool $late = false): array
{
    $trace = new Trace(); $app = new Application(); $app->register(Allowed::class, LateAllowed::class);
    $graph = new Graph();
    if ($late) {
        // Register only a/a2 from the shared prefix.
        $app->register(new Prefix(), LateGraph::class);
    } else { $app->register($graph); }
    $app->resource(Trace::class, $trace);
    $app->intent('test')->input(Input::class)->require(Allowed::class)->result(Done::class);
    $app->effect(Write::class, static function (Write $write) use ($trace): void { $trace->writes[] = $write->label; });
    return [$app, $trace];
}
final class Prefix
{
    #[Operation(produces: A::class)]
    public function a(Input $input, Trace $trace): Outcome { return (new Graph())->a($input, $trace); }
    #[Operation(produces: A2::class)]
    public function a2(A $a, Trace $trace): Outcome { return (new Graph())->a2($a, $trace); }
}
final class Bomb
{
    #[Operation]
    public function execute(Input $input): Done { echo 'private stdout'; throw new \RuntimeException('private password'); }
}
final class InvalidOutcome
{
    #[Operation(produces: Done::class)]
    public function execute(Input $input): Outcome { return Outcome::of(new A()); }
}
