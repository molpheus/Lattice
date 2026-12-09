<?php

declare(strict_types=1);

namespace Lattice;

final readonly class Outcome
{
    /** @param list<object> $effects */
    private function __construct(public object $value, public array $effects)
    {
    }

    public static function of(object $value): self
    {
        return new self($value, []);
    }

    public function effect(object $effect): self
    {
        return new self($this->value, [...$this->effects, $effect]);
    }
}
