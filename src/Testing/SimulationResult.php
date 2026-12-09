<?php

declare(strict_types=1);

namespace Lattice\Testing;

use Lattice\Type;

final readonly class SimulationResult
{
    /** @param list<object> $effects */
    public function __construct(public object $output, public array $effects, public int $executedEffectCount = 0)
    {
    }

    public function assertOutput(string $type): self
    {
        $type = Type::canonical($type);
        if (!$this->output instanceof $type) { throw new \RuntimeException("Expected simulation output {$type}."); }
        return $this;
    }

    public function assertEffect(string $type, ?int $count = null): self
    {
        $type = Type::canonical($type);
        $found = count(array_filter($this->effects, static fn (object $effect): bool => $effect instanceof $type));
        if (($count === null && $found === 0) || ($count !== null && $found !== $count)) {
            throw new \RuntimeException("Unexpected simulation Effect count for {$type}: {$found}");
        }
        return $this;
    }

    /** Effect handlers are never dispatched by a simulation. */
    public function assertNoEffectsExecuted(): self
    {
        if ($this->executedEffectCount !== 0) {
            throw new \RuntimeException('Effect handlers were executed.');
        }
        return $this;
    }
}
