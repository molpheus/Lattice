<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Effects\EffectBuffer;
use Lattice\Effects\EffectExecutor;
use Lattice\Exception\DefinitionException;
use Lattice\Testing\SimulationResult;

final readonly class ExecutionPlan
{
    /** @var array<string, object> */
    private array $targets;
    private bool $hasOutcomes;
    /**
     * @internal Plans are constructed by Planner.
     * @param list<class-string> $inputs
     * @param list<OperationDefinition|ConstraintDefinition> $steps Topological order.
     * @param array<class-string, object> $resources
     */
    public function __construct(
        public string $intent,
        public array $inputs,
        public string $output,
        public array $steps,
        private array $resources,
        private ?\Closure $executor = null,
        private ?EffectExecutor $effectExecutor = null,
    ) {
        $targets = [];
        $hasOutcomes = false;
        foreach ($steps as $step) {
            $targets[$step->id()] = $step->target;
            $hasOutcomes = $hasOutcomes || ($step instanceof OperationDefinition && $step->outcome);
        }
        $this->targets = $targets;
        $this->hasOutcomes = $hasOutcomes;
    }

    /** @return list<class-string> */
    public function resourceTypes(): array
    {
        return array_keys($this->resources);
    }

    public function isCompiled(): bool
    {
        return $this->executor !== null;
    }

    /** @internal Bind generated PHP to this plan's current runtime instances. */
    public function withExecutor(\Closure $executor): self
    {
        return new self($this->intent, $this->inputs, $this->output, $this->steps, $this->resources, $executor, $this->effectExecutor);
    }

    public function execute(object ...$inputs): object
    {
        $buffer = $this->hasOutcomes ? new EffectBuffer() : null;
        $output = $this->evaluate(array_values($inputs), $buffer);
        if ($buffer !== null) {
            ($this->effectExecutor ?? new EffectExecutor())->execute($buffer->all());
        }
        return $output;
    }

    public function executeConcurrent(array $inputs, int $concurrency = 64): object
    {
        return (new \Lattice\Runtime\ConcurrentExecutor())->execute($this->inputs, $this->output, $this->steps, $this->resources, $this->effectExecutor, array_values($inputs), $concurrency);
    }

    /** @param list<object> $inputs @param array<class-string, object> $replacements */
    public function simulate(array $inputs, array $replacements = []): SimulationResult
    {
        $resources = $this->resources;
        foreach ($replacements as $type => $replacement) {
            if (!isset($resources[$type]) || !$replacement instanceof $type) {
                throw new DefinitionException("Simulation replacement must satisfy a registered resource: {$type}");
            }
            $resources[$type] = $replacement;
        }
        $plan = new self($this->intent, $this->inputs, $this->output, $this->steps, $resources, $this->executor, $this->effectExecutor);
        $buffer = new EffectBuffer();
        $output = $plan->evaluate(array_values($inputs), $buffer);
        return new SimulationResult($output, $buffer->all());
    }

    /** @param list<object> $inputs */
    private function evaluate(array $inputs, ?EffectBuffer $effects): object
    {
        if ($this->executor !== null) {
            return ($this->executor)($this->targets, $this->resources, $inputs, $effects);
        }
        $context = Context::fromInputs($this->inputs, $inputs);
        foreach ($this->steps as $step) {
            $arguments = [];
            foreach ($step->dependencies as $type) {
                $arguments[] = $this->resources[$type] ?? $context->get($type);
            }
            $result = $step->target->{$step->method}(...$arguments);
            if ($step instanceof ConstraintDefinition) {
                $result->assertAllowed($step->type());
                continue;
            }
            if ($step->outcome) { $result = $effects->accept($result, $step->output); }
            $context->put($step->output, $result);
        }

        return $this->resources[$this->output] ?? $context->get($this->output);
    }
}
