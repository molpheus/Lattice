<?php

declare(strict_types=1);

namespace Lattice\Console;

use Lattice\Exception\InputException;

final readonly class Arguments
{
    /** @param array<string, string> $arguments @param array<string, string|bool> $options */
    private function __construct(public string $command, private array $arguments, private array $options)
    {
    }

    /** @param list<string> $tokens @param list<string> $names @param array<string, bool> $schema */
    public static function parse(string $command, array $tokens, array $names, array $schema): self
    {
        $positionals = [];
        $options = [];
        $ended = false;
        for ($i = 0; $i < count($tokens); ++$i) {
            $token = $tokens[$i];
            if (!$ended && $token === '--') { $ended = true; continue; }
            if (!$ended && str_starts_with($token, '--')) {
                [$name, $value] = array_pad(explode('=', substr($token, 2), 2), 2, null);
                if (!array_key_exists($name, $schema) || isset($options[$name])) { throw new InputException("Unknown or duplicate option --{$name}."); }
                if (!$schema[$name]) {
                    if ($value !== null) { throw new InputException("Flag --{$name} does not accept a value."); }
                    $options[$name] = true;
                    continue;
                }
                if ($value === null) {
                    $value = $tokens[++$i] ?? null;
                    if ($value === null || str_starts_with($value, '--')) { throw new InputException("Missing value for --{$name}."); }
                }
                $options[$name] = $value;
            } else { $positionals[] = $token; }
        }
        if (count($positionals) !== count($names)) { throw new InputException('Expected ' . count($names) . ' positional argument(s).'); }
        return new self($command, array_combine($names, $positionals), $options);
    }

    public function argument(string $name): string
    {
        return $this->arguments[$name] ?? throw new InputException("Missing argument {$name}.");
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $default;
    }
}
