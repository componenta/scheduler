<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\CompositionSearch;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Intersect an immutable schedule with an inclusive absolute-time interval. */
final readonly class BoundedSchedule implements ScheduleInterface
{
    public ?DateTimeImmutable $from;
    public ?DateTimeImmutable $until;

    public function __construct(public ScheduleInterface $schedule, ?DateTimeImmutable $from = null, ?DateTimeImmutable $until = null)
    {
        $first = $from === null ? Time::MIN : Time::exact($from);
        $last = $until === null ? Time::MAX : Time::exact($until);
        if ($first > $last) {
            throw new InvalidArgumentException('Schedule start must not follow its end.');
        }
        $this->from = $from === null ? null : Time::at($first);
        $this->until = $until === null ? null : Time::at($last);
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
