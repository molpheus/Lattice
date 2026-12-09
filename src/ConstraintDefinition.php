<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Exception\DefinitionException;

final readonly class ConstraintDefinition
{
    /** @param list<class-string> $dependencies @param list<class-string> $requires */
    private function __construct(
        public object $target,
        public string $method,
        public array $dependencies,
        public array $requires,
    ) {
    }

    public function id(): string
    {
        return $this->target::class . '::' . $this->method;
    }

    public function type(): string
    {
        return $this->target::class;
    }

    /** @return list<self> */
    public static function discover(object $target): array
    {
        $definitions = [];
        foreach ((new \ReflectionObject($target))->getMethods() as $method) {
            $attributes = $method->getAttributes(Constraint::class);
            if ($attributes === []) { continue; }
            $id = $target::class . '::' . $method->getName();
            if ($method->getAttributes(Operation::class) !== []) {
                throw new DefinitionException("{$id} cannot be both an Operation and a Constraint.");
            }
            $dependencies = MethodSignature::dependencies($method, $id);
            if (Type::fromReflection($method->getReturnType(), "{$id} return") !== Decision::class) {
                throw new DefinitionException("Constraint {$id} must return Lattice\\Decision.");
            }
            $attribute = $attributes[0]->newInstance();
            $definitions[] = new self($target, $method->getName(), $dependencies, MethodSignature::requirements($attribute->requires));
        }
        if (count($definitions) > 1) {
            throw new DefinitionException($target::class . ' must define exactly one Constraint method.');
        }
        return $definitions;
    }
}
