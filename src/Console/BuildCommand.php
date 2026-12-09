<?php

declare(strict_types=1);

namespace Lattice\Console;

use Lattice\Application;

final class BuildCommand
{
    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        $options = ['bootstrap' => 'bootstrap.php', 'output' => 'generated/plans.php'];
        $seen = [];
        for ($i = 0; $i < count($arguments); ++$i) {
            if (!str_starts_with($arguments[$i], '--')) {
                throw new \InvalidArgumentException('build accepts --bootstrap and --output options.');
            }
            [$key, $value] = array_pad(explode('=', substr($arguments[$i], 2), 2), 2, null);
            if (!array_key_exists($key, $options) || isset($seen[$key])) {
                throw new \InvalidArgumentException("Unknown or duplicate build option: --{$key}");
            }
            if ($value === null) {
                $value = $arguments[++$i] ?? null;
            }
            if ($value === null || $value === '' || str_starts_with($value, '--') || str_contains($value, "\0") || str_contains($value, '://')) {
                throw new \InvalidArgumentException("A local file path is required for --{$key}");
            }
            $options[$key] = $value;
            $seen[$key] = true;
        }
        $bootstrap = realpath($options['bootstrap']);
        if ($bootstrap === false || !is_file($bootstrap)) {
            throw new \RuntimeException('Application bootstrap not found: ' . $options['bootstrap']);
        }
        $output = realpath($options['output']);
        if ($output === $bootstrap) {
            throw new \InvalidArgumentException('The plan output must not overwrite the bootstrap.');
        }
        $app = (static fn (string $path): mixed => require $path)($bootstrap);
        if (!$app instanceof Application) {
            throw new \RuntimeException('Bootstrap must return a Lattice\\Application instance.');
        }
        $app->build($options['output']);
        printf("Built %d Intent plan(s): %s\n", count($app->plans()), $options['output']);
        foreach ($app->plans() as $name => $plan) {
            $guards = count(array_filter($plan->steps, static fn ($step): bool => $step instanceof \Lattice\ConstraintDefinition));
            printf("  %s: %d Operation(s), %d Constraint(s) -> %s\n", $name, count($plan->steps) - $guards, $guards, $plan->output);
        }
        return 0;
    }
}
