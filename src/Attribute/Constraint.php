<?php

declare(strict_types=1);

namespace Lattice\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Constraint
{
    /** @param list<class-string> $requires */
    public function __construct(public array $requires = [])
    {
    }
}
