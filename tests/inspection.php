<?php

declare(strict_types=1);

namespace Lattice\InspectionTests;

use Lattice\Application;
use Lattice\Exception\DefinitionException;
use Lattice\Inspection\Inspector;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/InspectionFixtures.php';

function check(bool $condition, string $message = 'Inspection assertion failed'): void
{
    if (!$condition) { throw new \RuntimeException($message); }
}
function raises(string $class, callable $action): void
{
    try { $action(); } catch (\Throwable $error) { check($error instanceof $class, (string) $error); return; }
    throw new \RuntimeException('Expected ' . $class);
}
$root = dirname(__DIR__);
$temp = sys_get_temp_dir() . '/lattice-inspection-' . bin2hex(random_bytes(6));
mkdir($temp);
$tests = [];
$tests['inspection describes shared Facts and mandatory guards without running user code'] = static function () use ($root): void {
    $app = application();
    if (class_exists(\PDO::class)) { $app->resource(\Lattice\Database\Connection::class, new \Lattice\Database\Connection('unavailable:secret')); }
    $inspector = $app->inspect($root);
    check(!$inspector->hasErrors());
    $report = $inspector->report();
    $graph = $report['intents']['join'];
    check(count($graph['steps']) === 4 && $graph['steps'][0]['kind'] === 'constraint');
    check(count(array_filter($graph['nodes'], static fn (array $node): bool => $node['id'] === 'fact:' . Left::class)) === 1);
    check(in_array(['constraint:' . Allowed::class, 'operation:' . Split::class . '::left', 'requires'], $graph['edges'], true));
    check(in_array(['constraint:' . Allowed::class, 'intent:terminal', 'requires'], $report['intents']['terminal']['edges'], true));
    check($graph['resources'] === [Store::class => Resource::class] && isset($graph['effects'][Effect::class]));
    check(!str_contains(json_encode($report), 'never-serialize-resource-secret') && !str_contains(json_encode($report), 'unavailable:secret'));
    check(in_array('definition.unused', array_column($report['diagnostics'], 'code'), true));
    $app->intent('later')->result(Store::class);
    check(!isset($inspector->report()['intents']['later']) && isset($app->inspect($root)->report()['intents']['later']));
};
$tests['inspection preserves active compiled plans and is deterministic across registration order'] = static function () use ($root, $temp): void {
    $app = application(); $app->build($temp . '/plan.php');
    $plan = $app->plan('join');
    $report = $app->inspect($root)->report();
    check($plan === $app->plan('join') && $plan->isCompiled());
    check($report === application(true)->inspect($root)->report());
};
$tests['analysis collects independent invalid Intents and keeps valid graphs'] = static function () use ($root): void {
    $app = new Application();
    $app->intent('missing')->result(Missing::class);
    $app->intent('no-result');
    $app->intent('valid')->input(Input::class)->result(Input::class);
    $inspector = $app->inspect($root);
    check($inspector->hasErrors() && count($inspector->report()['diagnostics']) === 2);
    check(isset($inspector->report()['intents']['valid']));
    raises(DefinitionException::class, fn () => $inspector->snapshot());
    raises(DefinitionException::class, fn () => $inspector->mermaid());
    foreach (['ambiguous', 'cycle', 'collision', 'guard'] as $case) {
        $bad = new Application();
        if ($case === 'ambiguous') { $bad->register(Split::class, Alternate::class); }
        if ($case === 'cycle') { $bad->register(Cycle::class); }
        if ($case === 'collision') { $bad->resource(Input::class, new Input()); }
        if ($case === 'guard') { $bad->register(Split::class); }
        $bad->intent('bad')->input(Input::class)->result($case === 'collision' ? Input::class : Left::class);
        check($bad->inspect($root)->hasErrors(), 'Expected ' . $case);
    }
    $unused = new Application(); $unused->intent('unused')->input(Unused::class)->result(Store::class); $unused->resource(Store::class, new Resource());
    check($unused->inspect($root)->report()['diagnostics'][0]['code'] === 'input.unused');
};
$tests['Mermaid escapes labels and uses only generated node identifiers'] = static function () use ($root): void {
    $app = application();
    $hostile = 'x"] --> injected["<script> & `';
    $app->intent($hostile)->input(Input::class)->result(Input::class);
    $inspector = $app->inspect($root);
    $diagram = $inspector->mermaid($hostile);
    check(str_starts_with($diagram, "flowchart TD\n") && str_contains($diagram, '#34;') && !str_contains($diagram, $hostile));
    check(!str_contains($diagram, '<script>') && !str_contains($diagram, 'operation:'));
    check(str_contains($inspector->mermaid('join'), '-. requires .->'));
    raises(\InvalidArgumentException::class, fn () => $inspector->mermaid('unknown'));
};
$tests['snapshots detect added, removed, contract and source changes'] = static function () use ($root): void {
    $inspector = application()->inspect($root);
    $baseline = json_decode(json_encode($inspector->snapshot()), true, 512, JSON_THROW_ON_ERROR);
    check($inspector->impact($baseline)['affected'] === []);
    $baseline['intents']['removed'] = $baseline['intents']['terminal'];
    unset($baseline['intents']['terminal']);
    $baseline['intents']['join']['contract'] = str_repeat('0', 64);
    $baseline['intents']['join']['sources']['tests/InspectionFixtures.php'] = str_repeat('0', 64);
    $impact = $inspector->impact($baseline)['affected'];
    check($impact['removed'] === ['intent.removed'] && $impact['terminal'] === ['intent.added']);
    check(in_array('contract.changed', $impact['join'], true) && in_array('source.changed:tests/InspectionFixtures.php', $impact['join'], true));
    $paths = $inspector->impact(null, [$root . '/tests/../tests/InspectionFixtures.php', 'unknown.php']);
    check(count($paths['affected']) === 2 && $paths['unmatched'] === ['unknown.php']);
    check(count($inspector->impact(null, ['src/Application.php'])['affected']) === 2);
    foreach ([[], ['version' => 99, 'intents' => []], ['version' => 1, 'intents' => ['bad' => ['contract' => 'oops', 'sources' => []]]], ['version' => 1, 'intents' => ['bad' => ['contract' => str_repeat('a', 64), 'sources' => ['x' => 42]]]]] as $invalid) {
        raises(\InvalidArgumentException::class, fn () => $inspector->impact($invalid));
    }
    raises(\InvalidArgumentException::class, fn () => $inspector->impact());
};
$tests['source impact follows inherited resource classes and traits in separate files'] = static function () use ($root, $temp): void {
    file_put_contents($temp . '/ParentStore.php', '<?php namespace Lattice\\InspectionTests; trait StoreTrait {} class ParentStore implements Store { use StoreTrait; }');
    file_put_contents($temp . '/ChildStore.php', '<?php namespace Lattice\\InspectionTests; final class ChildStore extends ParentStore {}');
    require $temp . '/ParentStore.php'; require $temp . '/ChildStore.php';
    $app = new Application(); $app->resource(Store::class, new ChildStore()); $app->intent('resource')->result(Store::class);
    $before = $app->inspect($root)->snapshot();
    file_put_contents($temp . '/ParentStore.php', "\n// source changed\n", FILE_APPEND);
    $after = $app->inspect($root);
    check(isset($after->impact($before)['affected']['resource']));
    check(isset($after->impact(null, [$temp . '/ParentStore.php'])['affected']['resource']));
};
$tests['real contract changes and explicitly tracked definition files affect the correct Intent'] = static function () use ($root, $temp): void {
    $before = application()->inspect($root)->snapshot();
    $app = application(); $app->intent('terminal')->result(Store::class);
    check(array_keys($app->inspect($root)->impact($before)['affected']) === ['terminal']);
    file_put_contents($temp . '/configuration.php', '<?php // configuration');
    $tracked = $app->inspect($root, [$temp . '/configuration.php']);
    check(count($tracked->impact(null, [$temp . '/configuration.php'])['affected']) === 2);
    $snapshot = $tracked->snapshot();
    file_put_contents($temp . '/configuration.php', "\n// changed", FILE_APPEND);
    check(count($app->inspect($root, [$temp . '/configuration.php'])->impact($snapshot)['affected']) === 2);
};
$tests['definition files resolve from the working directory independently of the report root'] = static function () use ($root, $temp): void {
    $previous = getcwd(); file_put_contents($temp . '/relative-config.php', '<?php // configuration');
    try {
        chdir($temp);
        $inspector = application()->inspect($root, ['relative-config.php']);
        check(count($inspector->impact(null, [$temp . '/relative-config.php'])['affected']) === 2);
        check($inspector->impact(null, [$root . '/relative-config.php'])['affected'] === []);
        if (@symlink($temp . '/relative-config.php', $temp . '/config-alias.php')) {
            check(count($inspector->impact(null, [$temp . '/config-alias.php'])['affected']) === 2);
        }
    } finally { chdir($previous); }
};
$tests['worker lifecycle resources participate in impact even when unused by the graph'] = static function () use ($root, $temp): void {
    $file = $temp . '/Lifecycle.php';
    file_put_contents($file, '<?php namespace Lattice\\InspectionTests; final class Lifecycle implements \\Lattice\\Runtime\\Resettable { public function reset(): void {} }');
    require $file;
    $app = application(); $before = $app->inspect($root)->snapshot();
    $app->resource(Lifecycle::class, new Lifecycle());
    $inspector = $app->inspect($root);
    check(count($inspector->impact($before)['affected']) === 2);
    check(count($inspector->impact(null, [$file])['affected']) === 2);
    $snapshot = $inspector->snapshot(); file_put_contents($file, "\n// lifecycle changed\n", FILE_APPEND);
    check(count($app->inspect($root)->impact($snapshot)['affected']) === 2);
};
$tests['CLI commands run outside the project, validate snapshots and protect existing files'] = static function () use ($root, $temp): void {
    $bootstrap = $temp . '/bootstrap.php';
    file_put_contents($bootstrap, '<?php require ' . var_export($root . '/autoload.php', true) . '; require ' . var_export(__DIR__ . '/InspectionFixtures.php', true) . '; return \\Lattice\\InspectionTests\\application();');
    $run = static function (array $args) use ($root, $temp, $bootstrap): array {
        $process = proc_open([PHP_BINARY, $root . '/bin/lattice', ...$args, '--bootstrap=' . $bootstrap], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temp);
        check(is_resource($process)); fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    };
    [$exit, $json] = $run(['inspect', 'join', '--format=json']);
    check($exit === 0 && count(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['intents']) === 1);
    [$exit, $diagram] = $run(['inspect', '--format=mermaid']); check($exit === 0 && str_contains($diagram, 'flowchart TD'));
    check($run(['check'])[0] === 0);
    $snapshot = $temp . '/baseline.json';
    check($run(['snapshot', '--output=' . $snapshot])[0] === 0);
    $saved = file_get_contents($snapshot);
    check($run(['snapshot', '--output=' . $snapshot])[0] === 1 && file_get_contents($snapshot) === $saved);
    [$exit, $impact] = $run(['impact', '--baseline=' . $snapshot, '--format=json']);
    check($exit === 0 && json_decode($impact, true, 512, JSON_THROW_ON_ERROR)['affected'] === []);
    [$exit, $impact] = $run(['impact', '--changed=' . __DIR__ . '/InspectionFixtures.php', '--changed=unknown.php', '--format=json']);
    check($exit === 0 && count(json_decode($impact, true, 512, JSON_THROW_ON_ERROR)['affected']) === 2);
    foreach ([['inspect', '--format=bad'], ['inspect', 'unknown'], ['check', 'join'], ['impact'], ['impact', '--baseline=' . $bootstrap], ['check', '--format=json', '--format=text'], ['snapshot', '--output=php://stdout']] as $bad) { check($run($bad)[0] === 2, json_encode($bad)); }
    file_put_contents($bootstrap, '<?php require ' . var_export($root . '/autoload.php', true) . '; $a = new \\Lattice\\Application; $a->intent("no-result"); $a->intent("also-bad"); return $a;');
    [$exit, $json] = $run(['check', '--format=json']);
    check($exit === 1 && count(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['diagnostics']) === 2);
    check($run(['snapshot', '--output=' . $temp . '/invalid.json'])[0] === 1 && !file_exists($temp . '/invalid.json'));
};

$failures = 0;
try {
    foreach ($tests as $name => $test) {
        try { $test(); echo "PASS $name\n"; } catch (\Throwable $error) { ++$failures; fwrite(STDERR, "FAIL $name\n$error\n"); }
    }
    printf("\n%d inspection tests, %d failures\n", count($tests), $failures);
} finally {
    $resolved = realpath($temp);
    if ($resolved !== false && str_starts_with(basename($resolved), 'lattice-inspection-')) {
        foreach (new \DirectoryIterator($resolved) as $file) { if (!$file->isDot() && ($file->isFile() || $file->isLink())) { unlink($file->getPathname()); } }
        rmdir($resolved);
    }
}
exit($failures === 0 ? 0 : 1);
