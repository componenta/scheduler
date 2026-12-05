<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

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
        $cursor = Time::second($after);
        while ($cursor < Time::MAX) {
            // Skip a window containing the cursor without asking the inner schedule.
            $window = $this->windowAt($cursor);
            if ($window !== null) {
                $cursor = $window->until->getTimestamp();
                if ($cursor === Time::MAX) {
                    return null;
                }
            }
            $candidate = Time::next($this->schedule, $cursor);
            if ($candidate === null) {
                return null;
            }
            $window = $this->windowAt($candidate);
            if ($window === null) {
                return Time::at($candidate);
            }
            $cursor = $window->until->getTimestamp();
        }
        return null;
    }

    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $cursor = Time::second($at);
        while ($cursor >= Time::MIN) {
            $window = $this->windowAt($cursor);
            if ($window !== null) {
                $cursor = $window->from->getTimestamp() - 1;
                if ($cursor < Time::MIN) {
                    return null;
                }
            }
            $candidate = Time::previous($this->schedule, $cursor);
            if ($candidate === null) {
                return null;
            }
            $window = $this->windowAt($candidate);
            if ($window === null) {
                return Time::at($candidate);
            }
            $cursor = $window->from->getTimestamp() - 1;
        }
        return null;
    }

    private function windowAt(int $second): ?ExclusionWindow
    {
        $low = 0;
        $high = count($this->windows);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($this->windows[$mid]->from->getTimestamp() <= $second) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        $window = $this->windows[$low - 1] ?? null;
        return $window !== null && $second <= $window->until->getTimestamp() ? $window : null;
    }
}
