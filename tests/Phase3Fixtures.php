<?php

declare(strict_types=1);

namespace Lattice\Phase3Tests;

use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Decision;
use Lattice\Effects\TransactionManager;
use Lattice\Outcome;

final readonly class Actor
{
    public function __construct(public int $id, public bool $authenticated = true) {}
}

final readonly class RegistrationInput
{
    public function __construct(public int $id, public string $name) {}
}

final readonly class Draft
{
    public function __construct(public int $id, public int $ownerId, public string $name) {}
}

final readonly class Account
{
    public function __construct(public int $id, public string $name) {}
}

final readonly class SaveAccount
{
    public function __construct(public Account $account) {}
}

final readonly class QueueWelcome
{
    public function __construct(public Account $account) {}
}

interface Storage
{
    public function read(RegistrationInput $input): Draft;
}

final class InMemoryStorage implements Storage
{
    public int $reads = 0;
    public function __construct(private string $prefix = '') {}
    public function read(RegistrationInput $input): Draft
    {
        ++$this->reads;
        return new Draft($input->id, 7, $this->prefix . $input->name);
    }
}

final class Authenticated
{
    public int $calls = 0;
    #[Constraint]
    public function verify(Actor $actor): Decision
    {
        ++$this->calls;
        return Decision::from($actor->authenticated, 'authentication required');
    }
}

final class Ownership
{
    #[Constraint]
    public function verify(Actor $actor, Draft $draft): Decision
    {
        return Decision::from($actor->id === $draft->ownerId);
    }
}

final class ReadDraft
{
    #[Operation(requires: [Authenticated::class])]
    public function execute(RegistrationInput $input, Storage $storage): Draft
    {
        return $storage->read($input);
    }
}

final class RegisterAccount
{
    #[Operation(produces: Account::class, requires: [Ownership::class])]
    public function execute(Draft $draft): Outcome
    {
        $account = new Account($draft->id, $draft->name);
        return Outcome::of($account)->effect(new SaveAccount($account))->effect(new QueueWelcome($account));
    }
}

final class ReadDraftWithEffects
{
    #[Operation(produces: Draft::class, requires: [Authenticated::class])]
    public function execute(RegistrationInput $input, Storage $storage): Outcome
    {
        return Outcome::of($storage->read($input))->effect(new SaveAccount(new Account($input->id, $input->name)));
    }
}

final class AuthenticatedPolicy
{
    public int $calls = 0;
    #[Constraint(requires: [Authenticated::class])]
    public function verify(): Decision
    {
        ++$this->calls;
        return Decision::allow();
    }
}

final class CycleRead
{
    #[Operation(requires: [Ownership::class])]
    public function execute(RegistrationInput $input): Draft
    {
        return new Draft($input->id, 7, $input->name);
    }
}

final class BadOutcome
{
    #[Operation(produces: Account::class)]
    public function execute(RegistrationInput $input): Outcome
    {
        return Outcome::of(new Draft($input->id, 7, $input->name))->effect(new SaveAccount(new Account($input->id, $input->name)));
    }
}

final class Ledger
{
    public array $accounts = [];
    public array $outbox = [];
    public array $events = [];
}

final class RecordingTransaction implements TransactionManager
{
    private array $snapshot = [];
    public function __construct(private Ledger $ledger) {}
    public function begin(): void
    {
        $this->ledger->events[] = 'begin';
        $this->snapshot = [$this->ledger->accounts, $this->ledger->outbox];
    }
    public function commit(): void { $this->ledger->events[] = 'commit'; }
    public function rollback(): void
    {
        $this->ledger->events[] = 'rollback';
        [$this->ledger->accounts, $this->ledger->outbox] = $this->snapshot;
    }
}

function application(?InMemoryStorage $storage = null, ?Authenticated $auth = null): Application
{
    $app = new Application();
    $app->register($auth ?? new Authenticated(), Ownership::class, ReadDraft::class, RegisterAccount::class);
    $app->resource(Storage::class, $storage ?? new InMemoryStorage());
    $app->intent('account.register')->input(RegistrationInput::class, Actor::class)->require(Ownership::class)->result(Account::class);
    return $app;
}

function handlers(Application $app, Ledger $ledger, bool $failQueue = false): void
{
    $app->effect(SaveAccount::class, static function (SaveAccount $effect) use ($ledger): void {
        $ledger->events[] = 'save';
        $ledger->accounts[$effect->account->id] = $effect->account->name;
    });
    $app->effect(QueueWelcome::class, static function (QueueWelcome $effect) use ($ledger, $failQueue): void {
        $ledger->events[] = 'queue';
        if ($failQueue) { throw new \DomainException('queue failed'); }
        $ledger->outbox[] = $effect->account->id;
    });
}
