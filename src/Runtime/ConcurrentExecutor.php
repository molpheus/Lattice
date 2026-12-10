<?php
declare(strict_types=1);
namespace Lattice\Runtime;

use Lattice\Context;
use Lattice\ConstraintDefinition;
use Lattice\Effects\EffectBuffer;
use Lattice\Effects\EffectExecutor;

/** Concurrent waves between Constraint barriers preserve the sequential guard boundary. */
final class ConcurrentExecutor
{
    public function execute(array $inputTypes, string $output, array $steps, array $resources, ?EffectExecutor $executor, array $inputs, int $concurrency): object
    {
        if ($concurrency < 1) { throw new \InvalidArgumentException('Concurrency must be positive.'); }
        $context = Context::fromInputs($inputTypes, $inputs);
        $available = array_fill_keys([...$inputTypes, ...array_keys($resources)], true);
        $effects = [];
        $arguments = static fn ($step): array => array_map(static fn (string $type): object => $resources[$type] ?? $context->get($type), $step->dependencies);
        $pending = [];
        $flush = static function () use (&$pending, &$available, $context, &$effects, $arguments, $concurrency): void {
            while ($pending !== []) {
                $ready = [];
                foreach ($pending as $id => $step) {
                    if (array_diff($step->dependencies, array_keys($available)) === []) { $ready[$id] = static fn (): object => $step->target->{$step->method}(...$arguments($step)); }
                }
                if ($ready === []) { throw new \LogicException('Concurrent plan contains unresolved dependencies.'); }
                $results = Loop::all($ready, $concurrency);
                // Apply successful results and collect Effects in plan order, not completion order.
                foreach ($results as $id => $result) {
                    $step = $pending[$id];
                    if ($step->outcome) { $buffer = new EffectBuffer(); $result = $buffer->accept($result, $step->output); $effects[$id] = $buffer->all(); }
                    $context->put($step->output, $result); $available[$step->output] = true; unset($pending[$id]);
                }
            }
        };
        foreach ($steps as $id => $step) {
            if ($step instanceof ConstraintDefinition) {
                $flush();
                $step->target->{$step->method}(...$arguments($step))->assertAllowed($step->type());
            } else { $pending[$id] = $step; }
        }
        $flush();
        $result = $resources[$output] ?? $context->get($output);
        ksort($effects, SORT_NUMERIC);
        ($executor ?? new EffectExecutor())->execute(array_merge([], ...array_values($effects)));
        return $result;
    }
}
