<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** An immutable finite set of explicit UTC instants, including the empty set. */
final readonly class DateListSchedule implements ScheduleInterface
{
    public const MAX_INPUTS = 10000;

    /** @var list<DateTimeImmutable> Sorted, distinct, whole-second UTC instants. */
    public array $instants;

    public function __construct(DateTimeImmutable ...$instants)
    {
        if (count($instants) > self::MAX_INPUTS) {
            throw new InvalidArgumentException('Date list accepts at most 10000 input instants.');
        }
        $members = [];
        foreach ($instants as $instant) {
            $members[Time::exact($instant)] = true;
        }
        ksort($members, SORT_NUMERIC);
        $this->instants = array_map(Time::at(...), array_keys($members));
    }

    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        return $this->instants[$this->upperBound(Time::second($after))] ?? null;
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        return $this->instants[$this->upperBound(Time::second($at)) - 1] ?? null;
    }

    /** Index of the first instant strictly later than the query second. */
    private function upperBound(int $second): int
    {
        $low = 0;
        $high = count($this->instants);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($this->instants[$mid]->getTimestamp() <= $second) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        return $low;
    }
}
