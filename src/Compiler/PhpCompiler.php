<?php

declare(strict_types=1);

namespace Lattice\Compiler;

use Lattice\ExecutionPlan;
use Lattice\ConstraintDefinition;

/** Emit direct PHP method calls, with no per-step dependency lookup at runtime. */
final class PhpCompiler
{
    /** @param array<string, ExecutionPlan> $plans */
    public function generate(array $plans, string $fingerprint, string $sourceFingerprint): string
    {
        $source = "<?php\n\ndeclare(strict_types=1);\n\n" . PlanCache::MARKER . "\nreturn [\n";
        $source .= "    'version' => " . PlanCache::VERSION . ",\n";
        $source .= "    'fingerprint' => " . var_export($fingerprint, true) . ",\n";
        $source .= "    'sources' => " . var_export($sourceFingerprint, true) . ",\n";
        $source .= "    'checksum' => '" . str_repeat('0', 64) . "',\n    'plans' => [\n";
        ksort($plans, SORT_STRING);
        foreach ($plans as $name => $plan) {
            $source .= '        ' . var_export($name, true) . " => [\n";
            $source .= "            'inputs' => " . var_export($plan->inputs, true) . ",\n";
            $source .= "            'output' => " . var_export($plan->output, true) . ",\n";
            $source .= "            'steps' => " . var_export(array_map(static fn ($step): string => $step->id(), $plan->steps), true) . ",\n";
            $source .= "            'execute' => static function (array \$operations, array \$resources, array \$inputs, ?\\Lattice\\Effects\\EffectBuffer \$effects): object {\n";
            $source .= '                $context = \\Lattice\\Context::fromInputs(' . var_export($plan->inputs, true) . ", \$inputs);\n";
            $expressions = [];
            foreach ($plan->inputs as $input) {
                $expressions[$input] = '$context->get(' . var_export($input, true) . ')';
            }
            foreach ($plan->resourceTypes() as $resource) {
                $expressions[$resource] = '$resources[' . var_export($resource, true) . ']';
            }
            foreach ($plan->steps as $index => $step) {
                $arguments = array_map(static fn (string $type): string => $expressions[$type], $step->dependencies);
                $call = '$operations[' . var_export($step->id(), true) . ']->' . $step->method . '(' . implode(', ', $arguments) . ')';
                if ($step instanceof ConstraintDefinition) {
                    $source .= '                $decision' . $index . ' = ' . $call . ";\n";
                    $source .= '                $decision' . $index . '->assertAllowed(' . var_export($step->type(), true) . ");\n";
                    continue;
                }
                $variable = '$fact' . $index;
                $expression = $step->outcome ? '$effects->accept(' . $call . ', ' . var_export($step->output, true) . ')' : $call;
                $source .= '                ' . $variable . ' = ' . $expression . ";\n";
                $expressions[$step->output] = $variable;
            }
            $source .= '                return ' . $expressions[$plan->output] . ";\n            },\n        ],\n";
        }
        $source .= "    ],\n];\n";
        $checksum = self::checksum($source);
        $source = preg_replace("/^    'checksum' => '[0-9a-f]{64}',$/m", "    'checksum' => '{$checksum}',", $source, 1);
        token_get_all($source, TOKEN_PARSE);
        return $source;
    }

    /** @internal Detect file corruption; this is not a signature for untrusted PHP. */
    public static function checksum(string $source): ?string
    {
        $normalized = preg_replace("/^    'checksum' => '[0-9a-f]{64}',$/m", "    'checksum' => '" . str_repeat('0', 64) . "',", $source, 1, $count);
        return $count === 1 ? hash('sha256', $normalized) : null;
    }
}
