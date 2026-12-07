<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, OutboxPollStatus, Planner, PlanningLimits, RetirementResult, Scheduler};
use Componenta\Scheduler\Exception\CapacityException;
use InvalidArgumentException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function storeDiagnosticsCases(): array
{
    return [
        'diagnostics report exact shared capacity through quarantine redrive settlement and retirement' => static function (): void {
            $clock = new TestClock(at(10));
            $limits = new PlanningLimits(3, 4);
            $store = new MemoryStore($clock, outboxCapacity: 2, scheduleCapacity: 2, retiredCapacity: 1, maxDeliveryAttempts: 1, planningLimits: $limits);
            $scheduler = new Scheduler($store, $clock, new Planner($limits));
            $initial = $store->diagnostics;
            same([$initial->scheduleCapacity, $initial->retiredCapacity, $initial->outboxCapacity, $initial->maxSchedulesPerTick, $initial->maxRunsPerTask], [2, 1, 2, 3, 4]);
            same([$initial->scheduleCount, $initial->retiredCount, $initial->pendingCount, $initial->failedCount], [0, 0, 0, 0]);
            same([$initial->scheduleFree, $initial->retiredFree, $initial->outboxFree], [2, 1, 2]);
            foreach (['a', 'b'] as $name) {
                $scheduler->register(task($name, new OnceSchedule(at(10))), at(0));
            }
            throws(CapacityException::class, static fn () => $scheduler->register(task('c', new OnceSchedule(at(10))), at(0)));
            same($scheduler->tick(3, 4)->staged, 2);
            $full = $store->diagnostics;
            same([$full->scheduleFree, $full->retiredFree, $full->outboxFree, $full->pendingCount, $full->failedCount], [0, 1, 0, 2, 0]);
            $a = $store->claim(5) ?? throw new RuntimeException('Missing occurrence.');
            $b = $store->claim(5) ?? throw new RuntimeException('Missing occurrence.');
            same($store->release($a), true);
            same($store->release($b), true);
            same($store->poll(5), OutboxPollStatus::MaintenancePerformed);
            $quarantine = $store->diagnostics;
            same([$quarantine->pendingCount, $quarantine->failedCount, $quarantine->outboxFree], [0, 2, 0]);
            same($scheduler->retire('a'), RetirementResult::Retired);
            same($scheduler->retire('b'), RetirementResult::Capacity);
            $retired = $store->diagnostics;
            same([$retired->scheduleCount, $retired->retiredCount, $retired->scheduleFree, $retired->retiredFree], [1, 1, 1, 0]);
            $failure = $store->failure($a->occurrence->id) ?? throw new RuntimeException('Missing failure.');
            same($store->redrive($failure), true);
            $redriven = $store->diagnostics;
            same([$redriven->pendingCount, $redriven->failedCount, $redriven->outboxFree], [1, 1, 0]);
            $delivery = $store->claim(5) ?? throw new RuntimeException('Missing redrive.');
            same($delivery->occurrence->id, $a->occurrence->id);
            same($store->acknowledge($delivery), true);
            same($store->diagnostics->outboxFree, 1);
            $failure = $store->failure($b->occurrence->id) ?? throw new RuntimeException('Missing failure.');
            same($store->discard($failure), true);
            same($store->diagnostics->outboxFree, 2);
            // Earlier snapshots remain immutable and independent of later writes.
            same([$initial->scheduleFree, $full->pendingCount, $full->failedCount, $quarantine->failedCount], [2, 2, 0, 2]);
        },
        'diagnostics expose fractional clock rollback without sampling or restoring expired ownership' => static function (): void {
            foreach ([null, 1] as $promotionBudget) {
                $clock = new TestClock(at('1970-01-01T00:00:10.125000Z'));
                $store = new MemoryStore($clock, maxPromotionsPerClaim: $promotionBudget);
                $scheduler = new Scheduler($store, $clock);
                $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
                same($scheduler->tick()->staged, 1);
                $unobserved = $store->diagnostics;
                same([$unobserved->leaseClockSample, $unobserved->leaseClockHighWatermark, $unobserved->leaseClockLagMicroseconds], [null, null, null]);
                $first = $store->claim(5) ?? throw new RuntimeException('Missing initial acquisition.');
                $clock->time = at('1970-01-01T00:01:40.250000Z');
                $beforePoll = $store->diagnostics;
                same([$beforePoll->leaseClockSample?->format('U.u'), $beforePoll->leaseClockHighWatermark?->format('U.u'), $beforePoll->leaseClockLagMicroseconds], ['10.125000', '10.125000', 0]);
                $second = $store->claim(5) ?? throw new RuntimeException('Missing redelivery after expiry.');
                same($second->attempt, 2);
                $clock->time = at('1970-01-01T00:00:12.125000Z');
                $renewed = $store->renew($second, 10) ?? throw new RuntimeException('Current owner was lost.');
                same($renewed->leaseUntil->format('U.u'), '110.250000');
                same($store->acknowledge($first), false);
                $rollback = $store->diagnostics;
                same([$rollback->leaseClockSample?->format('U.u'), $rollback->leaseClockHighWatermark?->format('U.u'), $rollback->leaseClockLagMicroseconds], ['12.125000', '100.250000', 88125000]);
                $clock->time = at(-1);
                throws(InvalidArgumentException::class, static fn () => $store->claim(5));
                $invalid = $store->diagnostics;
                same([$invalid->leaseClockSample?->format('U.u'), $invalid->leaseClockHighWatermark?->format('U.u'), $invalid->leaseClockLagMicroseconds], ['12.125000', '100.250000', 88125000]);
                $clock->time = at('1970-01-01T00:01:40.250000Z');
                same($store->acknowledge($second), true);
                $recovered = $store->diagnostics;
                same([$recovered->leaseClockSample?->format('U.u'), $recovered->leaseClockHighWatermark?->format('U.u'), $recovered->leaseClockLagMicroseconds], ['100.250000', '100.250000', 0]);
                same($rollback->leaseClockLagMicroseconds, 88125000);
            }
        },
        'diagnostics distinguish unlimited capacities and the first valid epoch-zero clock sample' => static function (): void {
            $clock = new TestClock(at(0));
            $store = new MemoryStore($clock, outboxCapacity: null, scheduleCapacity: null, retiredCapacity: null, planningLimits: PlanningLimits::unlimited());
            $initial = $store->diagnostics;
            same([$initial->scheduleCapacity, $initial->retiredCapacity, $initial->outboxCapacity, $initial->maxSchedulesPerTick, $initial->maxRunsPerTask], [null, null, null, null, null]);
            same([$initial->scheduleFree, $initial->retiredFree, $initial->outboxFree], [null, null, null]);
            same($initial->leaseClockSample, null);
            throws(InvalidArgumentException::class, static fn () => $store->claim(0));
            same($store->diagnostics->leaseClockSample, null);
            same($store->poll(1), OutboxPollStatus::Idle);
            $sampled = $store->diagnostics;
            same([$sampled->leaseClockSample?->format('U.u'), $sampled->leaseClockHighWatermark?->format('U.u'), $sampled->leaseClockLagMicroseconds], ['0.000000', '0.000000', 0]);
            same([$sampled->scheduleFree, $sampled->retiredFree, $sampled->outboxFree], [null, null, null]);
        },
    ];
}
