<?php

declare(strict_types=1);

namespace Lattice\Phase3Tests;

use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Compiler\PhpCompiler;
use Lattice\Compiler\PlanCache;
use Lattice\Decision;
use Lattice\Effects\PdoTransactionManager;
use Lattice\Exception\CacheException;
use Lattice\Exception\ConstraintViolation;
use Lattice\Exception\DefinitionException;
use Lattice\Exception\EffectException;
use Lattice\Exception\InputException;
use Lattice\Exception\PlanningException;
use Lattice\Http\Request;
use Lattice\Http\Router;
use Lattice\Outcome;

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/Phase3Fixtures.php';

function check(bool $condition, string $message = 'Phase 3 assertion failed'): void
{
    if (!$condition) { throw new \RuntimeException($message); }
}

function raises(string $type, callable $action): void
{
    try { $action(); } catch (\Throwable $error) {
        check($error instanceof $type, "Expected {$type}; got {$error}");
        return;
    }
    throw new \RuntimeException("Expected {$type}");
}

function prepare(Application $app, bool $compiled, string $file): Application
{
    return $compiled ? $app->build($file) : $app->compile();
}

$temp = sys_get_temp_dir() . '/lattice-phase3-' . bin2hex(random_bytes(6));
mkdir($temp);
$root = realpath($temp);
$tests = [];
foreach ([false, true] as $compiled) {
    $mode = $compiled ? 'compiled' : 'interpreted';
    $file = $temp . '/' . $mode . '.php';
    $tests["{$mode}: constraints gate reads and Effects, once per execution"] = static function () use ($compiled, $file): void {
        $storage = new InMemoryStorage();
        $auth = new Authenticated();
        $ledger = new Ledger();
        $app = application($storage, $auth);
        $app->intent('account.register')->require(Authenticated::class);
        handlers($app, $ledger);
        $app->transaction(new RecordingTransaction($ledger));
        prepare($app, $compiled, $file);
        check($auth->calls === 0 && $storage->reads === 0 && $ledger->events === [], 'Planning must not run application methods.');
        raises(ConstraintViolation::class, fn () => $app->run('account.register', new RegistrationInput(101, 'Alice'), new Actor(7, false)));
        check($storage->reads === 0 && $ledger->events === [], 'Authentication must precede protected reads.');
        $result = $app->run('account.register', new RegistrationInput(101, 'Alice'), new Actor(7));
        check($result instanceof Account && $result->name === 'Alice');
        check($auth->calls === 2 && $storage->reads === 1, 'Shared constraints run once per execution.');
        check($ledger->events === ['begin', 'save', 'queue', 'commit']);
        raises(ConstraintViolation::class, fn () => $app->run('account.register', new RegistrationInput(102, 'Bob'), new Actor(8)));
        check(count($ledger->accounts) === 1 && $storage->reads === 2 && $auth->calls === 3);
    };
    $tests["{$mode}: Intent constraints apply when the output is already available"] = static function () use ($compiled, $file): void {
        $app = new Application();
        $app->register(Authenticated::class);
        $account = new Account(1, 'Provided');
        $app->resource(Account::class, $account);
        $app->intent('resource')->input(Actor::class)->require(Authenticated::class)->result(Account::class);
        prepare($app, $compiled, $file);
        raises(ConstraintViolation::class, fn () => $app->run('resource', new Actor(7, false)));
        check($app->run('resource', new Actor(7)) === $account);
        raises(InputException::class, fn () => $app->run('resource'));
    };
    $tests["{$mode}: simulation enforces constraints and replaces resources without writes"] = static function () use ($compiled, $file): void {
        $storage = new InMemoryStorage();
        $ledger = new Ledger();
        $app = application($storage);
        handlers($app, $ledger);
        $app->transaction(new RecordingTransaction($ledger));
        prepare($app, $compiled, $file);
        $fake = new InMemoryStorage('Sim:');
        $result = $app->simulate('account.register')->with(new Actor(7), new RegistrationInput(1, 'Alice'))->replace(Storage::class, $fake)->run();
        $result->assertOutput(Account::class)->assertEffect(SaveAccount::class, 1)->assertEffect(QueueWelcome::class, 1)->assertNoEffectsExecuted();
        check($result->output->name === 'Sim:Alice' && $fake->reads === 1 && $storage->reads === 0 && $ledger->events === []);
        raises(ConstraintViolation::class, fn () => $app->simulate('account.register')->with(new Actor(7, false), new RegistrationInput(1, 'Alice'))->run());
        raises(DefinitionException::class, fn () => $app->simulate('account.register')->with(new Actor(7), new RegistrationInput(1, 'Alice'))->replace(Account::class, new Account(2, 'Bad'))->run());
        check($app->run('account.register', new Actor(7), new RegistrationInput(2, 'Bob'))->name === 'Bob');
    };
    $tests["{$mode}: preflight checks all handlers before any write"] = static function () use ($compiled, $file): void {
        $app = application();
        $ledger = new Ledger();
        $app->effect(SaveAccount::class, static function (SaveAccount $effect) use ($ledger): void { $ledger->accounts[] = $effect->account; });
        $app->transaction(new RecordingTransaction($ledger));
        prepare($app, $compiled, $file);
        raises(EffectException::class, fn () => $app->run('account.register', new Actor(7), new RegistrationInput(1, 'Alice')));
        check($ledger->accounts === [] && $ledger->events === []);
        check(count($app->simulate('account.register')->with(new Actor(7), new RegistrationInput(1, 'Alice'))->run()->effects) === 2);
    };
    $tests["{$mode}: a late denial discards Effects already declared by dependencies"] = static function () use ($compiled, $file): void {
        $app = new Application();
        $app->register(Authenticated::class, Ownership::class, ReadDraftWithEffects::class, RegisterAccount::class);
        $storage = new InMemoryStorage();
        $app->resource(Storage::class, $storage);
        $app->intent('late')->input(Actor::class, RegistrationInput::class)->require(Ownership::class)->result(Account::class);
        $ledger = new Ledger();
        handlers($app, $ledger);
        $app->transaction(new RecordingTransaction($ledger));
        prepare($app, $compiled, $file);
        raises(ConstraintViolation::class, fn () => $app->run('late', new Actor(8), new RegistrationInput(1, 'Denied')));
        check($storage->reads === 1 && $ledger->events === [], 'Collected dependency Effects must not run after a denial.');
        $result = $app->simulate('late')->with(new Actor(7), new RegistrationInput(2, 'Allowed'))->run();
        $result->assertEffect(SaveAccount::class, 2)->assertNoEffectsExecuted();
    };
    $tests["{$mode}: constraints can require other constraints"] = static function () use ($compiled, $file): void {
        $app = new Application();
        $policy = new AuthenticatedPolicy();
        $app->register($policy, Authenticated::class);
        $app->intent('policy')->input(Actor::class)->require(AuthenticatedPolicy::class)->result(Actor::class);
        prepare($app, $compiled, $file);
        raises(ConstraintViolation::class, fn () => $app->run('policy', new Actor(7, false)));
        check($policy->calls === 0);
        check($app->run('policy', new Actor(7))->id === 7 && $policy->calls === 1);
    };
    $tests["{$mode}: failed Effects roll back and the next execution succeeds independently"] = static function () use ($compiled, $file): void {
        $ledger = new Ledger();
        $app = application();
        handlers($app, $ledger, true);
        $app->transaction(new RecordingTransaction($ledger));
        prepare($app, $compiled, $file);
        raises(EffectException::class, fn () => $app->run('account.register', new Actor(7), new RegistrationInput(1, 'Alice')));
        check($ledger->accounts === [] && $ledger->outbox === [] && $ledger->events === ['begin', 'save', 'queue', 'rollback']);
        $next = application();
        handlers($next, $ledger);
        $next->transaction(new RecordingTransaction($ledger));
        prepare($next, $compiled, $file);
        $next->run('account.register', new Actor(7), new RegistrationInput(2, 'Bob'));
        check($ledger->accounts === [2 => 'Bob'] && $ledger->outbox === [2]);
    };
    $tests["{$mode}: Outcome result types are checked before dispatch"] = static function () use ($compiled, $file): void {
        $app = new Application();
        $app->register(BadOutcome::class);
        $app->intent('bad')->input(RegistrationInput::class)->result(Account::class);
        $calls = 0;
        $app->effect(SaveAccount::class, static function () use (&$calls): void { ++$calls; });
        prepare($app, $compiled, $file);
        raises(DefinitionException::class, fn () => $app->run('bad', new RegistrationInput(1, 'Alice')));
        check($calls === 0);
    };
    $tests["{$mode}: HTTP denies without exposing reasons or executing writes"] = static function () use ($compiled, $file): void {
        $storage = new InMemoryStorage();
        $app = application($storage);
        prepare($app, $compiled, $file);
        $router = new Router($app);
        $router->get('/register/{name}/{actor}')->intent('account.register')
            ->bind('name', RegistrationInput::class, static fn (string $name) => new RegistrationInput(1, $name))
            ->bind('actor', Actor::class, static fn (string $actor) => new Actor(7, $actor === 'yes'));
        $response = $router->handle(new Request('GET', '/register/Alice/no'));
        check($response->status === 403 && $response->body === '{"error":"Forbidden."}' && $storage->reads === 0);
        check($app->plan('account.register')->isCompiled() === $compiled);
    };
}

$tests['missing constraints and constraint/Fact cycles fail at build time'] = static function () use ($temp): void {
    $app = new Application();
    $app->register(ReadDraft::class, RegisterAccount::class);
    $app->resource(Storage::class, new InMemoryStorage());
    $app->intent('missing')->input(Actor::class, RegistrationInput::class)->result(Account::class);
    raises(PlanningException::class, fn () => $app->build($temp . '/missing.php'));
    $cycle = new Application();
    $cycle->register(Ownership::class, CycleRead::class);
    $cycle->intent('cycle')->input(Actor::class, RegistrationInput::class)->require(Ownership::class)->result(Draft::class);
    raises(PlanningException::class, fn () => $cycle->build($temp . '/cycle.php'));
};
$tests['invalid declarations and duplicate registrations are rejected'] = static function (): void {
    $invalid = [
        new class { #[Constraint] public function verify(): bool { return true; } },
        new class { #[Constraint] public function verify(): ?Decision { return null; } },
        new class { #[Operation] public function execute(): Outcome { return Outcome::of(new Account(1, 'X')); } },
        new class { #[Operation(produces: Account::class)] public function execute(): Account { return new Account(1, 'X'); } },
        new class { #[Operation(produces: Outcome::class)] public function execute(): Outcome { return Outcome::of(Outcome::of(new Account(1, 'X'))); } },
        new class { #[Constraint] #[Operation] public function verify(): Decision { return Decision::allow(); } },
        new class { #[Constraint] public function one(): Decision { return Decision::allow(); } #[Constraint] public function two(): Decision { return Decision::allow(); } },
    ];
    foreach ($invalid as $operation) { raises(DefinitionException::class, fn () => (new Application())->register($operation)); }
    $app = application();
    raises(DefinitionException::class, fn () => $app->register(Authenticated::class));
    raises(DefinitionException::class, fn () => $app->intent('account.register')->require(Ownership::class));
    $app->effect(SaveAccount::class, static function (): void {});
    raises(DefinitionException::class, fn () => $app->effect(SaveAccount::class, static function (): void {}));
    raises(DefinitionException::class, fn () => $app->effect(Storage::class, static function (): void {}));
};
$tests['cache loading rejects a missing mandatory constraint even for a resource result'] = static function () use ($temp): void {
    $make = static function (): Application {
        $app = new Application();
        $app->register(Authenticated::class);
        $app->resource(Account::class, new Account(1, 'Existing'));
        $app->intent('protected')->input(Actor::class)->require(Authenticated::class)->result(Account::class);
        return $app;
    };
    $file = $temp . '/boundary.php';
    $make()->build($file);
    $source = file_get_contents($file);
    $needle = '  0 => ' . var_export(Authenticated::class . '::verify', true) . ",\n";
    check(str_contains($source, $needle));
    $source = str_replace($needle, '', $source);
    $hash = PhpCompiler::checksum($source);
    file_put_contents($file, preg_replace("/^    'checksum' => '[0-9a-f]{64}',$/m", "    'checksum' => '{$hash}',", $source, 1));
    if (function_exists('opcache_invalidate')) { opcache_invalidate($file, true); }
    raises(CacheException::class, fn () => $make()->loadCompiled($file, verifySources: false));
};
$tests['loaded plans bind current handlers and reject changed constraint contracts'] = static function () use ($temp): void {
    $file = $temp . '/rebind.php';
    $first = application();
    $firstLedger = new Ledger();
    handlers($first, $firstLedger);
    $first->build($file);
    $next = application();
    $nextLedger = new Ledger();
    handlers($next, $nextLedger);
    $next->loadCompiled($file, verifySources: false)->run('account.register', new Actor(7), new RegistrationInput(1, 'Next'));
    check($firstLedger->accounts === [] && $nextLedger->accounts === [1 => 'Next']);
    $next->intent('account.register')->require(Authenticated::class);
    raises(CacheException::class, fn () => $next->loadCompiled($file, verifySources: false));
    $source = str_replace("'version' => " . PlanCache::VERSION, "'version' => 1", file_get_contents($file));
    $hash = PhpCompiler::checksum($source);
    file_put_contents($file, preg_replace("/^    'checksum' => '[0-9a-f]{64}',$/m", "    'checksum' => '{$hash}',", $source, 1));
    if (function_exists('opcache_invalidate')) { opcache_invalidate($file, true); }
    raises(CacheException::class, fn () => application()->loadCompiled($file, verifySources: false));
};
$tests['SQLite account and outbox writes commit or roll back together'] = static function () use ($temp): void {
    if (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
        echo "SKIP SQLite integration: enable pdo_sqlite (also exercised in Docker).\n";
        return;
    }
    foreach ([false, true] as $compiled) {
        $db = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $db->exec('CREATE TABLE outbox (id INTEGER PRIMARY KEY, topic TEXT NOT NULL)');
        $db->exec("INSERT INTO outbox VALUES (101, 'existing')");
        $app = application();
        $app->effect(SaveAccount::class, static function (SaveAccount $effect) use ($db): void {
            $db->prepare('INSERT INTO accounts VALUES (?, ?)')->execute([$effect->account->id, $effect->account->name]);
        });
        $app->effect(QueueWelcome::class, static function (QueueWelcome $effect) use ($db): void {
            $db->prepare('INSERT INTO outbox VALUES (?, ?)')->execute([$effect->account->id, 'welcome']);
        });
        $app->transaction(new PdoTransactionManager($db));
        prepare($app, $compiled, $temp . '/pdo.php');
        raises(EffectException::class, fn () => $app->run('account.register', new Actor(7), new RegistrationInput(101, 'Failed')));
        check((int) $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 0 && !$db->inTransaction());
        $app->run('account.register', new Actor(7), new RegistrationInput(102, 'Committed'));
        check((int) $db->query('SELECT COUNT(*) FROM accounts')->fetchColumn() === 1 && (int) $db->query('SELECT COUNT(*) FROM outbox')->fetchColumn() === 2);
        $db->beginTransaction();
        raises(EffectException::class, fn () => $app->run('account.register', new Actor(7), new RegistrationInput(103, 'Nested')));
        check($db->inTransaction(), 'The framework must not roll back a caller-owned transaction.');
        $db->rollBack();
    }
};

$failures = 0;
try {
    foreach ($tests as $name => $test) {
        try { $test(); echo "PASS {$name}\n"; } catch (\Throwable $error) { ++$failures; fwrite(STDERR, "FAIL {$name}\n{$error}\n"); }
    }
    printf("\n%d Phase 3 tests, %d failures\n", count($tests), $failures);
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
