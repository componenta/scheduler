<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\CompositionSearch;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Set union, with simultaneous occurrences deduplicated. */
final readonly class CompositeSchedule implements ScheduleInterface
{
    /** @var non-empty-list<ScheduleInterface> */
    public array $schedules;

    public function __construct(ScheduleInterface $first, ScheduleInterface ...$others)
    {
        if (count($others) > 63) {
            throw new InvalidArgumentException('A composite accepts at most 64 direct members.');
        }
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
