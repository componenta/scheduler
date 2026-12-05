<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\CompositionSearch;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Subtract a finite union of absolute intervals from an immutable schedule. */
final readonly class ExcludedSchedule implements ScheduleInterface
{
    public const MAX_WINDOWS = 10000;

    /** @var list<ExclusionWindow> Sorted, disjoint, nonadjacent closed intervals. */
    public array $windows;

    public function __construct(public ScheduleInterface $schedule, ExclusionWindow ...$windows)
    {
        if (count($windows) > self::MAX_WINDOWS) {
            throw new InvalidArgumentException('Exclusions accept at most 10000 input windows.');
        }
        // usort also reindexes named variadic arguments as a list.
        usort($windows, static fn (ExclusionWindow $a, ExclusionWindow $b): int => $a->from <=> $b->from);
        $normalized = [];
        foreach ($windows as $window) {
            $index = count($normalized) - 1;
            $previous = $normalized[$index] ?? null;
            if ($previous === null || $window->from->getTimestamp() > $previous->until->getTimestamp() + 1) {
                $normalized[] = $window;
                continue;
            }
            if ($window->until > $previous->until) {
                $normalized[$index] = new ExclusionWindow($previous->from, $window->until);
            }
        }
        $this->windows = $normalized;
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
