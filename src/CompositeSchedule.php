<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\CompositionSearch;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;

/** Set union, with simultaneous occurrences deduplicated. */
final readonly class CompositeSchedule implements ScheduleInterface
{
    /** @var non-empty-list<ScheduleInterface> */
    public array $schedules;

    public function __construct(ScheduleInterface $first, ScheduleInterface ...$others)
    {
        $this->schedules = [$first, ...array_values($others)];
    }

    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $result = CompositionSearch::find($this, Time::second($after), true);
        return $result === null ? null : Time::at($result);
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $result = CompositionSearch::find($this, Time::second($at), false);
        return $result === null ? null : Time::at($result);
    }
}
