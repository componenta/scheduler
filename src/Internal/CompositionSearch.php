<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

use Componenta\Scheduler\BoundedSchedule;
use Componenta\Scheduler\CompositeSchedule;
use Componenta\Scheduler\ExcludedSchedule;
use Componenta\Scheduler\Exception\SearchLimitException;
use Componenta\Scheduler\ExclusionWindow;
use Componenta\Scheduler\ScheduleInterface;
use Componenta\Scheduler\SearchLimitedSchedule;
use Componenta\Scheduler\SearchLimits;
use Generator;

/**
 * Evaluate a graph of built-in schedule compositions with a query-local cache.
 * Unknown implementations are opaque leaves; they retain their own contracts.
 *
 * @internal
 * @phpstan-type Request array{ScheduleInterface, int}
 * @phpstan-type Steps Generator<int, Request, int|null, int|null>
 */
final class CompositionSearch
{
    public static function find(ScheduleInterface $root, int $second, bool $forward): ?int
    {
        if (($root instanceof BoundedSchedule || $root instanceof ExcludedSchedule) &&
            !($root->schedule instanceof CompositeSchedule || $root->schedule instanceof BoundedSchedule || $root->schedule instanceof ExcludedSchedule || $root->schedule instanceof SearchLimitedSchedule)) {
            // A single unary wrapper has no shared branches. Its effective
            // cursor moves strictly in one direction, so a cache is redundant.
            $steps = self::steps($root, $second, $forward);
            $requests = 1;
            while ($steps->valid()) {
                if (++$requests > SearchLimits::DEFAULT_MAX_REQUESTS) {
                    throw new SearchLimitException('Composition lookup exceeded its node request budget.');
                }
                [$leaf, $query] = $steps->current();
                $steps->send($forward ? Time::next($leaf, $query) : Time::previous($leaf, $query));
            }
            return $steps->getReturn();
        }
        // Direction is fixed for the entire lookup. All reachable schedule objects
        // are retained by the root graph, so their identities cannot be reused.
        /** @var array<int, array<int, int|null>> $memo */
        $memo = [];
        /** @var list<array{int, int, Steps}> $stack */
        $stack = [];
        $node = $root;
        $maxRequests = $root instanceof SearchLimitedSchedule ? $root->limits->maxRequests : SearchLimits::DEFAULT_MAX_REQUESTS;
        $maxDepth = $root instanceof SearchLimitedSchedule ? $root->limits->maxDepth : SearchLimits::DEFAULT_MAX_DEPTH;
        $requests = 0;
        $depthSeen = 0;
        while (true) {
            // Count policy nodes and memo hits, not just distinct evaluations.
            if ($requests === PHP_INT_MAX || ($maxRequests !== null && $requests >= $maxRequests)) {
                throw new SearchLimitException('Composition lookup exceeded its node request budget.');
            }
            ++$requests;
            if ($node instanceof SearchLimitedSchedule) {
                // The root selects the initial policy. A nested policy can
                // only tighten the whole lookup, including work already done.
                $maxRequests = self::tighten($maxRequests, $node->limits->maxRequests);
                $maxDepth = self::tighten($maxDepth, $node->limits->maxDepth);
                if ($maxRequests !== null && $requests > $maxRequests) {
                    throw new SearchLimitException('Composition lookup exceeded its node request budget.');
                }
                if ($maxDepth !== null && $depthSeen > $maxDepth) {
                    throw new SearchLimitException('Composition lookup exceeded its active depth budget.');
                }
                // A policy wrapper has no suspended composition frame.
                $node = $node->schedule;
                continue;
            }
            $id = spl_object_id($node);
            if (isset($memo[$id]) && array_key_exists($second, $memo[$id])) {
                $result = $memo[$id][$second];
            } elseif ($node instanceof CompositeSchedule || $node instanceof BoundedSchedule || $node instanceof ExcludedSchedule) {
                $depth = count($stack) + 1;
                if ($maxDepth !== null && $depth > $maxDepth) {
                    throw new SearchLimitException('Composition lookup exceeded its active depth budget.');
                }
                $depthSeen = max($depthSeen, $depth);
                $steps = self::steps($node, $second, $forward);
                if ($steps->valid()) {
                    $stack[] = [$id, $second, $steps];
                    [$node, $second] = $steps->current();
                    continue;
                }
                $result = $steps->getReturn();
                $memo[$id][$second] = $result;
            } else {
                $result = $forward ? Time::next($node, $second) : Time::previous($node, $second);
                $memo[$id][$second] = $result;
            }

            while ($stack !== []) {
                [$parent, $query, $steps] = $stack[count($stack) - 1];
                $steps->send($result);
                if ($steps->valid()) {
                    [$node, $second] = $steps->current();
                    continue 2;
                }
                array_pop($stack);
                $result = $steps->getReturn();
                $memo[$parent][$query] = $result;
            }
            return $result;
        }
    }

    /** Null denotes no limit; nested policy cannot relax a finite limit. */
    private static function tighten(?int $current, ?int $nested): ?int
    {
        if ($current === null) {
            return $nested;
        }
        return $nested === null ? $current : min($current, $nested);
    }

    /** @return Steps */
    private static function steps(CompositeSchedule|BoundedSchedule|ExcludedSchedule $node, int $second, bool $forward): Generator
    {
        if ($node instanceof CompositeSchedule) {
            $best = null;
            foreach ($node->schedules as $member) {
                $candidate = yield [$member, $second];
                if ($candidate !== null && ($best === null || ($forward ? $candidate < $best : $candidate > $best))) {
                    $best = $candidate;
                }
            }
            return $best;
        }

        if ($node instanceof BoundedSchedule) {
            $first = $node->from?->getTimestamp() ?? Time::MIN;
            $last = $node->until?->getTimestamp() ?? Time::MAX;
            if ($forward) {
                if ($second >= $last) {
                    return null;
                }
                // The input is nonnegative. A bound ahead of it is strictly
                // above the epoch start, so first - 1 is a valid next query.
                $candidate = yield [$node->schedule, max($second, $first - 1)];
                return $candidate !== null && $candidate <= $last ? $candidate : null;
            }
            if ($second < $first) {
                return null;
            }
            $candidate = yield [$node->schedule, min($second, $last)];
            return $candidate !== null && $candidate >= $first ? $candidate : null;
        }

        $cursor = $second;
        while ($forward ? $cursor < Time::MAX : $cursor >= Time::MIN) {
            $window = self::windowAt($node, $cursor);
            if ($window !== null) {
                $cursor = $forward ? $window->until->getTimestamp() : $window->from->getTimestamp() - 1;
                if ($forward ? $cursor === Time::MAX : $cursor < Time::MIN) {
                    return null;
                }
            }
            $candidate = yield [$node->schedule, $cursor];
            if ($candidate === null) {
                return null;
            }
            $window = self::windowAt($node, $candidate);
            if ($window === null) {
                return $candidate;
            }
            $cursor = $forward ? $window->until->getTimestamp() : $window->from->getTimestamp() - 1;
        }
        return null;
    }

    private static function windowAt(ExcludedSchedule $node, int $second): ?ExclusionWindow
    {
        $low = 0;
        $high = count($node->windows);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($node->windows[$mid]->from->getTimestamp() <= $second) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        $window = $node->windows[$low - 1] ?? null;
        return $window !== null && $second <= $window->until->getTimestamp() ? $window : null;
    }
}
