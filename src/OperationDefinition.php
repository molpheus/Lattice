<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Attribute\Operation;
use Lattice\Exception\DefinitionException;

/** Registration-time metadata. Reflection is not used during plan execution. */
final readonly class OperationDefinition
{
    /** @param list<string> $dependencies */
    private function __construct(
        public object $target,
        public string $method,
        public string $output,
        public array $dependencies,
    ) {
    }

    public function id(): string
    {
        return $this->target::class . '::' . $this->method;
    }

    /** @return list<self> */
    public static function discover(object $target): array
    {
        $definitions = [];
        foreach ((new \ReflectionObject($target))->getMethods() as $method) {
            if ($method->getAttributes(Operation::class) === []) {
                continue;
            }

            $id = $target::class . '::' . $method->getName();
            if (!$method->isPublic() || $method->isStatic() || $method->returnsReference() || $method->isConstructor() || $method->isDestructor()) {
                throw new DefinitionException("Operation {$id} must be a public, non-static method without reference returns.");
            }

            $dependencies = [];
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->isVariadic() || $parameter->isPassedByReference() || $parameter->isOptional()) {
                    throw new DefinitionException("{$id}: optional, variadic and reference parameters are unsupported.");
                }
                $dependencies[] = Type::fromReflection($parameter->getType(), "{$id} parameter \${$parameter->getName()}");
            }

            $definitions[] = new self(
                $target,
                $method->getName(),
                Type::fromReflection($method->getReturnType(), "{$id} return"),
                $dependencies,
            );
        }

        if ($definitions === []) {
            throw new DefinitionException($target::class . ' has no #[Operation] methods.');
        }

        return $definitions;
    }
}
