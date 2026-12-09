<?php

declare(strict_types=1);

namespace Lattice\Testing;

use Lattice\ExecutionPlan;
use Lattice\Type;

final class Simulation
{
    /** @var list<object> */
    private array $inputs = [];
    /** @var array<class-string, object> */
    private array $replacements = [];

    public function __construct(private readonly ExecutionPlan $plan)
    {
    }

    public function with(object ...$inputs): self
    {
        array_push($this->inputs, ...array_values($inputs));
        return $this;
    }

    public function replace(string $type, object $resource): self
    {
        $this->replacements[Type::canonical($type)] = $resource;
        return $this;
    }

    public function run(): SimulationResult
    {
        return $this->plan->simulate($this->inputs, $this->replacements);
    }
}
