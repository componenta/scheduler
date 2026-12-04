<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;

/** Immutable transport-neutral snapshot; does not expose a schedule object or a closure. */
final readonly class Occurrence
{
    public string $id;
    public string $taskId;
    public string $handler;
    public string $payload;
    public DateTimeImmutable $scheduledAt;

    public function __construct(ScheduledTask $task, DateTimeImmutable $scheduledAt)
    {
        $second = Time::exact($scheduledAt);
        $this->id = hash('sha256', "componenta-scheduler:v1\0" . $task->id . "\0" . $second);
        $this->taskId = $task->id;
        $this->handler = $task->handler;
        $this->payload = $task->payload;
        $this->scheduledAt = Time::at($second);
    }
}
