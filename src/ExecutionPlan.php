<?php

declare(strict_types=1);

namespace Lattice;

final readonly class ExecutionPlan
{
    /** @var array<string, object> */
    private array $targets;
    /**
     * @internal Plans are constructed by Planner.
     * @param list<class-string> $inputs
     * @param list<OperationDefinition> $steps Topological order, each output appears once.
     * @param array<class-string, object> $resources
     */
    public function __construct(
        public string $intent,
        public array $inputs,
        public string $output,
        public array $steps,
        private array $resources,
        private ?\Closure $executor = null,
    ) {
        $targets = [];
        foreach ($steps as $step) {
            $targets[$step->id()] = $step->target;
        }
        $this->targets = $targets;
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
        return new self($this->intent, $this->inputs, $this->output, $this->steps, $this->resources, $executor);
    }

    public function execute(object ...$inputs): object
    {
        if ($this->executor !== null) {
            return ($this->executor)($this->targets, $this->resources, array_values($inputs));
        }
        $context = Context::fromInputs($this->inputs, array_values($inputs));
        foreach ($this->steps as $step) {
            $arguments = [];
            foreach ($step->dependencies as $type) {
                $arguments[] = $this->resources[$type] ?? $context->get($type);
            }
            $result = $step->target->{$step->method}(...$arguments);
            $context->put($step->output, $result);
        }

        return $this->resources[$this->output] ?? $context->get($this->output);
    }
}
