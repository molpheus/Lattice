<?php

declare(strict_types=1);

namespace Lattice\Console;

use Lattice\Application;
use Lattice\Exception\DefinitionException;
use Lattice\Type;

final class CommandRoute
{
    public readonly string $name;
    private array $parameters = [];
    private array $options = [];
    private array $bindings = [];
    private array $inputBindings = [];
    private ?string $intentName = null;
    private ?\Closure $formatter = null;

    public function __construct(public readonly string $signature, private readonly \Closure $onChange)
    {
        $parts = preg_split('/\s+/', trim($signature));
        $this->name = array_shift($parts);
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9:._-]*$/D', $this->name)) { throw new DefinitionException('Invalid command name.'); }
        foreach ($parts as $part) {
            if (!preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/D', $part, $match) || in_array($match[1], $this->parameters, true)) {
                throw new DefinitionException('Command arguments must be unique required {names}.');
            }
            $this->parameters[] = $match[1];
        }
    }

    public function intent(string $name): self
    {
        $this->intentName = $name;
        ($this->onChange)();
        return $this;
    }

    public function bind(string $name, string $type, \Closure $mapper): self
    {
        if (!in_array($name, $this->parameters, true) || isset($this->bindings[$name])) { throw new DefinitionException("Unknown or duplicate argument binding {$name}."); }
        $this->bindings[$name] = ['type' => Type::canonical($type), 'mapper' => $mapper];
        ($this->onChange)();
        return $this;
    }

    public function input(string $type, \Closure $mapper): self
    {
        $this->inputBindings[] = ['type' => Type::canonical($type), 'mapper' => $mapper];
        ($this->onChange)();
        return $this;
    }

    public function option(string $name, bool $takesValue = true): self
    {
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9-]*$/D', $name) || $name === 'help' || array_key_exists($name, $this->options)) { throw new DefinitionException('Invalid or duplicate command option.'); }
        $this->options[$name] = $takesValue;
        ($this->onChange)();
        return $this;
    }

    public function output(\Closure $formatter): self
    {
        $this->formatter = $formatter;
        return $this;
    }

    public function validate(Application $app): void
    {
        if ($this->intentName === null || ($this->inputBindings === [] && count($this->bindings) !== count($this->parameters))) { throw new DefinitionException("Command {$this->name} has missing Intent or argument bindings."); }
        $types = [...array_column($this->bindings, 'type'), ...array_column($this->inputBindings, 'type')];
        $expected = $app->plan($this->intentName)->inputs;
        sort($types);
        sort($expected);
        if ($types !== $expected) { throw new DefinitionException("Command {$this->name} inputs do not match its Intent."); }
    }

    public function help(): string
    {
        $text = $this->signature;
        foreach ($this->options as $name => $takesValue) { $text .= $takesValue ? " [--{$name}=value]" : " [--{$name}]"; }
        return $text . PHP_EOL;
    }

    /** @param list<string> $tokens */
    public function execute(Application $app, array $tokens): Result
    {
        $arguments = Arguments::parse($this->name, $tokens, $this->parameters, $this->options);
        $facts = [];
        foreach ($this->bindings as $name => $binding) { $facts[] = $this->map($binding, $arguments->argument($name)); }
        foreach ($this->inputBindings as $binding) { $facts[] = $this->map($binding, $arguments); }
        $output = $app->run($this->intentName, ...$facts);
        $text = $this->formatter === null ? json_encode($output, JSON_THROW_ON_ERROR) : ($this->formatter)($output);
        if (!is_string($text)) { throw new DefinitionException('Console output formatter must return a string.'); }
        if ($text !== '' && !str_ends_with($text, "\n")) { $text .= PHP_EOL; }
        return new Result($text);
    }

    private function map(array $binding, mixed $value): object
    {
        $fact = ($binding['mapper'])($value);
        $type = $binding['type'];
        if (!$fact instanceof $type) { throw new DefinitionException("Console mapper must return {$type}."); }
        return $fact;
    }
}
