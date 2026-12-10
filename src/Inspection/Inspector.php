<?php

declare(strict_types=1);

namespace Lattice\Inspection;

use Lattice\ConstraintDefinition;
use Lattice\Effects\TransactionManager;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\PlanningException;
use Lattice\OperationDefinition;
use Lattice\Planner;

/** A value-only snapshot of the registered graph. No Operation or handler is invoked. */
final class Inspector
{
    private array $report;
    private Sources $sources;

    /** @internal Construct through Application::inspect(). */
    public function __construct(array $intents, array $operations, array $resources, array $constraints, array $handlers, ?TransactionManager $transaction, string $root, array $definitionFiles = [])
    {
        $this->sources = new Sources($root);
        $definitionSources = [];
        foreach ($definitionFiles as $file) {
            if (!is_string($file) || $file === '' || str_contains($file, '://') || str_contains($file, "\0")) { throw new \InvalidArgumentException('Definition sources must be local files.'); }
            $definitionSources += $this->sources->file($file);
        }
        $lifecycle = []; $lifecycleSources = [];
        $trackReset = function (string $role, object $target) use (&$lifecycle, &$lifecycleSources): void {
            if ($target instanceof \Lattice\Runtime\Resettable) {
                $lifecycle[$role] = $target::class;
                $lifecycleSources += $this->sources->type($target::class);
            }
        };
        foreach ($resources as $type => $resource) { $trackReset('resource:' . $type, $resource); }
        foreach ($operations as $operation) { $trackReset('operation:' . $operation->id(), $operation->target); }
        foreach ($constraints as $constraint) { $trackReset('constraint:' . $constraint->type(), $constraint->target); }
        if ($transaction !== null) { $trackReset('transaction', $transaction); }
        ksort($lifecycle, SORT_STRING);
        ksort($intents, SORT_STRING);
        $this->report = ['version' => 1, 'intents' => [], 'diagnostics' => []];
        $used = [];
        foreach ($intents as $name => $intent) {
            try {
                $plan = (new Planner())->compile($intent, array_values($operations), $resources, $constraints);
            } catch (DefinitionException|PlanningException $error) {
                $this->diagnostic('error', 'planning.failed', (string) $name, $error->getMessage());
                continue;
            }
            $nodes = [];
            $edges = [];
            $files = $definitionSources + $lifecycleSources;
            foreach ([\Lattice\Application::class, \Lattice\Planner::class, \Lattice\ExecutionPlan::class, \Lattice\Context::class,
                \Lattice\Intent::class, \Lattice\OperationDefinition::class, \Lattice\ConstraintDefinition::class,
                \Lattice\MethodSignature::class, \Lattice\Type::class, \Lattice\Decision::class, \Lattice\Outcome::class,
                \Lattice\Effects\EffectExecutor::class, \Lattice\Effects\EffectBuffer::class,
                \Lattice\Attribute\Operation::class, \Lattice\Attribute\Constraint::class,
                \Lattice\Compiler\PhpCompiler::class, \Lattice\Compiler\PlanCache::class, \Lattice\Compiler\Fingerprint::class,
                \Lattice\Runtime\ConcurrentExecutor::class, \Lattice\Runtime\Loop::class, \Lattice\Runtime\Io::class,
                \Lattice\Runtime\Wait::class, \Lattice\Runtime\Resettable::class] as $runtimeType) {
                $files += $this->sources->type($runtimeType);
            }
            $steps = [];
            $resourceContracts = [];
            $hasOutcomes = false;
            $addFact = function (string $type) use (&$nodes, &$files, &$resourceContracts, $plan, $resources): string {
                $id = 'fact:' . $type;
                $kind = in_array($type, $plan->inputs, true) ? 'input' : (isset($resources[$type]) ? 'resource' : 'fact');
                $nodes[$id] = ['id' => $id, 'kind' => $kind, 'label' => $type];
                $files += $this->sources->type($type);
                if (isset($resources[$type])) {
                    $resourceContracts[$type] = $resources[$type]::class;
                    $files += $this->sources->type($resources[$type]::class);
                }
                return $id;
            };
            $intentId = 'intent:' . $name;
            $nodes[$intentId] = ['id' => $intentId, 'kind' => 'intent', 'label' => (string) $name];
            foreach ($plan->inputs as $input) { $addFact($input); }
            foreach ($plan->steps as $step) {
                $guard = $step instanceof ConstraintDefinition;
                $kind = $guard ? 'constraint' : 'operation';
                $id = $kind . ':' . ($guard ? $step->type() : $step->id());
                $used[$step->id()] = true;
                $nodes[$id] = ['id' => $id, 'kind' => $kind, 'label' => $step->id()];
                $files += $this->sources->type($step->target::class);
                $metadata = ['id' => $step->id(), 'kind' => $kind, 'dependencies' => $step->dependencies, 'requires' => $step->requires];
                if ($step instanceof OperationDefinition) {
                    $metadata['output'] = $step->output;
                    $metadata['outcome'] = $step->outcome;
                    $hasOutcomes = $hasOutcomes || $step->outcome;
                    $edges[] = [$id, $addFact($step->output), 'produces'];
                }
                $steps[] = $metadata;
                foreach ($step->dependencies as $dependency) { $edges[] = [$addFact($dependency), $id, 'consumes']; }
                foreach ($step->requires as $requirement) { $edges[] = ['constraint:' . $requirement, $id, 'requires']; }
            }
            foreach ($intent->requirements() as $requirement) { $edges[] = ['constraint:' . $requirement, $intentId, 'requires']; }
            $edges[] = [$addFact($plan->output), $intentId, 'result'];
            $effectTypes = [];
            $transactionType = null;
            if ($hasOutcomes) {
                // Outcome effects are dynamic: conservatively include every registered handler.
                foreach ($handlers as $type => $handler) {
                    $reflection = new \ReflectionFunction($handler);
                    $scope = $reflection->getClosureScopeClass();
                    $effectTypes[$type] = [$reflection->getName(), $scope?->name, $reflection->getStartLine(), $reflection->getEndLine()];
                    $files += $this->sources->type($type);
                    if ($scope !== null) { $files += $this->sources->type($scope->name); }
                    $file = $reflection->getFileName();
                    if ($file !== false) { $files += $this->sources->file($file); }
                }
                if ($transaction !== null) { $transactionType = $transaction::class; $files += $this->sources->type($transactionType); }
            }
            ksort($effectTypes, SORT_STRING);
            ksort($resourceContracts, SORT_STRING);
            ksort($files, SORT_STRING);
            ksort($nodes, SORT_STRING);
            usort($edges, static fn (array $a, array $b): int => $a <=> $b);
            $contract = ['inputs' => $plan->inputs, 'output' => $plan->output, 'requires' => $intent->requirements(), 'steps' => $steps, 'resources' => $resourceContracts, 'effects' => $effectTypes, 'transaction' => $transactionType, 'lifecycle' => $lifecycle];
            $this->report['intents'][$name] = $contract + ['nodes' => array_values($nodes), 'edges' => $edges, 'sources' => $files, 'contract' => hash('sha256', serialize($contract))];
            $consumed = [$plan->output];
            foreach ($plan->steps as $step) { array_push($consumed, ...$step->dependencies); }
            foreach (array_diff($plan->inputs, $consumed) as $unused) { $this->diagnostic('warning', 'input.unused', (string) $name, 'Unused input: ' . $unused); }
        }
        if ($intents === []) { $this->diagnostic('warning', 'intent.none', null, 'No Intents are registered.'); }
        if (!$this->hasErrors()) {
            foreach ([...array_values($operations), ...array_values($constraints)] as $definition) {
                if (!isset($used[$definition->id()])) { $this->diagnostic('warning', 'definition.unused', null, 'Unreachable definition: ' . $definition->id()); }
            }
        }
        usort($this->report['diagnostics'], static fn (array $a, array $b): int => $a <=> $b);
    }

    public function report(): array { return $this->report; }

    public function hasErrors(): bool
    {
        foreach ($this->report['diagnostics'] as $diagnostic) {
            if ($diagnostic['severity'] === 'error') { return true; }
        }
        return false;
    }

    public function snapshot(): array
    {
        $this->assertValid();
        $intents = [];
        foreach ($this->report['intents'] as $name => $intent) { $intents[$name] = ['contract' => $intent['contract'], 'sources' => $intent['sources']]; }
        return ['version' => 1, 'intents' => $intents];
    }

    /** Compare contracts/source hashes, optionally forcing changed paths even if hashes match. */
    public function impact(?array $baseline = null, array $changedFiles = []): array
    {
        $current = $this->snapshot();
        if ($baseline === null && $changedFiles === []) { throw new \InvalidArgumentException('impact needs a baseline or changed file.'); }
        if ($baseline !== null) { self::validateSnapshot($baseline); }
        $changed = [];
        foreach ($changedFiles as $file) {
            if (!is_string($file) || $file === '' || str_contains($file, "\0")) { throw new \InvalidArgumentException('Changed paths must be non-empty strings.'); }
            $changed[$this->sources->path($file)] = false;
        }
        $names = array_unique([...array_keys($current['intents']), ...array_keys($baseline['intents'] ?? [])]);
        sort($names, SORT_STRING);
        $affected = [];
        foreach ($names as $name) {
            $now = $current['intents'][$name] ?? null;
            $old = $baseline['intents'][$name] ?? null;
            $reasons = [];
            if ($baseline !== null) {
                if ($old === null) { $reasons[] = 'intent.added'; }
                elseif ($now === null) { $reasons[] = 'intent.removed'; }
                else {
                    if ($now['contract'] !== $old['contract']) { $reasons[] = 'contract.changed'; }
                    foreach (array_unique([...array_keys($now['sources']), ...array_keys($old['sources'])]) as $path) {
                        if (($now['sources'][$path] ?? null) !== ($old['sources'][$path] ?? null)) { $reasons[] = 'source.changed:' . $path; }
                    }
                }
            }
            foreach ($changed as $path => &$matched) {
                $known = [...array_keys($now['sources'] ?? []), ...array_keys($old['sources'] ?? [])];
                foreach ($known as $knownPath) {
                    if ($path === $knownPath || (PHP_OS_FAMILY === 'Windows' && strcasecmp($path, $knownPath) === 0)) {
                        $reasons[] = 'file.changed:' . $path; $matched = true; break;
                    }
                }
            }
            unset($matched);
            if ($reasons !== []) { sort($reasons, SORT_STRING); $affected[$name] = $reasons; }
        }
        $unmatched = array_keys(array_filter($changed, static fn (bool $matched): bool => !$matched));
        sort($unmatched, SORT_STRING);
        return ['version' => 1, 'affected' => $affected, 'unmatched' => $unmatched];
    }

    public function mermaid(?string $intent = null): string
    {
        $this->assertValid();
        if ($intent !== null && !array_key_exists($intent, $this->report['intents'])) { throw new \InvalidArgumentException('Unknown Intent: ' . $intent); }
        $lines = ['flowchart TD'];
        $counter = 0;
        $group = 0;
        foreach ($this->report['intents'] as $name => $graph) {
            if ($intent !== null && $intent !== (string) $name) { continue; }
            $lines[] = '  subgraph g' . $group++ . '["' . self::label((string) $name) . '"]';
            $ids = [];
            foreach ($graph['nodes'] as $node) {
                $id = 'n' . $counter++;
                $ids[$node['id']] = $id;
                $lines[] = '    ' . $id . '["' . self::label($node['kind'] . ': ' . $node['label']) . '"]';
            }
            foreach ($graph['edges'] as [$from, $to, $kind]) { $lines[] = '    ' . $ids[$from] . ($kind === 'requires' ? ' -. requires .-> ' : ' --> ') . $ids[$to]; }
            $lines[] = '  end';
        }
        return implode("\n", $lines) . "\n";
    }

    public static function validateSnapshot(array $snapshot): void
    {
        if (($snapshot['version'] ?? null) !== 1 || !isset($snapshot['intents']) || !is_array($snapshot['intents'])) { throw new \InvalidArgumentException('Invalid inspection snapshot version or Intents.'); }
        foreach ($snapshot['intents'] as $name => $intent) {
            if ((!is_string($name) && !is_int($name)) || !is_array($intent) || !is_string($intent['contract'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $intent['contract']) || !is_array($intent['sources'] ?? null)) { throw new \InvalidArgumentException('Invalid inspection snapshot contract.'); }
            foreach ($intent['sources'] as $file => $hash) {
                if (!is_string($file) || $file === '' || str_contains($file, "\0") || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) { throw new \InvalidArgumentException('Invalid inspection snapshot source.'); }
            }
        }
    }

    private static function label(string $value): string
    {
        $value = preg_replace('/[\x00-\x1f\x7f]/', ' ', $value);
        return preg_replace_callback('/[&"<>\[\]{}|`#;\\\\]/', static fn (array $m): string => '#' . ord($m[0]) . ';', $value);
    }

    private function assertValid(): void
    {
        if ($this->hasErrors()) { throw new DefinitionException('Inspection has planning errors; check diagnostics before exporting.'); }
    }

    private function diagnostic(string $severity, string $code, ?string $intent, string $message): void
    {
        $this->report['diagnostics'][] = compact('severity', 'code', 'intent', 'message');
    }
}
