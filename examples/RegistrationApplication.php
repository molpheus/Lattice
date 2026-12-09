<?php

declare(strict_types=1);

namespace Lattice\Example\Registration;

use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Decision;
use Lattice\Effects\PdoTransactionManager;
use Lattice\Outcome;

final readonly class RegistrationInput
{
    public function __construct(public string $name, public string $email) {}
}

final readonly class User
{
    public function __construct(public string $name, public string $email) {}
}

final readonly class RegistrationPolicy
{
    public function __construct(public bool $open) {}
}

final class ValidRegistration
{
    #[Constraint]
    public function verify(RegistrationInput $input): Decision
    {
        return Decision::from(trim($input->name) !== '' && filter_var($input->email, FILTER_VALIDATE_EMAIL) !== false);
    }
}

final class RegistrationOpen
{
    #[Constraint]
    public function verify(RegistrationPolicy $policy): Decision
    {
        return Decision::from($policy->open, 'Registration is closed.');
    }
}

final readonly class SaveUser
{
    public function __construct(public User $user) {}
}

final readonly class QueueWelcomeMail
{
    public function __construct(public User $user) {}
}

final class RegisterUser
{
    #[Operation(produces: User::class, requires: [RegistrationOpen::class])]
    public function execute(RegistrationInput $input): Outcome
    {
        $user = new User($input->name, $input->email);
        return Outcome::of($user)->effect(new SaveUser($user))->effect(new QueueWelcomeMail($user));
    }
}

/** Graph declarations work without PDO; handlers are bound only for actual writes. */
function registrationApplication(?\PDO $db = null, bool $open = true): Application
{
    $app = new Application();
    $app->register(ValidRegistration::class, RegistrationOpen::class, RegisterUser::class);
    $app->resource(RegistrationPolicy::class, new RegistrationPolicy($open));
    $app->intent('user.register')->input(RegistrationInput::class)
        ->require(ValidRegistration::class, RegistrationOpen::class)->result(User::class);
    if ($db !== null) {
        $app->effect(SaveUser::class, static function (SaveUser $effect) use ($db): void {
            $db->prepare('INSERT INTO users (email, name) VALUES (?, ?)')->execute([$effect->user->email, $effect->user->name]);
        });
        // Persist the delivery request in the same database transaction, not SMTP.
        $app->effect(QueueWelcomeMail::class, static function (QueueWelcomeMail $effect) use ($db): void {
            $db->prepare('INSERT INTO outbox (kind, payload) VALUES (?, ?)')->execute(['welcome', json_encode($effect->user, JSON_THROW_ON_ERROR)]);
        });
        $app->transaction(new PdoTransactionManager($db));
    }
    return $app;
}
