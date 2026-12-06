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
    public const DEFAULT_MAX_INPUTS = 10_000;

    /** @var list<ExclusionWindow> Sorted, disjoint, nonadjacent closed intervals. */
    public array $windows;

    public function __construct(public ScheduleInterface $schedule, ExclusionWindow ...$windows)
    {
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

    /**
     * Collect a potentially lazy input with a configurable pre-normalization
     * bound. Keys are ignored. Null explicitly disables the input bound.
     * @param iterable<mixed> $windows
     */
    public static function fromIterable(ScheduleInterface $schedule, iterable $windows, ?int $maxInputs = self::DEFAULT_MAX_INPUTS): self
    {
        if ($maxInputs !== null && $maxInputs < 1) {
            throw new InvalidArgumentException('Exclusion input limit must be positive or null.');
        }
        $collected = [];
        foreach ($windows as $window) {
            if ($maxInputs !== null && count($collected) >= $maxInputs) {
                throw new InvalidArgumentException('Exclusion input limit exceeded.');
            }
            if (!$window instanceof ExclusionWindow) {
                throw new InvalidArgumentException('Expected an exclusion window.');
            }
            $collected[] = $window;
        }
        return new self($schedule, ...$collected);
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
