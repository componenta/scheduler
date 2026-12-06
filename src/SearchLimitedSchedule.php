<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\CompositionSearch;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;

/** Select an explicit query-local composition resource policy. */
final readonly class SearchLimitedSchedule implements ScheduleInterface
{
    public function __construct(public ScheduleInterface $schedule, public SearchLimits $limits) {}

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
