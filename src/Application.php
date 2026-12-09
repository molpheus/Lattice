<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Compiler\Fingerprint;
use Lattice\Compiler\PhpCompiler;
use Lattice\Compiler\PlanCache;
use Lattice\Exception\CacheException;
use Lattice\Exception\DefinitionException;

final class Application
{
    /** @var array<string, Intent> */
    private array $intents = [];
    /** @var array<string, OperationDefinition> */
    private array $operations = [];
    /** @var array<class-string, object> */
    private array $resources = [];
    /** @var array<string, ExecutionPlan>|null */
    private ?array $plans = null;

    public function register(object|string ...$operations): self
    {
        $definitions = $this->operations;
        foreach ($operations as $operation) {
            $target = is_string($operation) ? Type::instantiate($operation) : $operation;
            foreach (OperationDefinition::discover($target) as $definition) {
                if (isset($definitions[$definition->id()])) {
                    throw new DefinitionException("Operation {$definition->id()} is already registered.");
                }
                $definitions[$definition->id()] = $definition;
            }
        }

        $this->operations = $definitions;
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
        foreach ($this->intents as $name => $intent) {
            $plans[$name] = $planner->compile($intent, array_values($this->operations), $this->resources);
        }
        $this->plans = $plans;
        return $this;
    }

    /** Compile all Intents, persist direct PHP calls, and activate them. */
    public function build(string $file): self
    {
        $this->compile();
        try {
            $fingerprint = Fingerprint::calculate($this->intents, $this->operations, $this->resources, false);
            $sourceFingerprint = Fingerprint::calculate($this->intents, $this->operations, $this->resources);
            $source = (new PhpCompiler())->generate($this->plans, $fingerprint, $sourceFingerprint);
            $cache = new PlanCache();
            $cache->write($file, $source);
            $this->plans = $cache->load($file, $fingerprint, $this->intents, $this->operations, $this->resources, $sourceFingerprint);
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
        $fingerprint = Fingerprint::calculate($this->intents, $this->operations, $this->resources, false);
        $sourceFingerprint = $verifySources ? Fingerprint::calculate($this->intents, $this->operations, $this->resources) : null;
        $this->plans = (new PlanCache())->load($file, $fingerprint, $this->intents, $this->operations, $this->resources, $sourceFingerprint);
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
}
