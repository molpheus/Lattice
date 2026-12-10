<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Compiler\Fingerprint;
use Lattice\Compiler\PhpCompiler;
use Lattice\Compiler\PlanCache;
use Lattice\Exception\CacheException;
use Lattice\Exception\DefinitionException;
use Lattice\Effects\EffectExecutor;
use Lattice\Effects\TransactionManager;
use Lattice\Testing\Simulation;

final class Application
{
    /** @var array<string, Intent> */
    private array $intents = [];
    /** @var array<string, OperationDefinition> */
    private array $operations = [];
    /** @var array<class-string, ConstraintDefinition> */
    private array $constraints = [];
    /** @var array<class-string, \Closure> */
    private array $effectHandlers = [];
    private ?TransactionManager $transaction = null;
    /** @var array<class-string, object> */
    private array $resources = [];
    /** @var array<string, ExecutionPlan>|null */
    private ?array $plans = null;

    public function register(object|string ...$operations): self
    {
        $definitions = $this->operations;
        $constraints = $this->constraints;
        foreach ($operations as $operation) {
            $target = is_string($operation) ? Type::instantiate($operation) : $operation;
            $discovered = OperationDefinition::discover($target, true);
            $guards = ConstraintDefinition::discover($target);
            if ($discovered === [] && $guards === []) {
                throw new DefinitionException($target::class . ' has no #[Operation] or #[Constraint] methods.');
            }
            foreach ($discovered as $definition) {
                if (isset($definitions[$definition->id()])) {
                    throw new DefinitionException("Operation {$definition->id()} is already registered.");
                }
                $definitions[$definition->id()] = $definition;
            }
            foreach ($guards as $guard) {
                if (isset($constraints[$guard->type()])) {
                    throw new DefinitionException("Constraint {$guard->type()} is already registered.");
                }
                $constraints[$guard->type()] = $guard;
            }
        }

        $this->operations = $definitions;
        $this->constraints = $constraints;
        $this->plans = null;
        return $this;
    }

    public function resource(string $type, object|string $resource): self
    {
        $type = Type::canonical($type);
        if (isset($this->resources[$type])) {
            throw new DefinitionException("Resource {$type} is already registered.");
        }
        if (is_string($resource)) {
            $class = Type::canonical($resource);
            if (!is_a($class, $type, true)) {
                throw new DefinitionException("Resource {$class} does not implement {$type}.");
            }
            $resource = Type::instantiate($class);
        }
        if (!$resource instanceof $type) {
            throw new DefinitionException('Resource ' . $resource::class . " does not implement {$type}.");
        }

        $this->resources[$type] = $resource;
        $this->plans = null;
        return $this;
    }

    public function intent(string $name): Intent
    {
        if (trim($name) === '') {
            throw new DefinitionException('Intent name must not be empty.');
        }
        if (!isset($this->intents[$name])) {
            $this->intents[$name] = new Intent($name, function (): void {
                $this->plans = null;
            });
            $this->plans = null;
        }

        return $this->intents[$name];
    }

    public function effect(string $type, callable $handler): self
    {
        $type = Type::canonical($type);
        $reflection = new \ReflectionClass($type);
        if ($reflection->isInterface() || $reflection->isAbstract() || isset($this->effectHandlers[$type])) {
            throw new DefinitionException("Effect {$type} needs a concrete class and exactly one handler.");
        }
        $this->effectHandlers[$type] = \Closure::fromCallable($handler);
        $this->plans = null;
        return $this;
    }

    public function transaction(TransactionManager $manager): self
    {
        $this->transaction = $manager;
        $this->plans = null;
        return $this;
    }

    public function simulate(string $intent): Simulation
    {
        return new Simulation($this->plan($intent));
    }

    public function compile(?string $cacheFile = null): self
    {
        if ($cacheFile !== null) {
            try {
                return $this->loadCompiled($cacheFile);
            } catch (CacheException) {
                return $this->build($cacheFile);
            }
        }
        // Discard earlier plans even if rebuilding subsequently fails.
        $this->plans = null;
        $plans = [];
        $planner = new Planner();
        $effectExecutor = $this->effectExecutor();
        foreach ($this->intents as $name => $intent) {
            $plans[$name] = $planner->compile($intent, array_values($this->operations), $this->resources, $this->constraints, $effectExecutor);
        }
        $this->plans = $plans;
        return $this;
    }

    /** Compile all Intents, persist direct PHP calls, and activate them. */
    public function build(string $file): self
    {
        $this->compile();
        try {
            $fingerprint = Fingerprint::calculate($this->intents, $this->operations, $this->resources, false, $this->constraints);
            $sourceFingerprint = Fingerprint::calculate($this->intents, $this->operations, $this->resources, true, $this->constraints);
            $source = (new PhpCompiler())->generate($this->plans, $fingerprint, $sourceFingerprint);
            $cache = new PlanCache();
            $cache->write($file, $source);
            $this->plans = $cache->load($file, $fingerprint, $this->intents, $this->operations, $this->resources, $sourceFingerprint, $this->constraints, $this->effectExecutor());
        } catch (\Throwable $error) {
            $this->plans = null;
            throw $error;
        }
        return $this;
    }

    /** Strict loading: missing, corrupt or stale plans fail instead of rebuilding. */
    public function loadCompiled(string $file, bool $verifySources = true): self
    {
        $this->plans = null;
        $fingerprint = Fingerprint::calculate($this->intents, $this->operations, $this->resources, false, $this->constraints);
        $sourceFingerprint = $verifySources ? Fingerprint::calculate($this->intents, $this->operations, $this->resources, true, $this->constraints) : null;
        $this->plans = (new PlanCache())->load($file, $fingerprint, $this->intents, $this->operations, $this->resources, $sourceFingerprint, $this->constraints, $this->effectExecutor());
        return $this;
    }

    /** @return array<string, ExecutionPlan> */
    public function plans(): array
    {
        if ($this->plans === null) {
            $this->compile();
        }
        return $this->plans;
    }

    public function plan(string $intent): ExecutionPlan
    {
        if (!isset($this->intents[$intent])) {
            throw new DefinitionException("Unknown intent {$intent}.");
        }
        if ($this->plans === null) {
            $this->compile();
        }

        return $this->plans[$intent];
    }

    public function run(string $intent, object ...$inputs): object
    {
        return $this->plan($intent)->execute(...$inputs);
    }

    public function runConcurrent(string $intent, object ...$inputs): object
    {
        return $this->plan($intent)->executeConcurrent($inputs);
    }

    /** Reset registered instances once each; attempt every hook even after one fails. */
    public function reset(): void
    {
        $seen = []; $failure = null;
        $targets = [...array_values($this->resources), ...array_map(static fn ($d): object => $d->target, [...array_values($this->operations), ...array_values($this->constraints)])];
        if ($this->transaction !== null) { $targets[] = $this->transaction; }
        foreach ($targets as $target) {
            $id = spl_object_id($target);
            if ($target instanceof \Lattice\Runtime\Resettable && !isset($seen[$id])) {
                $seen[$id] = true;
                try { $target->reset(); } catch (\Throwable $error) { $failure ??= $error; }
            }
        }
        if ($failure !== null) { throw $failure; }
    }

    /**
     * Inspect definitions without executing Operations or replacing active plans.
     * @param list<string> $definitionFiles Additional local configuration sources to track.
     */
    public function inspect(?string $root = null, array $definitionFiles = []): \Lattice\Inspection\Inspector
    {
        return new \Lattice\Inspection\Inspector(
            $this->intents, $this->operations, $this->resources, $this->constraints,
            $this->effectHandlers, $this->transaction, $root ?? (getcwd() ?: '.'), $definitionFiles,
        );
    }

    private function effectExecutor(): EffectExecutor
    {
        return new EffectExecutor($this->effectHandlers, $this->transaction);
    }
}
