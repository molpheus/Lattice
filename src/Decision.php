<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\ConstraintViolation;

final readonly class Decision
{
    private function __construct(public bool $allowed, public ?string $reason)
    {
    }

    public static function from(bool $allowed, ?string $reason = null): self
    {
        return new self($allowed, $reason);
    }

    public static function allow(): self
    {
        return new self(true, null);
    }

    public static function deny(?string $reason = null): self
    {
        return new self(false, $reason);
    }

    public function assertAllowed(string $constraint): void
    {
        if (!$this->allowed) {
            throw new ConstraintViolation($constraint, $this->reason);
        }
    }
}
