<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, DateListSchedule, ExcludedSchedule, ExclusionWindow, IntervalSchedule, SearchLimitedSchedule, SearchLimits};
use Componenta\Scheduler\Exception\SearchLimitException;
use InvalidArgumentException;

/** @return array<string, \Closure(): void> */
function searchLimitCases(): array
{
    return [
        'explicit query limits validate configuration and preserve exact request and depth boundaries' => static function (): void {
            foreach ([0, -1] as $bad) {
                throws(InvalidArgumentException::class, static fn () => new SearchLimits(maxRequests: $bad));
                throws(InvalidArgumentException::class, static fn () => new SearchLimits(maxDepth: $bad));
            }
            $defaults = new SearchLimits();
            same([$defaults->maxRequests, $defaults->maxDepth], [65536, 8192]);
            $unlimited = SearchLimits::unlimited();
            same([$unlimited->maxRequests, $unlimited->maxDepth], [null, null]);
            $leaf = new DateListSchedule(at(0), at(10));
            $union = new CompositeSchedule($leaf, $leaf);
            $allowed = new SearchLimitedSchedule($union, new SearchLimits(4, 1));
            $denied = new SearchLimitedSchedule($union, new SearchLimits(3, 1));
            same(ts($allowed->nextRunAfter(at(0))), 10);
            same(ts($allowed->previousRunAtOrBefore(at(0))), 0);
            throws(SearchLimitException::class, static fn () => $denied->nextRunAfter(at(0)));
            throws(SearchLimitException::class, static fn () => $denied->previousRunAtOrBefore(at(0)));
            same(ts($allowed->nextRunAfter(at(0))), 10);
            $chain = new BoundedSchedule(new ExcludedSchedule($leaf));
            same(ts((new SearchLimitedSchedule($chain, new SearchLimits(null, 2)))->nextRunAfter(at(0))), 10);
            throws(SearchLimitException::class, static fn () => (new SearchLimitedSchedule($chain, new SearchLimits(null, 1)))->nextRunAfter(at(0)));
        },
        'nested search policies can tighten but never reset or relax a shared budget' => static function (): void {
            $leaf = new DateListSchedule(at(0), at(10));
            $nested = new SearchLimitedSchedule($leaf, SearchLimits::unlimited());
            $root = new CompositeSchedule($leaf, $nested, $leaf);
            // root wrapper, union, first leaf, nested wrapper, memo hit, last memo hit
            same(ts((new SearchLimitedSchedule($root, new SearchLimits(6, 1)))->nextRunAfter(at(0))), 10);
            throws(SearchLimitException::class, static fn () => (new SearchLimitedSchedule($root, new SearchLimits(5, 1)))->nextRunAfter(at(0)));
            // The stricter nested limit includes prior requests and cannot be
            // escaped by using an unlimited root or re-entering the same leaf.
            $tight = new CompositeSchedule($leaf, new SearchLimitedSchedule($leaf, new SearchLimits(2, null)));
            throws(SearchLimitException::class, static fn () => (new SearchLimitedSchedule($tight, SearchLimits::unlimited()))->nextRunAfter(at(0)));
            // Depth consumed in an earlier branch also counts when a later
            // branch introduces a tighter depth limit.
            $deep = new BoundedSchedule(new BoundedSchedule($leaf));
            $root = new CompositeSchedule($deep, new SearchLimitedSchedule($leaf, new SearchLimits(null, 2)));
            throws(SearchLimitException::class, static fn () => (new SearchLimitedSchedule($root, SearchLimits::unlimited()))->previousRunAtOrBefore(at(10)));
            same(ts((new SearchLimitedSchedule($deep, SearchLimits::unlimited()))->previousRunAtOrBefore(at(10))), 10);
        },
        'explicit unlimited search permits a large trusted graph while defaults remain bounded' => static function (): void {
            $leaf = new DateListSchedule(at(0), at(10));
            $root = $leaf;
            $nodes = [$leaf];
            for ($i = 0; $i < 1100; ++$i) {
                $root = new CompositeSchedule(...array_fill(0, 64, $root));
                $nodes[] = $root;
            }
            try {
                throws(SearchLimitException::class, static fn () => $root->nextRunAfter(at(0)));
                $unlimited = new SearchLimitedSchedule($root, SearchLimits::unlimited());
                same(ts($unlimited->nextRunAfter(at(0))), 10);
                same(ts($unlimited->previousRunAtOrBefore(at(0))), 0);
                unset($unlimited);
            } finally {
                unset($root);
                while ($nodes !== []) { array_pop($nodes); }
            }
        },
        'materialized unions date lists and exclusion windows are not capped by old input counts' => static function (): void {
            $leaf = new IntervalSchedule(at(0), 2);
            $union = new CompositeSchedule(...array_fill(0, 100, $leaf));
            same(count($union->schedules), 100);
            same(ts($union->nextRunAfter(at(0))), 2);
            $dates = new DateListSchedule(...array_map(at(...), range(0, 10001)));
            same(count($dates->instants), 10002);
            same(ts($dates->previousRunAtOrBefore(at(10001))), 10001);
            $windows = [];
            for ($i = 1; $i <= 10001; ++$i) { $windows[] = ExclusionWindow::instant(at($i * 2)); }
            $excluded = new ExcludedSchedule($leaf, ...$windows);
            same(count($excluded->windows), 10001);
            same(ts($excluded->nextRunAfter(at(0))), 20004);
            same(ts($excluded->previousRunAtOrBefore(at(20002))), 0);
            $strict = new SearchLimitedSchedule($excluded, new SearchLimits(100, null));
            throws(SearchLimitException::class, static fn () => $strict->nextRunAfter(at(0)));
            same(ts((new SearchLimitedSchedule($excluded, SearchLimits::unlimited()))->nextRunAfter(at(0))), 20004);
        },
        'large direct exclusion fast path obeys the default request budget' => static function (): void {
            $leaf = new IntervalSchedule(at(0), 2);
            $windows = [];
            for ($i = 1; $i <= 65534; ++$i) { $windows[] = ExclusionWindow::instant(at($i * 2)); }
            $allowed = new ExcludedSchedule($leaf, ...$windows);
            same(ts($allowed->nextRunAfter(at(0))), 131070);
            $windows[] = ExclusionWindow::instant(at(131070));
            $excess = new ExcludedSchedule($leaf, ...$windows);
            throws(SearchLimitException::class, static fn () => $excess->nextRunAfter(at(0)));
            $configured = new SearchLimitedSchedule($excess, new SearchLimits(65538, 1));
            same(ts($configured->nextRunAfter(at(0))), 131072);
        },
        'streamed exclusion collection has an explicit configurable input budget before normalization' => static function (): void {
            $leaf = new IntervalSchedule(at(0), 1);
            $window = ExclusionWindow::instant(at(1));
            $count = 0;
            $source = static function () use (&$count, $window): \Generator {
                for ($i = 0; $i < 10; ++$i) { ++$count; yield 'duplicate' => $window; }
            };
            throws(InvalidArgumentException::class, static fn () => ExcludedSchedule::fromIterable($leaf, $source(), 3));
            same($count, 4);
            $count = 0;
            $schedule = ExcludedSchedule::fromIterable($leaf, $source(), 10);
            same($count, 10);
            same(count($schedule->windows), 1);
            same(ts($schedule->nextRunAfter(at(0))), 2);
            same(count(ExcludedSchedule::fromIterable($leaf, $source(), null)->windows), 1);
            throws(InvalidArgumentException::class, static fn () => ExcludedSchedule::fromIterable($leaf, [], 0));
            throws(InvalidArgumentException::class, static fn () => ExcludedSchedule::fromIterable($leaf, [at(1)]));
        },
    ];
}
