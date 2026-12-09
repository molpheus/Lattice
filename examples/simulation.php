<?php

declare(strict_types=1);

use Lattice\Example\Registration\QueueWelcomeMail;
use Lattice\Example\Registration\RegistrationInput;
use Lattice\Example\Registration\SaveUser;
use Lattice\Example\Registration\User;

$app = require __DIR__ . '/registration-bootstrap.php';
if (isset($argv[1])) { $app->loadCompiled($argv[1]); }
$result = $app->simulate('user.register')->with(new RegistrationInput('Alice', 'alice@example.com'))->run();
$result->assertOutput(User::class)->assertEffect(SaveUser::class, 1)->assertEffect(QueueWelcomeMail::class, 1)->assertNoEffectsExecuted();
echo json_encode([
    'output' => $result->output,
    'effects' => array_map(static fn (object $effect): string => $effect::class, $result->effects),
    'executed_effects' => $result->executedEffectCount,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
