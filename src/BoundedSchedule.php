<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Intersect an immutable schedule with an inclusive absolute-time interval. */
final readonly class BoundedSchedule implements ScheduleInterface
{
    public ?DateTimeImmutable $from;
    public ?DateTimeImmutable $until;
    private int $first;
    private int $last;

    public function __construct(public ScheduleInterface $schedule, ?DateTimeImmutable $from = null, ?DateTimeImmutable $until = null)
    {
        $this->first = $from === null ? Time::MIN : Time::exact($from);
        $this->last = $until === null ? Time::MAX : Time::exact($until);
        if ($this->first > $this->last) {
            throw new InvalidArgumentException('Schedule start must not follow its end.');
        }
        $this->from = $from === null ? null : Time::at($this->first);
        $this->until = $until === null ? null : Time::at($this->last);
    }

    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $second = Time::second($after);
        if ($second >= $this->last) {
            return null;
        }
        $candidate = $second < $this->first
            ? Time::atOrAfter($this->schedule, $this->first)
            : Time::next($this->schedule, $second);
        return $candidate !== null && $candidate <= $this->last ? Time::at($candidate) : null;
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $second = Time::second($at);
        if ($second < $this->first) {
            return null;
        }
        $candidate = Time::previous($this->schedule, min($second, $this->last));
        return $candidate !== null && $candidate >= $this->first ? Time::at($candidate) : null;
    }
}
