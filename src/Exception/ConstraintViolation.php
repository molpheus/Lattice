<?php

declare(strict_types=1);

namespace Lattice\Exception;

final class ConstraintViolation extends \RuntimeException
{
    public function __construct(public readonly string $constraint, public readonly ?string $reason = null)
    {
        parent::__construct("Constraint denied: {$constraint}" . ($reason === null ? '' : " ({$reason})"));
    }
}
