<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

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
        $second = Time::second($after);
        $best = null;
        foreach ($this->schedules as $schedule) {
            $candidate = Time::next($schedule, $second);
            if ($candidate !== null && ($best === null || $candidate < $best)) {
                $best = $candidate;
            }
        }
        return $best === null ? null : Time::at($best);
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $second = Time::second($at);
        $best = null;
        foreach ($this->schedules as $schedule) {
            $candidate = Time::previous($schedule, $second);
            if ($candidate !== null && ($best === null || $candidate > $best)) {
                $best = $candidate;
            }
        }
        return $best === null ? null : Time::at($best);
    }
}
