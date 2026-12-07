<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, OutboxPublisher, PublishResult, Scheduler};

/** @return array<string, \Closure(): void> */
function quarantineBudgetCases(): array
{
    return [
        'quarantine budget bounds maintenance and preserves the remaining rotation order' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, outboxCapacity: 6, maxDeliveryAttempts: 1, maxQuarantinesPerClaim: 2);
            $scheduler = new Scheduler($store, $clock);
            $ids = [];
            foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
                same($scheduler->register(task($name, new OnceSchedule(at(10))), at(0)), true);
            }
            same($scheduler->tick()->staged, 5);
            foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
                $delivery = $store->claim(5);
                same($delivery?->occurrence->taskId, $name);
                $ids[] = $delivery->occurrence->id;
                same($store->release($delivery), true);
            }
            same($scheduler->register(task('fresh', new OnceSchedule(at(10))), at(0)), true);
            same($scheduler->tick()->staged, 1);
            $collector = new Collector();
            $publisher = new OutboxPublisher($store, $collector, 5);
            same($store->failures(), []);
            for ($batch = 1; $batch <= 2; ++$batch) {
                same($publisher->publishOne(), PublishResult::Idle);
                same($collector->items, []);
                same($store->failedCount, $batch * 2);
                same($store->pendingCount, 6 - $batch * 2);
                foreach ($ids as $i => $id) {
                    same($store->failure($id) !== null, $i < $batch * 2);
                }
                same(count($store->failures()), $batch * 2);
            }
            same($publisher->publishOne(), PublishResult::Published);
            same(count($collector->items), 1);
            same($collector->items[0]->taskId, 'fresh');
            same($store->pendingCount, 0);
            same($store->failedCount, 5);
            same($publisher->publishOne(), PublishResult::Idle);
            $old = $store->failure($ids[0]);
            same($store->redrive($old), true);
            $again = $store->claim(5);
            same($again?->occurrence->id, $ids[0]);
            same($again->attempt, 1);
            same($store->release($again), true);
            same($store->claim(5), null);
            same($store->failedCount, 5);
            same($store->discard($old), false);
            same($store->redrive($old), false);
        },
        'exact maintenance budget still permits a fresh acquisition and rolls back on deadline error' => static function (): void {
            $clock = new TestClock(at(253402300790));
            $store = new MemoryStore($clock, maxDeliveryAttempts: 1, maxQuarantinesPerClaim: 2);
            $scheduler = new Scheduler($store, $clock);
            foreach (['a', 'b'] as $name) {
                same($scheduler->register(task($name, new OnceSchedule($clock->time)), at(0)), true);
            }
            same($scheduler->tick()->staged, 2);
            $a = $store->claim(1);
            $b = $store->claim(1);
            same($store->release($a), true);
            same($store->release($b), true);
            same($scheduler->register(task('fresh', new OnceSchedule($clock->time)), at(0)), true);
            same($scheduler->tick()->staged, 1);
            throws(\InvalidArgumentException::class, static fn () => $store->claim(10));
            same($store->failedCount, 0);
            same($store->pendingCount, 3);
            same($store->failure($a->occurrence->id), null);
            same($store->failure($b->occurrence->id), null);
            $fresh = $store->claim(1);
            same($fresh?->occurrence->taskId, 'fresh');
            same($fresh->attempt, 1);
            same($store->failedCount, 2);
            same($store->pendingCount, 1);
            same($store->acknowledge($fresh), true);
        },
        'quarantine policy is optional and cannot accelerate expiry or delayed release' => static function (): void {
            $clock = new TestClock(at(10));
            foreach ([0, -1] as $limit) {
                throws(\InvalidArgumentException::class, static fn () => new MemoryStore($clock, maxQuarantinesPerClaim: $limit));
            }
            foreach ([null, 1] as $limit) {
                $clock->time = at(10);
                $store = new MemoryStore($clock, maxDeliveryAttempts: 1, maxQuarantinesPerClaim: $limit);
                $scheduler = new Scheduler($store, $clock);
                foreach (['a', 'b', 'c'] as $name) {
                    same($scheduler->register(task($name, new OnceSchedule(at(10))), at(0)), true);
                }
                same($scheduler->tick()->staged, 3);
                $a = $store->claim(5);
                $b = $store->claim(5);
                $c = $store->claim(5);
                same($store->release($a, 2), true);
                same($store->release($b, 2), true);
                same($store->claim(5), null);
                same($store->failedCount, 0);
                $clock->time = at('1970-01-01T00:00:11.999999Z');
                same($store->claim(5), null);
                same($store->failedCount, 0);
                $clock->time = at(12);
                same($store->claim(5), null);
                same($store->failedCount, $limit ?? 2);
                same($store->failure($a->occurrence->id)?->failedAt->format('U.u'), '12.000000');
                same($store->failure($c->occurrence->id), null);
                same($store->acknowledge($c), true);
                same($store->claim(5), null);
                same($store->failedCount, 2);
                same($store->pendingCount, 0);
            }
            $store = new MemoryStore($clock, maxQuarantinesPerClaim: 1);
            $scheduler = new Scheduler($store, $clock);
            same($scheduler->register(task('unbounded', new OnceSchedule(at(10))), at(0)), true);
            same($scheduler->tick()->staged, 1);
            $first = $store->claim(5);
            same($store->release($first), true);
            same($store->claim(5)?->attempt, 2);
            same($store->failedCount, 0);
        },
    ];
}
