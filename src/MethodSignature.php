<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\DefinitionException;

/** @internal Shared registration-time checks for graph methods. */
final class MethodSignature
{
    /** @return list<class-string> */
    public static function dependencies(\ReflectionMethod $method, string $id): array
    {
        if (!$method->isPublic() || $method->isStatic() || $method->returnsReference() || $method->isConstructor() || $method->isDestructor()) {
            throw new DefinitionException("Graph method {$id} must be public and non-static, without reference returns.");
        }
        $dependencies = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isVariadic() || $parameter->isPassedByReference() || $parameter->isOptional()) {
                throw new DefinitionException("{$id}: optional, variadic and reference parameters are unsupported.");
            }
            $dependencies[] = Type::fromReflection($parameter->getType(), "{$id} parameter \${$parameter->getName()}");
        }
        return $dependencies;
    }

    /** @param list<class-string> $requires @return list<class-string> */
    public static function requirements(array $requires): array
    {
        $types = [];
        foreach ($requires as $type) {
            if (!is_string($type)) {
                throw new DefinitionException('Constraint requirements must be class names.');
            }
            $type = Type::canonical($type);
            if (in_array($type, $types, true)) {
                throw new DefinitionException("Duplicate required constraint {$type}.");
            }
            $types[] = $type;
        }
        return $types;
    }
}
