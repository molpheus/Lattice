<?php

declare(strict_types=1);

namespace Lattice;

final readonly class ExecutionPlan
{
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
    ) {
    }

    public function execute(object ...$inputs): object
    {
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
