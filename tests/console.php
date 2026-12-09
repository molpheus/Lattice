<?php

declare(strict_types=1);

namespace Lattice\ConsoleTests;

use Lattice\Application;
use Lattice\Http\Request;
use Lattice\Http\Router;

require dirname(__DIR__) . '/autoload.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

/** @return array{int, string, string} */
function command(string $cwd, array $arguments): array
{
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/bin/lattice', ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Cannot start the generator.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lattice-console-' . bin2hex(random_bytes(6));
if (!mkdir($temp)) {
    throw new \RuntimeException('Cannot create test directory.');
}
$testRoot = realpath($temp);
$checks = 0;
try {
    [$code, $output] = command($temp, ['--help']);
    check($code === 0 && str_contains($output, 'make:page'), 'Help should list both generators.');
    ++$checks;

    [$code, $output, $error] = command($temp, ['make:feature', 'user.profile', '--dry-run']);
    check($code === 0 && str_contains($output, 'App\\Features\\User\\Profile') && !file_exists($temp . '/application'), 'Dry-run must not write files: ' . $error);
    ++$checks;

    foreach ([
        ['make:feature'],
        ['unknown', 'Profile'],
        ['make:feature', '../escape'],
        ['make:feature', '/absolute'],
        ['make:feature', 'User..Profile'],
        ['make:feature', '1Profile'],
        ['make:feature', 'Profile', '--namespace=Bad;Namespace'],
        ['make:feature', 'Profile', '--title=wrong-command'],
        ['make:feature', 'Profile', '--directory'],
        ['make:feature', 'Profile', '--directory='],
        ['make:feature', 'Profile', '--namespace=One', '--namespace=Two'],
        ['make:page', 'Page', '--path=/../escape'],
        ['make:page', 'Page', '--path=/page/{id}'],
        ['make:page', 'Page', '--path=/page?query=1'],
    ] as $arguments) {
        [$code, , $error] = command($temp, $arguments);
        check($code === 2 && $error !== '' && !file_exists($temp . '/application'), 'Invalid input must fail without writing: ' . implode(' ', $arguments));
        ++$checks;
    }

    [$code, , $error] = command($temp, ['make:feature', 'Account.Profile', '--directory', 'modules', '--namespace=Demo\\Features']);
    check($code === 0, 'Feature generation failed: ' . $error);
    $feature = $temp . '/modules/Account/Profile';
    $app = new Application();
    (require $feature . '/register.php')($app);
    $app->compile();
    $result = $app->run('account.profile', new \Demo\Features\Account\Profile\Input('generated feature works'));
    check($result->value === 'generated feature works', 'Generated feature must execute its Intent.');
    ++$checks;

    $hash = hash_file('sha256', $feature . '/Execute.php');
    [$code, , $error] = command($temp, ['make:feature', 'Account.Profile', '--directory=modules']);
    check($code === 1 && str_contains($error, 'already exists') && hash_file('sha256', $feature . '/Execute.php') === $hash, 'An existing module must be preserved.');
    ++$checks;

    $title = '顧客 "一覧" <script>alert(1)</script> \' {{namespace}}';
    [$code, , $error] = command($temp, ['make:page', 'CustomerList', '--title=' . $title, '--path=/customers/list']);
    check($code === 0, 'Page generation failed: ' . $error);
    $page = $temp . '/application/Pages/CustomerList';
    (require $page . '/register.php')($app);
    $router = new Router($app);
    (require $page . '/routes.php')($router);
    $router->compile();
    $response = $router->handle(new Request('GET', '/customers/list'));
    check($response->status === 200 && $response->headers['Content-Type'] === 'text/html; charset=UTF-8', 'Generated page must return HTML.');
    check(str_contains($response->body, htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) && !str_contains($response->body, '<script>'), 'Page content must be escaped and PHP-quoted.');
    check(ob_get_level() === 0, 'Page rendering must clean up its output buffer.');
    ++$checks;

    $head = $router->handle(new Request('HEAD', '/customers/list'));
    check($head->status === 200 && $head->body === '' && (int) $head->headers['Content-Length'] === strlen($response->body), 'Generated page must support HEAD.');
    check($router->handle(new Request('GET', '/missing'))->status === 404, 'Unknown pages must return 404.');
    check($router->handle(new Request('POST', '/customers/list'))->status === 405, 'Generated GET page must reject POST.');
    ++$checks;

    [$code, , $error] = command($temp, ['make:page', 'ユーザー一覧']);
    check($code === 0, 'Unicode page generation failed: ' . $error);
    $unicodePage = $temp . '/application/Pages/ユーザー一覧';
    (require $unicodePage . '/register.php')($app);
    $unicodeRouter = new Router($app);
    (require $unicodePage . '/routes.php')($unicodeRouter);
    check($unicodeRouter->handle(new Request('GET', '/' . rawurlencode('ユーザー一覧')))->status === 200, 'Unicode page names must generate usable URLs.');
    ++$checks;

    [$code, $output] = command($temp, ['make:feature', 'user-profile', '--dry-run']);
    check($code === 0 && str_contains($output, 'App\\Features\\UserProfile') && str_contains($output, 'Intent: user-profile'), 'Hyphenated names must generate PHP identifiers.');
    ++$checks;
    echo "PASS {$checks} CLI generation and generated application checks\n";
} finally {
    // Only remove this test's freshly created, verified temporary directory.
    if (realpath($temp) === $testRoot && is_string($testRoot)) {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($testRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if (!str_starts_with($entry->getPathname(), $testRoot . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('Refusing cleanup outside test directory.');
            }
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($testRoot);
    }
}
