<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CommitResult, IntervalSchedule, MemoryStore, OnceSchedule, Planner, PlanningLimits, RegistrationStatus, RetirementResult, SchedulePlan, Scheduler};
use InvalidArgumentException;

/** @return array<string, \Closure(): void> */
function planningLimitCases(): array
{
    return [
        'planning limits expose the defaults on the policy and accept each upper endpoint' => static function (): void {
            $limits = (new Planner())->limits;
            same([PlanningLimits::DEFAULT_MAX_SCHEDULES, PlanningLimits::DEFAULT_MAX_RUNS], [1000, 1000]);
            same($limits->maxSchedulesPerTick, PlanningLimits::DEFAULT_MAX_SCHEDULES);
            same($limits->maxRunsPerTask, PlanningLimits::DEFAULT_MAX_RUNS);
            same($limits->acceptsScheduleLimit(1000), true);
            same($limits->acceptsScheduleLimit(1001), false);
            same($limits->acceptsRunLimit(1000), true);
            same($limits->acceptsRunLimit(1001), false);
        },
        'custom planning caps permit larger explicit batches without weakening default validation' => static function (): void {
            foreach ([0, -1] as $bad) {
                throws(InvalidArgumentException::class, static fn () => new PlanningLimits(maxSchedulesPerTick: $bad));
                throws(InvalidArgumentException::class, static fn () => new PlanningLimits(maxRunsPerTask: $bad));
            }
            $limits = new PlanningLimits(maxSchedulesPerTick: 1002, maxRunsPerTask: 1200);
            $clock = new TestClock(at(1200));
            $store = new MemoryStore($clock, planningLimits: $limits);
            $scheduler = new Scheduler($store, $clock, new Planner($limits));
            $scheduler->register(task('large', new IntervalSchedule(at(0), 1)), at(0));
            $before = $store->state('large');
            throws(InvalidArgumentException::class, static fn () => $scheduler->tick(1003, 1200));
            throws(InvalidArgumentException::class, static fn () => $scheduler->tick(1002, 1201));
            throws(InvalidArgumentException::class, static fn () => (new Planner())->plan($before, at(1200), 1200));
            same($store->state('large'), $before);
            $report = $scheduler->tick(1002, 1200);
            same([$report->examined, $report->advanced, $report->staged], [1, 1, 1200]);
            same(ts($store->state('large')?->nextRun), 1200);
            $seen = [];
            while (($delivery = $store->claim(10)) !== null) {
                $seen[] = ts($delivery->occurrence->scheduledAt);
                same($store->acknowledge($delivery), true);
            }
            same($seen, range(0, 1199));
            same($scheduler->tick(1002, 1200)->staged, 1);
        },
        'storage batch caps are independent and reject oversized plans atomically' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, planningLimits: new PlanningLimits(2, 3));
            $scheduler = new Scheduler($store, $clock, new Planner(PlanningLimits::unlimited()));
            $scheduler->register(task('a', new IntervalSchedule(at(0), 1)), at(0));
            $snapshot = $store->state('a');
            throws(InvalidArgumentException::class, static fn () => $scheduler->tick(3, 3));
            same($store->state('a'), $snapshot);
            $report = $scheduler->tick(2, 4);
            same([$report->capacityBlocked, $report->staged], [1, 0]);
            same($store->state('a'), $snapshot);
            same($store->pendingCount, 0);
            same($scheduler->tick(2, 3)->staged, 3);
            same(ts($store->state('a')?->nextRun), 3);
        },
        'unlimited store capacities and batch caps allow more than ten thousand retained records' => static function (): void {
            $limits = PlanningLimits::unlimited();
            same([$limits->maxSchedulesPerTick, $limits->maxRunsPerTask], [null, null]);
            $clock = new TestClock(at(10000));
            $store = new MemoryStore($clock, outboxCapacity: null, scheduleCapacity: null, retiredCapacity: null, planningLimits: $limits);
            $scheduler = new Scheduler($store, $clock, new Planner($limits));
            $once = new OnceSchedule(at(10000));
            for ($i = 0; $i <= 10000; ++$i) {
                same($scheduler->register(task('r'.$i, $once), at(0)), true);
            }
            same($store->scheduleCount, 10001);
            same(count($store->due(at(10000), 10001)), 10001);
            for ($i = 0; $i <= 10000; ++$i) {
                same($scheduler->retire('r'.$i), RetirementResult::Retired);
            }
            same($store->retiredCount, 10001);
            same($store->status('r0'), RegistrationStatus::Retired);
            same($scheduler->register(task('r0', $once), at(0)), false);
            $scheduler->register(task('backlog', new IntervalSchedule(at(0), 1)), at(0));
            same($scheduler->tick(10001, 10001)->staged, 10001);
            same($store->pendingCount, 10001);
            same(ts($store->state('backlog')?->nextRun), 10001);
            $count = 0;
            while (($delivery = $store->claim(10)) !== null) {
                same(ts($delivery->occurrence->scheduledAt), $count++);
                same($store->acknowledge($delivery), true);
            }
            same($count, 10001);
            same($store->pendingCount, 0);
        },
    ];
}
