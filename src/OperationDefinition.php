<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Attribute\Operation;
use Lattice\Exception\DefinitionException;

/** Registration-time metadata. Reflection is not used during plan execution. */
final readonly class OperationDefinition
{
    /** @param list<string> $dependencies @param list<class-string> $requires */
    private function __construct(
        public object $target,
        public string $method,
        public string $output,
        public array $dependencies,
        public array $requires,
        public bool $outcome,
    ) {
    }

    public function id(): string
    {
        return $this->target::class . '::' . $this->method;
    }

    /** @return list<self> */
    public static function discover(object $target, bool $allowEmpty = false): array
    {
        $definitions = [];
        foreach ((new \ReflectionObject($target))->getMethods() as $method) {
            $attributes = $method->getAttributes(Operation::class);
            if ($attributes === []) {
                continue;
            }

            $id = $target::class . '::' . $method->getName();
            $dependencies = MethodSignature::dependencies($method, $id);
            $attribute = $attributes[0]->newInstance();
            $return = Type::fromReflection($method->getReturnType(), "{$id} return");
            $outcome = $return === Outcome::class;
            if ($outcome !== ($attribute->produces !== null)) {
                throw new DefinitionException("{$id}: Outcome returns require #[Operation(produces: FactType::class)]; produces is only valid for Outcome returns.");
            }
            $output = $outcome ? Type::canonical($attribute->produces) : $return;
            if ($output === Outcome::class) {
                throw new DefinitionException("{$id}: produces must name the Outcome payload type, not Outcome itself.");
            }

            $definitions[] = new self(
                $target,
                $method->getName(),
                $output,
                $dependencies,
                MethodSignature::requirements($attribute->requires),
                $outcome,
            );
        }

        if ($definitions === [] && !$allowEmpty) {
            throw new DefinitionException($target::class . ' has no #[Operation] methods.');
        }

        return $definitions;
    }
}
