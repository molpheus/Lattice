<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** @internal A cooperative stream wait or monotonic timer. */
final readonly class Wait
{
    public function __construct(public mixed $stream, public bool $write, public float $deadline) {}
}
