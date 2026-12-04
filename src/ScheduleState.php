<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ScheduleState
{
    public ?DateTimeImmutable $nextRun;

    public function __construct(
        public ScheduledTask $task,
        public int $revision,
        ?DateTimeImmutable $nextRun,
        public bool $paused = false,
    ) {
        if ($revision < 0) {
            throw new InvalidArgumentException('Revision must be nonnegative.');
        }
        $this->nextRun = $nextRun === null ? null : Time::at(Time::exact($nextRun));
    }
}
