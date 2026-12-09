<?php

declare(strict_types=1);

namespace Lattice\CompilerTests;

use Lattice\Application;
use Lattice\Compiler\PlanCache;
use Lattice\Compiler\PhpCompiler;
use Lattice\Exception\CacheException;
use Lattice\Exception\InputException;
use Lattice\Exception\PlanningException;
use Lattice\Tests\Cycle;
use Lattice\Tests\CycleA;
use Lattice\Tests\DoubleValue;
use Lattice\Tests\Graph;
use Lattice\Tests\Multiplier;
use Lattice\Tests\NeedsConstruction;
use Lattice\Tests\OtherShared;
use Lattice\Tests\Result;
use Lattice\Tests\Seed;
use Lattice\Tests\Shared;
use Lattice\Tests\Throwing;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/Fixtures.php';

function check(bool $condition, string $message = 'Compiler assertion failed'): void
{
    if (!$condition) { throw new \RuntimeException($message); }
}

function raises(string $type, callable $action, string $contains = ''): void
{
    try {
        $action();
    } catch (\Throwable $error) {
        check($error instanceof $type && str_contains($error->getMessage(), $contains), "Expected {$type} / {$contains}, got {$error}");
        return;
    }
    throw new \RuntimeException("Expected {$type}.");
}

function application(?Graph $graph = null): Application
{
    $app = new Application();
    $app->register($graph ?? new Graph());
    $app->resource(Multiplier::class, DoubleValue::class);
    $app->intent('test')->input(Seed::class)->result(Result::class);
    return $app;
}

function replaceArtifact(string $file, string $source): void
{
    $checksum = PhpCompiler::checksum($source);
    if ($checksum !== null) {
        $source = preg_replace("/^    'checksum' => '[0-9a-f]{64}',$/m", "    'checksum' => '{$checksum}',", $source, 1);
    }
    file_put_contents($file, $source);
    if (function_exists('opcache_invalidate')) { @opcache_invalidate($file, true); }
}

/** @return array{int, string, string} */
function process(array $arguments, string $cwd): array
{
    $handle = proc_open([PHP_BINARY, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($handle)) { throw new \RuntimeException('Cannot start PHP child process.'); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($handle), $stdout, $stderr];
}

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lattice-compiler-' . bin2hex(random_bytes(6));
mkdir($temp);
$root = realpath($temp);
$tests = [];
$tests['direct PHP matches the interpreter and shares facts once per execution'] = static function () use ($temp): void {
    $graph = new Graph();
    $app = application($graph)->build($temp . '/diamond.php');
    check($graph->calls === 0, 'Build must not execute Operations.');
    check($app->plan('test')->isCompiled());
    check(count($app->plans()) === 1 && count($app->plan('test')->steps) === 4);
    $first = $app->run('test', new Seed(3));
    $second = $app->run('test', new Seed(7));
    check($first->left->shared->value === 6 && $second->left->shared->value === 14);
    check($first->left->shared === $first->right->shared && $first->left->shared !== $second->left->shared && $graph->calls === 2);
    check(serialize($first) === serialize(application()->run('test', new Seed(3))));
    $source = file_get_contents($temp . '/diamond.php');
    check(str_contains($source, '->shared(') && !str_contains($source, 'foreach') && !str_contains($source, 'Reflection'));
};
$tests['strict load uses current operation and resource instances'] = static function () use ($temp): void {
    $file = $temp . '/state.php';
    $make = static function (int $offset): Application {
        $app = new Application();
        $app->register(new NeedsConstruction($offset));
        $app->intent('offset')->input(Seed::class)->result(Shared::class);
        return $app;
    };
    $make(543219)->build($file);
    check(!str_contains(file_get_contents($file), '543219'), 'Object state must not be embedded.');
    $app = $make(9)->loadCompiled($file);
    check($app->run('offset', new Seed(2))->value === 11);

    $makeResource = static function (int $value): Application {
        $app = new Application();
        $app->resource(Shared::class, new Shared($value));
        $app->intent('resource')->result(Shared::class);
        return $app;
    };
    $makeResource(1)->build($temp . '/resource.php');
    check($makeResource(2)->loadCompiled($temp . '/resource.php')->run('resource')->value === 2);
};
$tests['zero-argument interface outputs and multiple Intents compile together'] = static function () use ($temp): void {
    $app = new Application();
    $app->register(new class {
        #[\Lattice\Attribute\Operation]
        public function execute(): \Lattice\Tests\InputContract { return new \Lattice\Tests\ContractFact(); }
    });
    $app->intent('constant')->result(\Lattice\Tests\InputContract::class);
    $app->intent('identity')->input(Seed::class)->result(Seed::class);
    $app->resource(Shared::class, new Shared(3));
    $app->intent('resource')->result(Shared::class);
    $app->intent('123')->result(\Lattice\Tests\InputContract::class);
    $app->build($temp . '/multiple.php');
    check(count($app->plans()) === 4);
    check($app->plan('123')->intent === '123' && $app->run('123') instanceof \Lattice\Tests\ContractFact);
    check($app->run('constant') instanceof \Lattice\Tests\ContractFact);
    $seed = new Seed(4);
    check($app->run('identity', $seed) === $seed && $app->run('resource')->value === 3);
};
$tests['compiled input validation cannot be bypassed'] = static function () use ($temp): void {
    $graph = new Graph();
    $app = application($graph)->build($temp . '/inputs.php');
    raises(InputException::class, fn () => $app->run('test'));
    raises(InputException::class, fn () => $app->run('test', new Seed(1), new Seed(2)));
    raises(InputException::class, fn () => $app->run('test', new Seed(1), new Shared(99)));
    check($graph->calls === 0);
    $identity = new Application();
    $identity->intent('identity')->input(Seed::class, Shared::class)->result(Seed::class);
    $identity->build($temp . '/identity.php');
    raises(InputException::class, fn () => $identity->run('identity', new Seed(1)));
    $seed = new Seed(2);
    check($identity->run('identity', new Shared(3), $seed) === $seed);
};
$tests['HTTP compilation preserves loaded PHP plans and output formatters'] = static function () use ($temp): void {
    $app = application()->build($temp . '/http.php');
    $router = new \Lattice\Http\Router($app);
    $router->get('/result/{value}')->intent('test')
        ->bind('value', Seed::class, static fn (string $value): Seed => new Seed((int) $value))
        ->output(static fn (Result $result): \Lattice\Http\Response => new \Lattice\Http\Response('<p>' . $result->left->shared->value . '</p>'));
    $router->compile();
    check($app->plan('test')->isCompiled());
    check($router->handle(new \Lattice\Http\Request('GET', '/result/4'))->body === '<p>8</p>');
    check($router->handle(new \Lattice\Http\Request('HEAD', '/result/4'))->body === '');
};
$tests['exceptions propagate and the next Context remains isolated'] = static function () use ($temp): void {
    $app = new Application();
    $app->register(Throwing::class);
    $app->intent('throw')->input(Seed::class)->result(Shared::class);
    $app->build($temp . '/throw.php');
    raises(\DomainException::class, fn () => $app->run('throw', new Seed(-1)));
    check($app->run('throw', new Seed(8))->value === 8);
};
$tests['source and contract changes invalidate cached plans'] = static function () use ($temp): void {
    $file = $temp . '/stale.php';
    application()->build($file);
    $app = application();
    $app->intent('test')->result(Shared::class);
    raises(CacheException::class, fn () => $app->loadCompiled($file), 'stale');
    $app->compile($file);
    check($app->plan('test')->isCompiled() && count($app->plan('test')->steps) === 1);

    $source = $temp . '/SourceOperation.php';
    $code = '<?php namespace Lattice\\CompilerTests; final class SourceOperation { #[\\Lattice\\Attribute\\Operation] public function execute(\\Lattice\\Tests\\Seed $seed): \\Lattice\\Tests\\Shared { return new \\Lattice\\Tests\\Shared($seed->value); } }';
    file_put_contents($source, $code);
    require $source;
    $make = static function (): Application {
        $app = new Application();
        $app->register(SourceOperation::class);
        $app->intent('source')->input(Seed::class)->result(Shared::class);
        return $app;
    };
    $make()->build($temp . '/source.php');
    $mtime = filemtime($source);
    file_put_contents($source, $code . "\n// Source changed without changing its loaded signature.\n");
    touch($source, $mtime);
    raises(CacheException::class, fn () => $make()->loadCompiled($temp . '/source.php'), 'stale');
    check($make()->loadCompiled($temp . '/source.php', verifySources: false)->run('source', new Seed(3))->value === 3);
};
$tests['contracts-only loading still rejects graph changes and file corruption'] = static function () use ($temp): void {
    $file = $temp . '/contracts.php';
    application()->build($file);
    $app = application()->loadCompiled($file, verifySources: false);
    check($app->plan('test')->isCompiled());
    $app->intent('test')->result(Shared::class);
    raises(CacheException::class, fn () => $app->loadCompiled($file, verifySources: false), 'stale');
    file_put_contents($file, file_get_contents($file) . "\n// changed\n");
    raises(CacheException::class, fn () => application()->loadCompiled($file, verifySources: false), 'checksum');
};
$tests['cache hits do not rewrite the artifact'] = static function () use ($temp): void {
    $file = $temp . '/hit.php';
    application()->compile($file);
    touch($file, 1000000000);
    clearstatcache(true, $file);
    $app = application()->compile($file);
    check(filemtime($file) === 1000000000 && $app->plan('test')->isCompiled());
    $app->build($file);
    check(filemtime($file) === 1000000000, 'Identical builds should not rewrite files.');
};
$tests['mutating a loaded application invalidates its in-memory plans'] = static function () use ($temp): void {
    $file = $temp . '/mutation.php';
    $app = application()->build($file);
    $old = $app->plan('test');
    $app->intent('test')->result(Shared::class);
    check(!$app->plan('test')->isCompiled());
    check($old->execute(new Seed(2)) instanceof Result);
    $app->compile($file);
    check($app->plan('test')->isCompiled() && $app->run('test', new Seed(2))->value === 4);
};
$tests['graph errors fail before replacing a working artifact'] = static function () use ($temp): void {
    $file = $temp . '/valid.php';
    application()->build($file);
    $hash = hash_file('sha256', $file);
    $ambiguous = application()->register(OtherShared::class);
    raises(PlanningException::class, fn () => $ambiguous->build($file), 'ambiguous');
    $missing = new Application();
    $missing->register(Graph::class);
    $missing->intent('test')->input(Seed::class)->result(Result::class);
    raises(PlanningException::class, fn () => $missing->build($file), 'unresolved');
    $cycle = new Application();
    $cycle->register(Cycle::class);
    $cycle->intent('cycle')->result(CycleA::class);
    raises(PlanningException::class, fn () => $cycle->build($file), 'cyclic');
    check(hash_file('sha256', $file) === $hash);
};
$tests['missing, malformed, version-mismatched and corrupt caches fail closed'] = static function () use ($temp): void {
    raises(CacheException::class, fn () => application()->loadCompiled($temp . '/missing.php'), 'not found');
    $file = $temp . '/corrupt.php';
    application()->build($file);
    $source = file_get_contents($file);
    replaceArtifact($file, str_replace("'version' => " . PlanCache::VERSION, "'version' => 999", $source));
    raises(CacheException::class, fn () => application()->loadCompiled($file));
    application()->compile($file);
    replaceArtifact($file, str_replace('return [', 'return [INVALID PHP !!!', file_get_contents($file)));
    raises(CacheException::class, fn () => application()->loadCompiled($file));
    check(application()->compile($file)->run('test', new Seed(4))->left->shared->value === 8);
    $source = file_get_contents($file);
    replaceArtifact($file, str_replace("'inputs' => array (", "'bad-inputs' => array (", $source));
    raises(CacheException::class, fn () => application()->loadCompiled($file), 'Malformed');
};
$tests['a checksum detects file edits even with cached opcodes'] = static function () use ($temp): void {
    $file = $temp . '/checksum.php';
    application()->build($file);
    file_put_contents($file, file_get_contents($file) . "\n// accidental edit\n");
    raises(CacheException::class, fn () => application()->loadCompiled($file), 'checksum');
    check(application()->compile($file)->run('test', new Seed(3))->left->shared->value === 6);
};
$tests['cache output cannot overwrite arbitrary existing application files'] = static function () use ($temp): void {
    $file = $temp . '/user-code.php';
    file_put_contents($file, '<?php return "user file";');
    raises(CacheException::class, fn () => application()->build($file), 'Refusing');
    check(file_get_contents($file) === '<?php return "user file";');
    raises(CacheException::class, fn () => application()->build($temp));
    raises(CacheException::class, fn () => application()->build('php://memory'));
    check(glob($temp . '/.lattice-*') === []);
};
$tests['a fresh PHP process loads compiled plans and the CLI builds them'] = static function () use ($temp): void {
    $autoload = var_export(dirname(__DIR__) . '/autoload.php', true);
    $fixtures = var_export(__DIR__ . '/Fixtures.php', true);
    $bootstrap = $temp . '/bootstrap.php';
    file_put_contents($bootstrap, "<?php\nrequire {$autoload};\nrequire {$fixtures};\n" . <<<'PHP'
$app = new \Lattice\Application();
$app->register(\Lattice\Tests\Graph::class);
$app->resource(\Lattice\Tests\Multiplier::class, \Lattice\Tests\DoubleValue::class);
$app->intent('test')->input(\Lattice\Tests\Seed::class)->result(\Lattice\Tests\Result::class);
return $app;
PHP);
    [$code, $stdout, $stderr] = process([dirname(__DIR__) . '/bin/lattice', 'build'], $temp);
    check($code === 0 && str_contains($stdout, 'Built 1 Intent'), $stderr);
    $probe = $temp . '/probe.php';
    file_put_contents($probe, <<<'PHP'
<?php
$app = require __DIR__ . '/bootstrap.php';
$app->loadCompiled(__DIR__ . '/generated/plans.php');
if (!$app->plan('test')->isCompiled()) { exit(1); }
echo $app->run('test', new \Lattice\Tests\Seed(9))->left->shared->value;
PHP);
    [$code, $stdout, $stderr] = process([$probe], $temp);
    check($code === 0 && $stdout === '18', $stderr);
    [$code] = process([dirname(__DIR__) . '/bin/lattice', 'build', '--bootstrap=bootstrap.php', '--output=bootstrap.php'], $temp);
    check($code === 2, 'CLI must protect its bootstrap from overwrite.');
    [$code] = process([dirname(__DIR__) . '/bin/lattice', 'build', '--unknown=1'], $temp);
    check($code === 2);
    [$code] = process([dirname(__DIR__) . '/bin/lattice', 'build', '--bootstrap=missing.php'], $temp);
    check($code === 1);
};

$failures = 0;
try {
    foreach ($tests as $name => $test) {
        try {
            $test();
            echo "PASS {$name}\n";
        } catch (\Throwable $error) {
            ++$failures;
            fwrite(STDERR, "FAIL {$name}\n{$error}\n");
        }
    }
    printf("\n%d compiler/cache tests, %d failures\n", count($tests), $failures);
} finally {
    if (is_string($root) && realpath($temp) === $root) {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if (!str_starts_with($entry->getPathname(), $root . DIRECTORY_SEPARATOR)) { throw new \RuntimeException('Unsafe test cleanup.'); }
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); }
        }
        rmdir($root);
    }
}
exit($failures === 0 ? 0 : 1);
