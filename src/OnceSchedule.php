<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;

final readonly class OnceSchedule implements ScheduleInterface
{
    public DateTimeImmutable $at;
    private int $second;

    public function __construct(DateTimeImmutable $at)
    {
        $this->second = Time::exact($at);
        $this->at = Time::at($this->second);
    }

    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        return $this->second > Time::second($after) ? $this->at : null;
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        return $this->second <= Time::second($at) ? $this->at : null;
    }
}
