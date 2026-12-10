<?php

declare(strict_types=1);

namespace Lattice\Console;

final readonly class Result
{
    public function __construct(public string $stdout = '', public string $stderr = '', public int $exitCode = 0)
    {
        if ($exitCode < 0 || $exitCode > 255) { throw new \InvalidArgumentException('Exit code must be 0..255.'); }
    }
}
