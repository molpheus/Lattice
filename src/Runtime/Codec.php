<?php
declare(strict_types=1);
namespace Lattice\Runtime;

/** Explicit wire aliases and mappers; incoming data never chooses a PHP class. */
final class Codec
{
    private array $types = [];
    private array $aliases = [];

    public function register(string $alias, string $type, \Closure $encode, \Closure $decode): self
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9._-]{0,127}$/D', $alias)) { throw new \InvalidArgumentException('Invalid Fact wire alias.'); }
        $type = \Lattice\Type::canonical($type);
        $reflection = new \ReflectionClass($type);
        if ($reflection->isInterface() || $reflection->isAbstract()) { throw new \InvalidArgumentException('Wire codecs require a concrete Fact class.'); }
        if (isset($this->types[$type]) || isset($this->aliases[$alias])) { throw new \InvalidArgumentException('Duplicate Fact codec.'); }
        $this->types[$type] = $alias; $this->aliases[$alias] = compact('type', 'encode', 'decode');
        return $this;
    }

    public function encode(object $fact): array
    {
        $alias = $this->types[$fact::class] ?? throw new \InvalidArgumentException('Fact type has no wire codec.');
        $value = ($this->aliases[$alias]['encode'])($fact);
        if (!is_array($value)) { throw new \InvalidArgumentException('Fact encoder must return an array.'); }
        self::jsonValue($value);
        return ['type' => $alias, 'value' => $value];
    }

    public function decode(array $data): object
    {
        if (count($data) !== 2 || !is_string($data['type'] ?? null) || !is_array($data['value'] ?? null)) { throw new \InvalidArgumentException('Invalid wire Fact.'); }
        $mapper = $this->aliases[$data['type']] ?? throw new \InvalidArgumentException('Unknown Fact wire alias.');
        self::jsonValue($data['value']);
        $fact = ($mapper['decode'])($data['value']);
        if (!is_object($fact) || $fact::class !== $mapper['type']) { throw new \InvalidArgumentException('Fact decoder returned an unexpected type.'); }
        return $fact;
    }

    private static function jsonValue(mixed $value, int $depth = 0): void
    {
        if ($depth > 64) { throw new \InvalidArgumentException('Wire Fact is too deeply nested.'); }
        if (is_array($value)) { foreach ($value as $item) { self::jsonValue($item, $depth + 1); } return; }
        if ($value === null || is_string($value) || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) { return; }
        throw new \InvalidArgumentException('Wire Facts contain JSON values only.');
    }
}
