<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CapacityRecoveryPolicy, CommitResult, DateListSchedule, IntervalSchedule, MemoryStore, MissedRunPolicy, OnceSchedule, Planner, PlanningFailurePolicy, PlanningLimits, Scheduler};
use RuntimeException;

/** @return array<string, \Closure(): void> */
function capacityRecoveryCases(): array
{
    return [
        'opt-in capacity recovery preserves every catch-up occurrence and lets later schedules progress' => static function (): void {
            $clock = new TestClock(at(6));
            $store = new MemoryStore($clock, outboxCapacity: 1);
            $legacy = new Scheduler($store, $clock);
            $legacy->register(task('a', new IntervalSchedule(at(0), 1)), at(0));
            $legacy->register(task('b', new OnceSchedule(at(1))), at(0));
            $before = $store->state('a');
            $report = $legacy->tick(1, 7);
            same([$report->examined, $report->advanced, $report->staged, $report->capacityBlocked], [1, 0, 0, 1]);
            same($store->state('a'), $before);
            $scheduler = new Scheduler($store, $clock, capacityRecovery: CapacityRecoveryPolicy::ReduceBatch);
            $seen = [];
            foreach (range(1, 8) as $i) {
                $report = $scheduler->tick(1, 7);
                same([$report->examined, $report->advanced, $report->staged, $report->capacityBlocked, $report->conflicts], [1, 1, 1, 0, 0]);
                $delivery = $store->claim(10) ?? throw new RuntimeException('Missing occurrence.');
                $seen[] = [$delivery->occurrence->taskId, ts($delivery->occurrence->scheduledAt)];
                same($store->acknowledge($delivery), true);
            }
            same($seen, [['a', 0], ['a', 1], ['b', 1], ['a', 2], ['a', 3], ['a', 4], ['a', 5], ['a', 6]]);
            same([$store->state('a')?->revision, ts($store->state('a')?->nextRun), $store->state('b')?->nextRun], [7, 7, null]);
            same($scheduler->tick(1, 7)->examined, 0);
        },
        'recovery truncates a skip plan to its first omitted irregular occurrence' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, outboxCapacity: 2);
            $scheduler = new Scheduler($store, $clock, capacityRecovery: CapacityRecoveryPolicy::ReduceBatch);
            $scheduler->register(task('skip', new DateListSchedule(at(1), at(6), at(7), at(9), at(10)), MissedRunPolicy::Skip, 4), at(0));
            $seen = [];
            foreach ([9, null] as $cursor) {
                $report = $scheduler->tick(1, 10);
                same([$report->advanced, $report->staged, $report->capacityBlocked], [1, 2, 0]);
                same(ts($store->state('skip')?->nextRun), $cursor);
                for ($i = 0; $i < 2; ++$i) {
                    $delivery = $store->claim(10) ?? throw new RuntimeException('Missing occurrence.');
                    $seen[] = ts($delivery->occurrence->scheduledAt);
                    same($store->acknowledge($delivery), true);
                }
            }
            same($seen, [6, 7, 9, 10]);
        },
        'capacity recovery respects the independent store batch ceiling' => static function (): void {
            $clock = new TestClock(at(6));
            $store = new MemoryStore($clock, planningLimits: new PlanningLimits(100, 3));
            $scheduler = new Scheduler($store, $clock, new Planner(PlanningLimits::unlimited()), capacityRecovery: CapacityRecoveryPolicy::ReduceBatch);
            $scheduler->register(task('limited', new IntervalSchedule(at(0), 1)), at(0));
            $report = $scheduler->tick(1, 7);
            same([$report->advanced, $report->staged, $report->capacityBlocked, ts($store->state('limited')?->nextRun)], [1, 3, 0, 3]);
            $seen = [];
            while (($delivery = $store->claim(10)) !== null) {
                $seen[] = ts($delivery->occurrence->scheduledAt);
                same($store->acknowledge($delivery), true);
            }
            same($seen, [0, 1, 2]);
        },
        'full capacity blocks a single run without losing it and permits a zero-run skip plan' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, outboxCapacity: 1);
            $scheduler = new Scheduler($store, $clock, capacityRecovery: CapacityRecoveryPolicy::ReduceBatch);
            $scheduler->register(task('occupy', new OnceSchedule(at(0))), at(0));
            same($scheduler->tick()->staged, 1);
            $scheduler->register(task('blocked', new IntervalSchedule(at(1), 1)), at(0));
            $scheduler->register(task('skip', new OnceSchedule(at(2)), MissedRunPolicy::Skip, 0), at(0));
            $before = $store->state('blocked');
            $report = $scheduler->tick(2, 7);
            same([$report->examined, $report->advanced, $report->staged, $report->capacityBlocked], [2, 1, 0, 1]);
            same($store->state('blocked'), $before);
            same($store->state('skip')?->nextRun, null);
            $delivery = $store->claim(10) ?? throw new RuntimeException('Missing occurrence.');
            same($store->acknowledge($delivery), true);
            same($scheduler->tick(2, 7)->staged, 1);
            same(ts($store->state('blocked')?->nextRun), 2);
        },
        'capacity recovery terminates on a concurrent revision conflict' => static function (): void {
            $clock = new TestClock(at(6));
            $store = new MemoryStore($clock, outboxCapacity: 1);
            $results = [];
            $probe = new StoreFaultProbe($store, static function (string $method, int $ordinal, mixed $result) use ($store, &$results): mixed {
                if ($method === 'commit') {
                    $results[] = $result;
                    if ($ordinal === 1) {
                        same($result, CommitResult::Capacity);
                        $store->setPaused('a', true);
                        $store->setPaused('a', false);
                    }
                }
                return $result;
            });
            $scheduler = new Scheduler($probe, $clock, capacityRecovery: CapacityRecoveryPolicy::ReduceBatch);
            $scheduler->register(task('a', new IntervalSchedule(at(0), 1)), at(0));
            $report = $scheduler->tick(1, 7);
            same($results, [CommitResult::Capacity, CommitResult::Conflict]);
            same([$report->advanced, $report->staged, $report->capacityBlocked, $report->conflicts], [0, 0, 0, 1]);
            same([$store->state('a')?->revision, ts($store->state('a')?->nextRun), $store->pendingCount], [2, 0, 0]);
        },
        'capacity recovery never retries an uncertain commit or treats it as planning failure' => static function (): void {
            $clock = new TestClock(at(6));
            $store = new MemoryStore($clock, outboxCapacity: 1);
            $error = new RuntimeException('commit response lost');
            $results = [];
            $probe = new StoreFaultProbe($store, static function (string $method, int $ordinal, mixed $result) use ($error, &$results): mixed {
                if ($method !== 'commit') { return $result; }
                $results[] = $result;
                return $ordinal === 2 ? $error : $result;
            });
            $scheduler = new Scheduler($probe, $clock, failurePolicy: PlanningFailurePolicy::Continue, capacityRecovery: CapacityRecoveryPolicy::ReduceBatch);
            $scheduler->register(task('a', new IntervalSchedule(at(0), 1)), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(1))), at(0));
            same(throws(RuntimeException::class, static fn () => $scheduler->tick(2, 2)), $error);
            same($results, [CommitResult::Capacity, CommitResult::Committed]);
            same([$store->pendingCount, ts($store->state('a')?->nextRun), ts($store->state('b')?->nextRun)], [1, 1, 1]);
        },
    ];
}
