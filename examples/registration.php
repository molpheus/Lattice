<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/RegistrationApplication.php';

if (!class_exists(\PDO::class) || !in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
    throw new \RuntimeException('Enable pdo_sqlite to run this transactional example.');
}
$db = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE users (email TEXT PRIMARY KEY, name TEXT NOT NULL)');
$db->exec('CREATE TABLE outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, payload TEXT NOT NULL)');
$app = \Lattice\Example\Registration\registrationApplication($db);
if (isset($argv[1])) { $app->loadCompiled($argv[1]); }
$input = new \Lattice\Example\Registration\RegistrationInput('Alice', 'alice@example.com');
$simulation = $app->simulate('user.register')->with($input)->run();
$simulation->assertNoEffectsExecuted();
printf("After simulation: users=%d, outbox=%d\n", $db->query('SELECT COUNT(*) FROM users')->fetchColumn(), $db->query('SELECT COUNT(*) FROM outbox')->fetchColumn());
$user = $app->run('user.register', $input);
echo json_encode($user, JSON_THROW_ON_ERROR) . PHP_EOL;
printf("After execution: users=%d, outbox=%d\n", $db->query('SELECT COUNT(*) FROM users')->fetchColumn(), $db->query('SELECT COUNT(*) FROM outbox')->fetchColumn());
