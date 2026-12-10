<?php
declare(strict_types=1);
namespace Lattice\Runtime;

final class RemoteExecutionException extends \RuntimeException
{
    public function __construct(public readonly string $reason) { parent::__construct('Worker execution failed: ' . $reason); }
}
