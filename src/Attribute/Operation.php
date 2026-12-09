<?php

declare(strict_types=1);

namespace Lattice\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Operation
{
    /** @param list<class-string> $requires */
    public function __construct(public ?string $produces = null, public array $requires = [])
    {
    }
}
