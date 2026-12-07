<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, OutboxPollStatus, Scheduler, TickReport};
use InvalidArgumentException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function finalContractCases(): array
{
    return [
        'legacy tick report construction retains zero deferred and planning failures' => static function (): void {
            $observed = at(10);
            $report = new TickReport($observed, 3, 1, 2, 1, 1);
            same([$report->observedAt, $report->examined, $report->advanced, $report->staged, $report->conflicts, $report->capacityBlocked], [$observed, 3, 1, 2, 1, 1]);
            same([$report->planningFailures, $report->planningFailed, $report->deferred], [[], 0, 0]);
        },
        'valid clock observation survives a failed acquisition without partially quarantining work' => static function (): void {
            foreach ([null, 1] as $budget) {
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock, outboxCapacity: 2, maxDeliveryAttempts: 1, maxQuarantinesPerClaim: $budget, maxPromotionsPerClaim: $budget);
                $scheduler = new Scheduler($store, $clock);
                $scheduler->register(task('old', new OnceSchedule(at(10))), at(0));
                same($scheduler->tick()->staged, 1);
                $old = $store->claim(5) ?? throw new RuntimeException('Missing initial acquisition.');
                $scheduler->register(task('fresh', new OnceSchedule(at(10))), at(0));
                same($scheduler->tick()->staged, 1);
                // Release retains the exhausted entry at the head of the rotation.
                same($store->release($old), true);
                $clock->time = at('9999-12-31T23:59:58.125000Z');
                throws(InvalidArgumentException::class, static fn () => $store->poll(2));
                $observed = $store->diagnostics;
                same([$observed->leaseClockSample?->format('U.u'), $observed->leaseClockHighWatermark?->format('U.u'), $observed->leaseClockLagMicroseconds], ['253402300798.125000', '253402300798.125000', 0]);
                same([$observed->pendingCount, $observed->failedCount, $observed->outboxFree], [2, 0, 0]);
                same($store->failure($old->occurrence->id), null);
                // A failed deadline calculation must not undo the valid clock
                // observation. A rollback cannot allow an out-of-range lease.
                $clock->time = at(10);
                throws(InvalidArgumentException::class, static fn () => $store->claim(2));
                $rollback = $store->diagnostics;
                same([$rollback->leaseClockSample?->format('U.u'), $rollback->leaseClockHighWatermark?->format('U.u'), $rollback->leaseClockLagMicroseconds], ['10.000000', '253402300798.125000', 253402300788125000]);
                same([$rollback->pendingCount, $rollback->failedCount], [2, 0]);
                $fresh = $store->claim(1) ?? throw new RuntimeException('Missing fresh occurrence.');
                same([$fresh->occurrence->taskId, $fresh->attempt, $fresh->leaseUntil->format('U.u')], ['fresh', 1, '253402300799.125000']);
                same($store->failure($old->occurrence->id)?->failedAt->format('U.u'), '253402300798.125000');
                same($store->acknowledge($old), false);
                same($store->acknowledge($fresh), true);
                same($store->poll(1), OutboxPollStatus::Idle);
                same([$store->diagnostics->pendingCount, $store->diagnostics->failedCount, $store->diagnostics->outboxFree], [0, 1, 1]);
            }
        },
    ];
}
