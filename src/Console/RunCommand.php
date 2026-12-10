<?php

declare(strict_types=1);

namespace Lattice\Console;

final class RunCommand
{
    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        if ($arguments === ['--help']) {
            echo "Usage: php bin/lattice run [--bootstrap=console.php] [--] <command> [arguments/options]\n";
            return 0;
        }
        $bootstrap = 'console.php';
        if (isset($arguments[0]) && str_starts_with($arguments[0], '--bootstrap')) {
            $option = array_shift($arguments);
            if ($option === '--bootstrap') { $bootstrap = array_shift($arguments); }
            elseif (str_starts_with($option, '--bootstrap=')) { $bootstrap = substr($option, strlen('--bootstrap=')); }
            else { throw new \InvalidArgumentException('Expected --bootstrap=<file>.'); }
            if (!is_string($bootstrap) || $bootstrap === '' || str_starts_with($bootstrap, '--') || str_contains($bootstrap, "\0") || str_contains($bootstrap, '://')) {
                throw new \InvalidArgumentException('A local console bootstrap file is required.');
            }
        }
        if (($arguments[0] ?? null) === '--') { array_shift($arguments); }
        $file = realpath($bootstrap);
        if ($file === false || !is_file($file)) { throw new \RuntimeException('Console bootstrap not found.'); }
        try { $console = (static fn (string $path): mixed => require $path)($file); } catch (\Throwable $error) {
            throw new \RuntimeException('Cannot bootstrap console application.', 0, $error);
        }
        if (!$console instanceof Adapter) { throw new \RuntimeException('Console bootstrap must return Lattice\\Console\\Adapter.'); }
        return $console->run($arguments);
    }
}
