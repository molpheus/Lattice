<?php
declare(strict_types=1);
namespace Lattice\Example\Runtime;

use Lattice\Application;
use Lattice\Attribute\Constraint;
use Lattice\Attribute\Operation;
use Lattice\Decision;
use Lattice\Runtime\Codec;
use Lattice\Runtime\Io;
use Lattice\Runtime\Resettable;

final readonly class Task
{
    public function __construct(public int $value, public int $delayMs = 100) {}
}
final readonly class Left { public function __construct(public int $value) {} }
final readonly class Right { public function __construct(public int $value) {} }
final readonly class Result
{
    public function __construct(public int $value, public int $pid, public int $jobCount) {}
}
final class JobState implements Resettable
{
    public int $count = 0;
    public function reset(): void { $this->count = 0; }
}
final class ValidTask
{
    #[Constraint]
    public function check(Task $task): Decision { return Decision::from($task->value >= 0 && $task->delayMs >= 0 && $task->delayMs <= 1000); }
}
final class Calculate
{
    #[Operation]
    public function left(Task $task): Left { Io::sleep($task->delayMs / 1000); return new Left($task->value); }
    #[Operation]
    public function right(Task $task): Right { Io::sleep($task->delayMs / 1000); return new Right($task->value); }
    #[Operation]
    public function combine(Left $left, Right $right, JobState $state): Result { return new Result($left->value + $right->value, getmypid(), ++$state->count); }
}
function application(): Application
{
    $app = new Application(); $app->register(ValidTask::class, Calculate::class); $app->resource(JobState::class, new JobState());
    $app->intent('calculate')->input(Task::class)->require(ValidTask::class)->result(Result::class);
    return $app;
}
function codec(): Codec
{
    $codec = new Codec();
    $codec->register('task', Task::class, static fn (Task $task): array => ['value' => $task->value, 'delayMs' => $task->delayMs], static function (array $data): Task {
        if (!is_int($data['value'] ?? null) || !is_int($data['delayMs'] ?? null) || $data['value'] > 1000000000 || $data['value'] < -1000000000) { throw new \InvalidArgumentException('Invalid Task.'); }
        return new Task($data['value'], $data['delayMs']);
    });
    $codec->register('result', Result::class, static fn (Result $result): array => ['value' => $result->value, 'pid' => $result->pid, 'jobCount' => $result->jobCount], static function (array $data): Result {
        foreach (['value', 'pid', 'jobCount'] as $key) { if (!is_int($data[$key] ?? null)) { throw new \InvalidArgumentException('Invalid Result.'); } }
        return new Result($data['value'], $data['pid'], $data['jobCount']);
    });
    return $codec;
}
