<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, DateListSchedule, ExcludedSchedule, IntervalSchedule, MissedRunPolicy};
use Componenta\Scheduler\Exception\SearchLimitException;

/** @return array<string, \Closure(): void> */
function compositionLimitCases(): array
{
    return [
        'composition request budget includes cache hits and resets on each lookup' => static function (): void {
            $leaf = new DateListSchedule(at(0), at(100));
            $root = $leaf;
            $nodes = [$leaf];
            for ($i = 0; $i < 1023; ++$i) {
                $root = new CompositeSchedule(...array_fill(0, 64, $root));
                $nodes[] = $root;
            }
            // Root + 63 children + 1023 * 64 child requests = 65536.
            $allowed = new CompositeSchedule(...array_fill(0, 63, $root));
            $excess = new CompositeSchedule(...array_fill(0, 64, $root));
            try {
                same(ts($allowed->nextRunAfter(at(0))), 100);
                same(ts($allowed->previousRunAtOrBefore(at(0))), 0);
                same($allowed->nextRunAfter(at(100)), null);
                throws(SearchLimitException::class, static fn () => $excess->nextRunAfter(at(0)));
                throws(SearchLimitException::class, static fn () => $excess->previousRunAtOrBefore(at(0)));
                same(ts($allowed->nextRunAfter(at(0))), 100);
            } finally {
                unset($allowed, $excess, $root);
                while ($nodes !== []) { array_pop($nodes); }
            }
        },
        'composition depth budget permits its exact boundary and rejects another frame' => static function (): void {
            $root = new DateListSchedule(at(0), at(100));
            $nodes = [$root];
            for ($i = 0; $i < 8192; ++$i) {
                $root = $i % 2 === 0 ? new BoundedSchedule($root) : new ExcludedSchedule($root);
                $nodes[] = $root;
            }
            $excess = new BoundedSchedule($root);
            try {
                same(ts($root->nextRunAfter(at(0))), 100);
                same(ts($root->previousRunAtOrBefore(at(0))), 0);
                throws(SearchLimitException::class, static fn () => $excess->nextRunAfter(at(0)));
                throws(SearchLimitException::class, static fn () => $excess->previousRunAtOrBefore(at(0)));
                same(ts($root->previousRunAtOrBefore(at(100))), 100);
            } finally {
                unset($excess, $root);
                while ($nodes !== []) { array_pop($nodes); }
            }
        },
        'composition budget failure leaves scheduler state and outbox unchanged' => static function (): void {
            $root = new IntervalSchedule(at(0), 1);
            $nodes = [$root];
            for ($i = 0; $i < 2000; ++$i) {
                $root = new BoundedSchedule($root);
                $nodes[] = $root;
            }
            $before = $after = [];
            for ($i = 1; $i <= 40; ++$i) {
                $before[] = new BoundedSchedule($root, until: at($i));
                $after[] = new BoundedSchedule($root, from: at($i));
            }
            $registration = new CompositeSchedule(...$after);
            $schedule = new CompositeSchedule(...$before);
            [$clock, $store, $scheduler] = setup(100);
            throws(SearchLimitException::class, static fn () => $scheduler->register(task('oversized', $registration), at(1)));
            same($store->state('oversized'), null);
            same($store->scheduleCount, 0);
            same($scheduler->register(task('bounded', $schedule, MissedRunPolicy::Latest), at(1)), true);
            $snapshot = $store->state('bounded');
            throws(SearchLimitException::class, static fn () => $scheduler->tick());
            same($store->state('bounded'), $snapshot);
            same($store->pendingCount, 0);
            $clock->time = at(10);
            $report = $scheduler->tick();
            same($report->advanced, 1);
            same($report->staged, 1);
            same(ts($store->state('bounded')?->nextRun), 11);
            $delivery = $store->claim(10);
            same(ts($delivery?->occurrence->scheduledAt), 10);
        },
    ];
}
