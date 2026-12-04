<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Fixed elapsed seconds, not a local calendar interval. */
final readonly class IntervalSchedule implements ScheduleInterface
{
    public DateTimeImmutable $anchor;
    private int $start;

    public function __construct(DateTimeImmutable $anchor, public int $seconds)
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('Interval must be positive.');
        }
        $this->start = Time::exact($anchor);
        $this->anchor = Time::at($this->start);
    }

    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $second = Time::second($after);
        if ($second < $this->start) {
            return $this->anchor;
        }
        $ordinal = intdiv($second - $this->start, $this->seconds) + 1;
        if ($ordinal > intdiv(Time::MAX - $this->start, $this->seconds)) {
            return null;
        }
        return Time::at($this->start + $ordinal * $this->seconds);
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $second = Time::second($at);
        if ($second < $this->start) {
            return null;
        }
        return Time::at($this->start + intdiv($second - $this->start, $this->seconds) * $this->seconds);
    }
}
