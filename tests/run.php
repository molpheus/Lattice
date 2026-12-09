<?php

declare(strict_types=1);

namespace Lattice\Tests;

use Lattice\Application;
use Lattice\Attribute\Operation;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\InputException;
use Lattice\Exception\PlanningException;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/Fixtures.php';

/** Assertions stay active regardless of the PHP zend.assertions setting. */
function check(bool $condition, string $message = 'Assertion failed'): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function raises(string $type, callable $action, string $contains = ''): void
{
    try {
        $action();
    } catch (\Throwable $error) {
        check($error instanceof $type, "Expected {$type}, got " . $error::class . ': ' . $error->getMessage());
        check(str_contains($error->getMessage(), $contains), "Error lacks '{$contains}': " . $error->getMessage());
        return;
    }
    throw new \RuntimeException("Expected {$type} to be thrown.");
}

function application(?Graph $graph = null): Application
{
    $app = new Application();
    $app->register($graph ?? new Graph());
    $app->resource(Multiplier::class, DoubleValue::class);
    $app->intent('test')->input(Seed::class)->result(Result::class);
    return $app;
}

$tests = [];
$tests['backward planning orders a diamond and computes shared facts once'] = static function (): void {
    $graph = new Graph();
    $app = application($graph)->compile();
    $plan = $app->plan('test');
    check(array_map(static fn ($step) => $step->method, $plan->steps) === ['shared', 'left', 'right', 'finish']);
    $result = $app->run('test', new Seed(3));
    check($result instanceof Result);
    check($result->left->shared->value === 6);
    check($result->left->shared === $result->right->shared);
    check($graph->calls === 1);
    check($app->plan('test') === $plan, 'Compiled plan should be cached.');
};

$tests['each run has a fresh context'] = static function (): void {
    $graph = new Graph();
    $app = application($graph);
    $first = $app->run('test', new Seed(2));
    $second = $app->run('test', new Seed(7));
    check($first->left->shared->value === 4 && $second->left->shared->value === 14);
    check($first->left->shared !== $second->left->shared && $graph->calls === 2);
};

$tests['zero-input operations can produce an interface-typed result'] = static function (): void {
    $app = new Application();
    $app->register(new class {
        #[Operation]
        public function execute(): InputContract
        {
            return new ContractFact();
        }
    });
    $app->intent('constant')->result(InputContract::class);
    check($app->run('constant') instanceof ContractFact);
    check($app->run('constant') !== $app->run('constant'));
};

$tests['multiple input objects are bound by type rather than argument position'] = static function (): void {
    $app = new Application();
    $app->register(new class {
        #[Operation]
        public function execute(Seed $seed, Shared $shared): Left
        {
            return new Left(new Shared($seed->value + $shared->value));
        }
    });
    $app->intent('sum')->input(Seed::class, Shared::class)->result(Left::class);
    check($app->run('sum', new Shared(9), new Seed(2))->shared->value === 11);
};

$tests['missing dependency reports the resolution path before operations run'] = static function (): void {
    $graph = new Graph();
    $app = new Application();
    $app->register($graph);
    $app->intent('broken')->input(Seed::class)->result(Result::class);
    raises(PlanningException::class, fn () => $app->compile(), Multiplier::class);
    check($graph->calls === 0);
};

$tests['cycles are rejected with a path'] = static function (): void {
    $app = new Application();
    $app->register(Cycle::class);
    $app->intent('cycle')->result(CycleA::class);
    raises(PlanningException::class, fn () => $app->compile(), CycleA::class . ' -> ' . CycleB::class . ' -> ' . CycleA::class);
};

$tests['ambiguous producers are rejected'] = static function (): void {
    $app = application();
    $app->register(OtherShared::class);
    raises(PlanningException::class, fn () => $app->compile(), 'ambiguous producers');
};

$tests['unreachable operations are excluded'] = static function (): void {
    $app = application()->register(Unreachable::class);
    check(count($app->plan('test')->steps) === 4);
    check($app->run('test', new Seed(1)) instanceof Result);
};

$tests['required, duplicate and undeclared inputs fail before any operation runs'] = static function (): void {
    $graph = new Graph();
    $app = application($graph);
    raises(InputException::class, fn () => $app->run('test'), 'Missing required input');
    raises(InputException::class, fn () => $app->run('test', new Seed(1), new Seed(2)), 'Duplicate input');
    raises(InputException::class, fn () => $app->run('test', new Shared(99)), 'exactly one declared input');
    check($graph->calls === 0);
};

$tests['computed result cannot be injected as an undeclared fact'] = static function (): void {
    $app = application();
    raises(InputException::class, fn () => $app->run('test', new Seed(1), new Shared(999)));
};

$tests['an input can itself satisfy the result'] = static function (): void {
    $app = new Application();
    $app->intent('identity')->input(Seed::class)->result(Seed::class);
    $seed = new Seed(5);
    check($app->run('identity', $seed) === $seed);
    check($app->plan('identity')->steps === []);
};

$tests['interface inputs accept concrete objects without implicit producer matching'] = static function (): void {
    $app = new Application();
    $app->intent('identity')->input(InputContract::class)->result(InputContract::class);
    $fact = new ContractFact();
    check($app->run('identity', $fact) === $fact);
    $app->intent('unresolved')->result(ContractFact::class);
    raises(PlanningException::class, fn () => $app->compile(), 'unresolved dependency');
};

$tests['objects matching multiple declared inputs are rejected'] = static function (): void {
    $app = new Application();
    $app->intent('ambiguous')->input(InputContract::class, ContractFact::class)->result(InputContract::class);
    raises(InputException::class, fn () => $app->run('ambiguous', new ContractFact()), 'matched 2');
};

$tests['unused declared inputs remain required'] = static function (): void {
    $app = new Application();
    $app->intent('identity')->input(Seed::class, Shared::class)->result(Seed::class);
    raises(InputException::class, fn () => $app->run('identity', new Seed(1)), Shared::class);
};

$tests['resources can be explicit objects and cannot collide with inputs'] = static function (): void {
    $app = new Application();
    $resource = new DoubleValue();
    $app->resource(Multiplier::class, $resource);
    $app->intent('resource')->result(Multiplier::class);
    check($app->run('resource') === $resource);
    $app->intent('resource')->input(Multiplier::class);
    raises(PlanningException::class, fn () => $app->compile(), 'both input and resource');
};

$tests['wrong resources and duplicate bindings are rejected'] = static function (): void {
    $app = new Application();
    raises(DefinitionException::class, fn () => $app->resource(Multiplier::class, new Seed(1)), 'does not implement');
    raises(DefinitionException::class, fn () => $app->resource(Multiplier::class, Seed::class), 'does not implement');
    $app->resource(Multiplier::class, DoubleValue::class);
    raises(DefinitionException::class, fn () => $app->resource(Multiplier::class, DoubleValue::class), 'already registered');
};

$tests['intent and registration changes invalidate the plan cache'] = static function (): void {
    $app = application();
    $old = $app->plan('test');
    $app->intent('test')->result(Shared::class);
    $next = $app->plan('test');
    check($old !== $next && count($next->steps) === 1);
    $app->register(OtherShared::class);
    raises(PlanningException::class, fn () => $app->run('test', new Seed(1)), 'ambiguous producers');
    // A previously obtained immutable plan remains a snapshot of its definition.
    check($old->execute(new Seed(1)) instanceof Result);
};

$tests['adding a resource invalidates a plan which no longer needs a producer'] = static function (): void {
    $app = application();
    $old = $app->plan('test');
    $shared = new Shared(99);
    $app->resource(Shared::class, $shared);
    check(count($app->plan('test')->steps) === 3);
    check($app->run('test', new Seed(1))->left->shared === $shared);
    check($app->plan('test') !== $old);
};

$tests['compile validates all intents atomically'] = static function (): void {
    $app = application();
    $app->plan('test');
    $app->intent('incomplete');
    raises(DefinitionException::class, fn () => $app->run('test', new Seed(1)), 'no result type');
    $app->intent('incomplete')->input(Seed::class)->result(Seed::class);
    check($app->run('test', new Seed(1)) instanceof Result);
};

$tests['operation exceptions propagate and do not poison subsequent contexts'] = static function (): void {
    $app = new Application();
    $app->register(Throwing::class);
    $app->intent('throw')->input(Seed::class)->result(Shared::class);
    raises(\DomainException::class, fn () => $app->run('throw', new Seed(-1)), 'negative seed');
    check($app->run('throw', new Seed(10))->value === 10);
};

$tests['constructor dependencies require explicit operation instances'] = static function (): void {
    $app = new Application();
    raises(DefinitionException::class, fn () => $app->register(NeedsConstruction::class), 'explicitly constructed instance');
    $app->register(new NeedsConstruction(5));
    $app->intent('offset')->input(Seed::class)->result(Shared::class);
    check($app->run('offset', new Seed(2))->value === 7);
};

$tests['duplicate registration is rejected atomically'] = static function (): void {
    $app = new Application();
    $app->register(Graph::class);
    raises(DefinitionException::class, fn () => $app->register(OtherShared::class, Graph::class), 'already registered');
    $app->resource(Multiplier::class, DoubleValue::class);
    $app->intent('test')->input(Seed::class)->result(Result::class);
    check($app->run('test', new Seed(2)) instanceof Result);
};

$tests['definition errors are explicit'] = static function (): void {
    $app = new Application();
    raises(DefinitionException::class, fn () => $app->intent('  '), 'empty');
    raises(DefinitionException::class, fn () => $app->run('missing'), 'Unknown intent');
    raises(DefinitionException::class, fn () => $app->intent('test')->input('int'), 'class or interface');
    $intent = $app->intent('test')->input(Seed::class);
    raises(DefinitionException::class, fn () => $intent->input(Shared::class, Seed::class), 'duplicate input');
    check($intent->inputs() === [Seed::class], 'Failed input changes should be atomic.');
    raises(DefinitionException::class, fn () => $app->register(new \stdClass()), 'no #[Operation]');
};

$invalid = [
    'scalar parameter' => new class {
        #[Operation] public function execute(int $value): Shared { return new Shared($value); }
    },
    'missing parameter type' => new class {
        #[Operation] public function execute($value): Shared { return new Shared(1); }
    },
    'nullable parameter' => new class {
        #[Operation] public function execute(?Seed $seed): Shared { return new Shared(1); }
    },
    'union parameter' => new class {
        #[Operation] public function execute(Seed|Shared $seed): Shared { return new Shared(1); }
    },
    'reference parameter' => new class {
        #[Operation] public function execute(Seed &$seed): Shared { return new Shared(1); }
    },
    'variadic parameter' => new class {
        #[Operation] public function execute(Seed ...$seed): Shared { return new Shared(1); }
    },
    'optional parameter' => new class {
        #[Operation] public function execute(Seed $seed = new Seed(1)): Shared { return new Shared(1); }
    },
    'void return' => new class {
        #[Operation] public function execute(): void {}
    },
    'missing return type' => new class {
        #[Operation] public function execute() { return new Shared(1); }
    },
    'nullable return' => new class {
        #[Operation] public function execute(): ?Shared { return null; }
    },
    'union return' => new class {
        #[Operation] public function execute(): Seed|Shared { return new Shared(1); }
    },
    'self return' => new class {
        #[Operation] public function execute(): self { return $this; }
    },
    'static method' => new class {
        #[Operation] public static function execute(): Shared { return new Shared(1); }
    },
    'protected method' => new class {
        #[Operation] protected function execute(): Shared { return new Shared(1); }
    },
    'reference return' => new class {
        private Shared $shared;
        #[Operation] public function &execute(): Shared { return $this->shared; }
    },
];
foreach ($invalid as $name => $operation) {
    $tests["reject unsupported signature: {$name}"] = static function () use ($operation): void {
        raises(DefinitionException::class, fn () => (new Application())->register($operation));
    };
}

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS {$name}\n";
    } catch (\Throwable $error) {
        ++$failures;
        fwrite(STDERR, "FAIL {$name}\n{$error}\n");
    }
}
printf("\n%d tests, %d failures\n", count($tests), $failures);
exit($failures === 0 ? 0 : 1);
