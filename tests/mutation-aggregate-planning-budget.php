<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CapacityRecoveryPolicy, CommitResult, IntervalSchedule, MemoryStore, MissedRunPolicy, OnceSchedule, PlanningFailurePolicy, ScheduleState, Scheduler};
use InvalidArgumentException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function aggregatePlanningBudgetCases(): array
{
    return [
        'aggregate planning budget preserves ordered prefix and resumes deferred snapshots on later ticks' => static function (): void {
            $clock = new TestClock(at(6));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            foreach (['a', 'b'] as $name) {
                $scheduler->register(task($name, new IntervalSchedule(at(0), 1)), at(0));
            }
            $scheduler->register(task('c', new OnceSchedule(at(1))), at(0));
            $before = $store->state('c');
            $report = $scheduler->tick(3, 3, 4);
            same([$report->examined, $report->advanced, $report->staged, $report->deferred], [2, 2, 4, 1]);
            same([ts($store->state('a')?->nextRun), ts($store->state('b')?->nextRun)], [3, 1]);
            same($store->state('c'), $before);
            $report = $scheduler->tick(3, 3, 4);
            same([$report->examined, $report->advanced, $report->staged, $report->deferred], [2, 2, 4, 1]);
            $seen = [];
            while (($delivery = $store->claim(10)) !== null) {
                $seen[] = [$delivery->occurrence->taskId, ts($delivery->occurrence->scheduledAt)];
                same($store->acknowledge($delivery), true);
            }
            same($seen, [['a', 0], ['a', 1], ['a', 2], ['b', 0], ['b', 1], ['b', 2], ['b', 3], ['c', 1]]);
            $report = $scheduler->tick(3, 3);
            same([$report->examined, $report->advanced, $report->staged, $report->deferred], [2, 2, 6, 0]);
        },
        'aggregate planning budget charges the original batch after capacity reduction or rejection' => static function (): void {
            foreach ([CapacityRecoveryPolicy::Block, CapacityRecoveryPolicy::ReduceBatch] as $policy) {
                $clock = new TestClock(at(6));
                $store = new MemoryStore($clock, outboxCapacity: 1);
                $scheduler = new Scheduler($store, $clock, capacityRecovery: $policy);
                $scheduler->register(task('a', new IntervalSchedule(at(0), 1)), at(0));
                $scheduler->register(task('b', new OnceSchedule(at(1))), at(0));
                $before = $store->state('b');
                $report = $scheduler->tick(2, 4, 4);
                $expected = $policy === CapacityRecoveryPolicy::Block ? [1, 0, 0, 1, 1] : [1, 1, 1, 0, 1];
                same([$report->examined, $report->advanced, $report->staged, $report->capacityBlocked, $report->deferred], $expected);
                same($store->state('b'), $before);
                same($store->pendingCount, $expected[2]);
            }
        },
        'aggregate planning budget charges a conflicting proposal but never advances its cursor' => static function (): void {
            $clock = new TestClock(at(6));
            $store = new MemoryStore($clock, outboxCapacity: 1);
            $probe = new StoreFaultProbe($store, static fn (string $method, int $ordinal, mixed $result): mixed => $method === 'commit' ? CommitResult::Conflict : $result);
            $scheduler = new Scheduler($probe, $clock);
            $scheduler->register(task('a', new IntervalSchedule(at(0), 1)), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(1))), at(0));
            $first = $store->state('a');
            $second = $store->state('b');
            $report = $scheduler->tick(2, 3, 3);
            same([$report->examined, $report->advanced, $report->staged, $report->conflicts, $report->deferred], [1, 0, 0, 1, 1]);
            same($store->state('a'), $first);
            same($store->state('b'), $second);
            same($store->pendingCount, 0);
        },
        'aggregate planning budget reserves the full allowance after handled planning failure' => static function (): void {
            foreach ([PlanningFailurePolicy::Continue, PlanningFailurePolicy::PauseFailed] as $policy) {
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock);
                $scheduler = new Scheduler($store, $clock, failurePolicy: $policy);
                $failure = new RuntimeException('broken recurrence');
                $scheduler->register(task('a', failingSchedule($failure)), at(0));
                $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
                $report = $scheduler->tick(2, 2, 2);
                same([$report->examined, $report->advanced, $report->planningFailed, $report->deferred], [1, 0, 1, 1]);
                same($report->planningFailures[0]->cause, $failure);
                same($store->state('a')?->paused, $policy === PlanningFailurePolicy::PauseFailed);
                same($store->pendingCount, 0);
            }
        },
        'empty skip plans leave aggregate planning slots available and latest costs one slot' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('skip', new OnceSchedule(at(0)), MissedRunPolicy::Skip, 0), at(0));
            $scheduler->register(task('latest', new IntervalSchedule(at(1), 1), MissedRunPolicy::Latest), at(0));
            $scheduler->register(task('tail', new OnceSchedule(at(2))), at(0));
            $report = $scheduler->tick(3, 10, 1);
            same([$report->examined, $report->advanced, $report->staged, $report->deferred], [2, 2, 1, 1]);
            same($store->state('skip')?->nextRun, null);
            $delivery = $store->claim(10) ?? throw new RuntimeException('Missing occurrence.');
            same([$delivery->occurrence->taskId, ts($delivery->occurrence->scheduledAt)], ['latest', 10]);
            same($store->acknowledge($delivery), true);
            same($scheduler->tick(3, 10, 1)->staged, 1);
        },
        'invalid aggregate planning budgets fail before sampling the clock or changing state' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $snapshot = $store->state('a');
            $clock->time = at(-1);
            foreach ([0, -1, PHP_INT_MIN] as $invalid) {
                same(throws(InvalidArgumentException::class, static fn () => $scheduler->tick(1, 1, $invalid))->getMessage(), 'Tick limits exceed the configured positive range.');
            }
            same($store->state('a'), $snapshot);
            same($store->pendingCount, 0);
            $clock->time = at(10);
            $report = $scheduler->tick(1, 1, PHP_INT_MAX);
            same([$report->staged, $report->deferred], [1, 0]);
        },
        'aggregate budget does not hide a malformed tail of the due batch' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
            $probe = new StoreFaultProbe($store, static fn (string $method, int $ordinal, mixed $result): mixed => $method === 'due' ? [$result[0], $result[0]] : $result);
            $scheduler = new Scheduler($probe, $clock);
            throws(\Componenta\Scheduler\Exception\ScheduleContractException::class, static fn () => $scheduler->tick(2, 1, 1));
            same($store->pendingCount, 0);
            same([$store->state('a')?->revision, $store->state('b')?->revision], [0, 0]);
        },
    ];
}
