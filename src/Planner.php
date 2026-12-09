<?php

declare(strict_types=1);

namespace Lattice;

use Lattice\Exception\PlanningException;
use Lattice\Effects\EffectExecutor;

final class Planner
{
    /**
     * @param list<OperationDefinition> $operations
     * @param array<class-string, object> $resources
     * @param array<class-string, ConstraintDefinition> $constraints
     */
    public function compile(Intent $intent, array $operations, array $resources, array $constraints = [], ?EffectExecutor $effects = null): ExecutionPlan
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
        $checked = [];
        $resolveConstraint = null;
        $enter = static function (string $key, string $label) use (&$visiting, $intent): void {
            if (isset($visiting[$key])) {
                throw new PlanningException("Intent {$intent->name}: cyclic dependency: " . implode(' -> ', [...array_values($visiting), $label]));
            }
            $visiting[$key] = $label;
        };
        $resolve = function (string $type) use (&$resolve, &$resolveConstraint, &$available, &$steps, &$visiting, $enter, $producers, $intent): void {
            if (isset($available[$type])) {
                return;
            }
            $key = 'fact:' . $type;
            $enter($key, $type);

            $candidates = $producers[$type] ?? [];
            if ($candidates === []) {
                throw new PlanningException("Intent {$intent->name}: unresolved dependency: " . implode(' -> ', array_values($visiting)));
            }
            if (count($candidates) !== 1) {
                throw new PlanningException("Intent {$intent->name}: ambiguous producers for {$type}: " . implode(', ', array_map(static fn (OperationDefinition $op): string => $op->id(), $candidates)));
            }

            $operation = $candidates[0];
            foreach ($operation->requires as $constraint) { $resolveConstraint($constraint); }
            foreach ($operation->dependencies as $dependency) {
                $resolve($dependency);
            }
            unset($visiting[$key]);
            $steps[] = $operation;
            $available[$type] = true;
        };

        $resolveConstraint = function (string $type) use (&$resolveConstraint, &$resolve, &$checked, &$steps, &$visiting, $enter, $constraints, $intent): void {
            if (isset($checked[$type])) { return; }
            $key = 'constraint:' . $type;
            $enter($key, "constraint {$type}");
            $constraint = $constraints[$type] ?? throw new PlanningException("Intent {$intent->name}: required constraint {$type} is not registered.");
            foreach ($constraint->requires as $requirement) { $resolveConstraint($requirement); }
            foreach ($constraint->dependencies as $dependency) { $resolve($dependency); }
            unset($visiting[$key]);
            $steps[] = $constraint;
            $checked[$type] = true;
        };
        foreach ($intent->requirements() as $constraint) { $resolveConstraint($constraint); }
        $resolve($output);
        return new ExecutionPlan($intent->name, $inputs, $output, $steps, $resources, null, $effects);
    }
}
