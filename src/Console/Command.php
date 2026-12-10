<?php

declare(strict_types=1);

namespace Lattice\Console;

final class Command
{
    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        if ($arguments === [] || (in_array('--help', $arguments, true) && ($arguments[0] ?? null) !== 'run') || $arguments === ['help']) {
            echo <<<'HELP'
Lattice development commands

Usage:
  php bin/lattice build [--bootstrap=bootstrap.php] [--output=generated/plans.php]
  php bin/lattice run [--bootstrap=console.php] [--] <command> [arguments/options]
  php bin/lattice inspect [intent] [--bootstrap=bootstrap.php] [--format=text|json|mermaid]
  php bin/lattice check [--bootstrap=bootstrap.php] [--format=text|json]
  php bin/lattice snapshot [--bootstrap=bootstrap.php] [--output=new-snapshot.json]
  php bin/lattice impact [--bootstrap=bootstrap.php] [--baseline=snapshot.json] [--changed=file] [--format=text|json]
  php bin/lattice worker [--bootstrap=worker.php] [--max-jobs=0]
  php bin/lattice make:feature <name> [options]
  php bin/lattice make:page <name> [options]

Examples:
  php bin/lattice make:feature user.profile
  php bin/lattice make:page Dashboard --title="ダッシュボード"

Options:
  --bootstrap=<file> Application returning PHP file (run expects Console Adapter)
  --output=<file>    Generated plan or new inspection snapshot file
  --directory=<path>  Parent output directory (relative to current directory)
                     Default: application/Features or application/Pages
  --namespace=<name> Base namespace (default: App\Features or App\Pages)
  --title=<text>     Page title (make:page only)
  --path=</path>     Page URL (make:page only)
  --dry-run         Preview generated files without writing
  --help            Show this help

Names: UserProfile, user-profile, user.profile, User/Profile, or Unicode names.
Existing target directories are never overwritten.

HELP;
            return 0;
        }

        try {
            $command = array_shift($arguments);
            if ($command === 'build') {
                return (new BuildCommand())->run($arguments);
            }
            if ($command === 'run') { return (new RunCommand())->run($arguments); }
            if ($command === 'worker') { return (new WorkerCommand())->run($arguments); }
            if (in_array($command, ['inspect', 'check', 'snapshot', 'impact'], true)) { return (new InspectCommand())->run($command, $arguments); }
            if (!in_array($command, ['make:feature', 'make:page'], true)) {
                throw new \InvalidArgumentException("Unknown command: {$command}. Use --help.");
            }
            $name = null;
            $options = [];
            for ($i = 0; $i < count($arguments); ++$i) {
                $argument = $arguments[$i];
                if ($argument === '--dry-run') {
                    if (isset($options['dry-run'])) {
                        throw new \InvalidArgumentException('Duplicate option: --dry-run');
                    }
                    $options['dry-run'] = true;
                    continue;
                }
                if (str_starts_with($argument, '--')) {
                    [$key, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
                    $allowed = $command === 'make:page' ? ['directory', 'namespace', 'title', 'path'] : ['directory', 'namespace'];
                    if (!in_array($key, $allowed, true) || isset($options[$key])) {
                        throw new \InvalidArgumentException("Unknown or duplicate option: --{$key}");
                    }
                    if ($value === null) {
                        $value = $arguments[++$i] ?? null;
                        if ($value === null || str_starts_with($value, '--')) {
                            throw new \InvalidArgumentException("Missing value for --{$key}");
                        }
                    }
                    if ($value === '') {
                        throw new \InvalidArgumentException("Empty value for --{$key}");
                    }
                    $options[$key] = $value;
                } elseif ($name === null) {
                    $name = $argument;
                } else {
                    throw new \InvalidArgumentException('Specify exactly one feature or page name.');
                }
            }
            if ($name === null) {
                throw new \InvalidArgumentException('A feature or page name is required.');
            }
            $scaffold = (new Generator())->generate($command === 'make:page' ? 'page' : 'feature', $name, $options);
            printf("%s %s\nNamespace: %s\nIntent: %s\n", ($options['dry-run'] ?? false) ? 'Preview:' : 'Created:', $name, $scaffold['namespace'], $scaffold['intent']);
            foreach ($scaffold['files'] as $path) {
                echo "  {$path}\n";
            }
            echo "See the generated README.md for registration and execution.\n";
            return 0;
        } catch (\InvalidArgumentException $error) {
            fwrite(STDERR, $error->getMessage() . PHP_EOL);
            return 2;
        } catch (\Throwable $error) {
            fwrite(STDERR, $error->getMessage() . PHP_EOL);
            return 1;
        }
    }
}
