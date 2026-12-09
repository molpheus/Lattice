<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\DefinitionException;

/** @internal */
final class Type
{
    public static function canonical(string $type): string
    {
        if (!class_exists($type) && !interface_exists($type)) {
            throw new DefinitionException("Fact/resource type must be a class or interface: {$type}");
        }

        return (new \ReflectionClass($type))->getName();
    }

    public static function fromReflection(?\ReflectionType $type, string $location): string
    {
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || $type->allowsNull()
            || in_array($type->getName(), ['self', 'static', 'parent'], true)) {
            throw new DefinitionException("{$location} must declare one non-null class or interface type.");
        }

        return self::canonical($type->getName());
    }

    public static function instantiate(string $class): object
    {
        $reflection = new \ReflectionClass(self::canonical($class));
        if (!$reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            throw new DefinitionException("{$class} needs an explicitly constructed instance.");
        }

        return $reflection->newInstance();
    }
}
