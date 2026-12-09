<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\PlanningException;

final class Planner
{
    /** @param list<OperationDefinition> $operations @param array<class-string, object> $resources */
    public function compile(Intent $intent, array $operations, array $resources): ExecutionPlan
    {
        $inputs = $intent->inputs();
        $output = $intent->output();
        $available = array_fill_keys([...$inputs, ...array_keys($resources)], true);
        foreach ($inputs as $input) {
            if (isset($resources[$input])) {
                throw new PlanningException("Intent {$intent->name}: {$input} is both input and resource.");
            }
        }

        $producers = [];
        foreach ($operations as $operation) {
            $producers[$operation->output][] = $operation;
        }

        $steps = [];
        $visiting = [];
        $resolve = function (string $type) use (&$resolve, &$available, &$steps, &$visiting, $producers, $intent): void {
            if (isset($available[$type])) {
                return;
            }
            if (isset($visiting[$type])) {
                throw new PlanningException("Intent {$intent->name}: cyclic dependency: " . implode(' -> ', [...array_keys($visiting), $type]));
            }

            $candidates = $producers[$type] ?? [];
            if ($candidates === []) {
                throw new PlanningException("Intent {$intent->name}: unresolved dependency: " . implode(' -> ', [...array_keys($visiting), $type]));
            }
            if (count($candidates) !== 1) {
                throw new PlanningException("Intent {$intent->name}: ambiguous producers for {$type}: " . implode(', ', array_map(static fn (OperationDefinition $op): string => $op->id(), $candidates)));
            }

            $visiting[$type] = true;
            $operation = $candidates[0];
            foreach ($operation->dependencies as $dependency) {
                $resolve($dependency);
            }
            unset($visiting[$type]);
            $steps[] = $operation;
            $available[$type] = true;
        };

        $resolve($output);
        return new ExecutionPlan($intent->name, $inputs, $output, $steps, $resources);
    }
}
