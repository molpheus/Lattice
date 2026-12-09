<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\InputException;

/** Facts belong to one execution. Application resources are kept separately. */
final class Context
{
    /** @var array<class-string, object> */
    private array $facts = [];

    /** @param list<class-string> $inputTypes @param list<object> $inputs */
    public static function fromInputs(array $inputTypes, array $inputs): self
    {
        $context = new self();
        foreach ($inputs as $input) {
            $matches = array_values(array_filter($inputTypes, static fn (string $type): bool => $input instanceof $type));
            if (count($matches) !== 1) {
                throw new InputException('Input ' . $input::class . ' must match exactly one declared input; matched ' . count($matches) . '.');
            }
            $type = $matches[0];
            if ($context->has($type)) {
                throw new InputException("Duplicate input for {$type}.");
            }
            $context->put($type, $input);
        }

        foreach ($inputTypes as $type) {
            if (!$context->has($type)) {
                throw new InputException("Missing required input {$type}.");
            }
        }

        return $context;
    }

    public function has(string $type): bool
    {
        return isset($this->facts[$type]);
    }

    public function get(string $type): object
    {
        return $this->facts[$type] ?? throw new \LogicException("Fact {$type} is unavailable in this Context.");
    }

    /** @internal Only validated input and operation results enter a plan's Context. */
    public function put(string $type, object $fact): void
    {
        if (!$fact instanceof $type) {
            throw new \LogicException("Fact does not satisfy {$type}.");
        }
        if ($this->has($type)) {
            throw new \LogicException("Fact {$type} already exists in this Context.");
        }
        $this->facts[$type] = $fact;
    }
}
