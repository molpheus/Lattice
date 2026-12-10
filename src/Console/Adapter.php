<?php

declare(strict_types=1);

namespace Lattice\Console;

use Lattice\Application;
use Lattice\Exception\ConstraintViolation;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\InputException;

final class Adapter
{
    private array $commands = [];
    private bool $compiled = false;
    private ?\Closure $errorHandler = null;

    public function __construct(private readonly Application $app)
    {
    }

    public function command(string $signature): CommandRoute
    {
        $command = new CommandRoute($signature, function (): void { $this->compiled = false; });
        if (isset($this->commands[$command->name])) { throw new DefinitionException('Duplicate command: ' . $command->name); }
        $this->commands[$command->name] = $command;
        $this->compiled = false;
        return $command;
    }

    public function compile(): self
    {
        $this->compiled = false;
        $this->app->plans();
        foreach ($this->commands as $command) { $command->validate($this->app); }
        $this->compiled = true;
        return $this;
    }

    public function onError(\Closure $handler): self
    {
        $this->errorHandler = $handler;
        return $this;
    }

    /** @param list<string> $arguments */
    public function handle(array $arguments): Result
    {
        try {
            if ($arguments === [] || $arguments === ['--help']) {
                return new Result("Commands:\n" . implode('', array_map(static fn (CommandRoute $route): string => '  ' . $route->help(), array_values($this->commands))));
            }
            $name = array_shift($arguments);
            $command = $this->commands[$name] ?? throw new InputException("Unknown command: {$name}");
            if ($arguments === ['--help']) { return new Result($command->help()); }
            if (!$this->compiled) { $this->compile(); }
            return $command->execute($this->app, $arguments);
        } catch (\Throwable $error) {
            if ($this->errorHandler !== null) {
                try {
                    $result = ($this->errorHandler)($error);
                    if ($result instanceof Result) { return $result; }
                    if ($result !== null) { throw new DefinitionException('Console error handler must return Result or null.'); }
                } catch (\Throwable) { return new Result('', "Execution failed.\n", 1); }
            }
            return match (true) {
                $error instanceof ConstraintViolation => new Result('', "Forbidden.\n", 3),
                $error instanceof InputException => new Result('', $error->getMessage() . PHP_EOL, 2),
                default => new Result('', "Execution failed.\n", 1),
            };
        }
    }

    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        $result = $this->handle($arguments);
        if ($result->stdout !== '') { fwrite(STDOUT, $result->stdout); }
        if ($result->stderr !== '') { fwrite(STDERR, $result->stderr); }
        return $result->exitCode;
    }
}
