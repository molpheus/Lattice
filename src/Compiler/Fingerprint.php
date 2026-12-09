<?php

declare(strict_types=1);

namespace Lattice\Compiler;

use Lattice\Exception\CacheException;
use Lattice\Intent;
use Lattice\OperationDefinition;
use Lattice\ConstraintDefinition;

/** @internal No object state or credentials are included in a cache fingerprint. */
final class Fingerprint
{
    /**
     * @param array<string, Intent> $intents
     * @param array<string, OperationDefinition> $operations
     * @param array<class-string, object> $resources
     * @param array<class-string, ConstraintDefinition> $constraints
     */
    public static function calculate(array $intents, array $operations, array $resources, bool $includeSources = true, array $constraints = []): string
    {
        $contracts = ['intents' => [], 'operations' => [], 'constraints' => [], 'resources' => []];
        $types = [];
        foreach ($intents as $name => $intent) {
            $contracts['intents'][$name] = [$intent->inputs(), $intent->output(), $intent->requirements()];
            array_push($types, ...[...$intent->inputs(), $intent->output(), ...$intent->requirements()]);
        }
        foreach ($operations as $id => $operation) {
            $contracts['operations'][$id] = [$operation->target::class, $operation->method, $operation->dependencies, $operation->output, $operation->requires, $operation->outcome];
            array_push($types, ...[$operation->target::class, ...$operation->dependencies, $operation->output, ...$operation->requires]);
        }
        foreach ($constraints as $type => $constraint) {
            $contracts['constraints'][$type] = [$constraint->method, $constraint->dependencies, $constraint->requires];
            array_push($types, ...[$type, ...$constraint->dependencies, ...$constraint->requires]);
        }
        foreach ($resources as $type => $resource) {
            $contracts['resources'][$type] = $resource::class;
            array_push($types, $type, $resource::class);
        }
        foreach ($contracts as &$contract) {
            ksort($contract, SORT_STRING);
        }
        unset($contract);
        $contractHash = hash('sha256', serialize([PlanCache::VERSION, PHP_MAJOR_VERSION, PHP_MINOR_VERSION, $contracts]));
        if (!$includeSources) {
            return $contractHash;
        }

        $sources = [];
        $fileHashes = [];
        $hashFile = static function (string $file) use (&$fileHashes): string {
            if (!isset($fileHashes[$file])) {
                $hash = @hash_file('sha256', $file);
                if ($hash === false) {
                    throw new CacheException("Cannot fingerprint source file: {$file}");
                }
                $fileHashes[$file] = $hash;
            }
            return $fileHashes[$file];
        };
        $collect = static function (\ReflectionClass $class) use (&$collect, &$sources, $hashFile): void {
            $name = $class->getName();
            if (array_key_exists($name, $sources)) {
                return;
            }
            $file = $class->getFileName();
            $sources[$name] = $file === false ? 'internal' : $hashFile($file);
            $parent = $class->getParentClass();
            if ($parent !== false) {
                $collect($parent);
            }
            foreach ([...$class->getTraits(), ...$class->getInterfaces()] as $dependency) {
                $collect($dependency);
            }
        };
        foreach (array_unique($types) as $type) {
            $collect(new \ReflectionClass($type));
        }
        ksort($sources, SORT_STRING);

        $framework = [];
        foreach (['Application.php', 'Context.php', 'ExecutionPlan.php', 'Intent.php', 'OperationDefinition.php', 'ConstraintDefinition.php', 'Decision.php', 'Outcome.php', 'MethodSignature.php', 'Planner.php', 'Type.php', 'Attribute/Operation.php', 'Attribute/Constraint.php', 'Effects/EffectBuffer.php', 'Effects/EffectExecutor.php', 'Compiler/Fingerprint.php', 'Compiler/PhpCompiler.php', 'Compiler/PlanCache.php'] as $file) {
            $framework[$file] = $hashFile(dirname(__DIR__) . '/' . $file);
        }
        return hash('sha256', serialize([$contractHash, $sources, $framework]));
    }
}
