<?php

declare(strict_types=1);

namespace Lattice\Effects;

use Lattice\Exception\DefinitionException;
use Lattice\Outcome;

/** @internal Pending declarations belong to one execution, never an Application. */
final class EffectBuffer
{
    /** @var list<object> */
    private array $effects = [];

    public function accept(Outcome $outcome, string $type): object
    {
        if (!$outcome->value instanceof $type) {
            throw new DefinitionException("Outcome must contain {$type}; got " . $outcome->value::class);
        }
        array_push($this->effects, ...$outcome->effects);
        return $outcome->value;
    }

    /** @return list<object> */
    public function all(): array
    {
        return $this->effects;
    }
}
