<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CallbackDispatcher, Delivery, FixedPublicationRetryPolicy, MemoryStore, Occurrence, OnceSchedule, OutboxPollStatus, OutboxPublisher, PublishPollResult, PublishResult, Scheduler};
use RuntimeException;

/** @return array<string, \Closure(): void> */
function detailedPollCases(): array
{
    return [
        'detailed publisher continues through bounded maintenance to a fresh occurrence' => static function (): void {
            foreach ([null, 1] as $promotionBudget) {
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock, maxDeliveryAttempts: 1, maxQuarantinesPerClaim: 1, maxPromotionsPerClaim: $promotionBudget);
                $scheduler = new Scheduler($store, $clock);
                $collector = new Collector();
                $publisher = new OutboxPublisher($store, $collector, 5);
                same($publisher->pollOne(), PublishPollResult::Idle);
                foreach (['a', 'b', 'c'] as $name) {
                    $scheduler->register(task($name, new OnceSchedule(at(10))), at(0));
                }
                same($scheduler->tick()->staged, 3);
                foreach (['a', 'b', 'c'] as $name) {
                    $delivery = $store->poll(5);
                    same($delivery instanceof Delivery, true);
                    same($delivery->occurrence->taskId, $name);
                }
                same($publisher->pollOne(), PublishPollResult::Idle);
                same($store->pendingCount, 3);
                $clock->time = at(15);
                $scheduler->register(task('fresh', new OnceSchedule(at(15))), at(0));
                same($scheduler->tick()->staged, 1);
                foreach ([1, 2] as $failed) {
                    same($publisher->pollOne(), PublishPollResult::MaintenancePerformed);
                    same([$store->failedCount, $store->pendingCount, $collector->items], [$failed, 4 - $failed, []]);
                }
                same($publisher->pollOne(), PublishPollResult::Published);
                same([$store->failedCount, $store->pendingCount, count($collector->items), $collector->items[0]->taskId], [3, 0, 1, 'fresh']);
                same($publisher->pollOne(), PublishPollResult::Idle);
            }
        },
        'direct polling distinguishes maintenance-only exhaustion and keeps legacy claim nullable' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, maxDeliveryAttempts: 1);
            $scheduler = new Scheduler($store, $clock);
            same($store->poll(5), OutboxPollStatus::Idle);
            foreach (['a', 'b'] as $name) {
                $scheduler->register(task($name, new OnceSchedule(at(10))), at(0));
                same($scheduler->tick()->staged, 1);
                $delivery = $store->poll(5);
                same($delivery instanceof Delivery, true);
                same($store->release($delivery, 2), true);
                same($store->poll(5), OutboxPollStatus::Idle);
                $clock->time = at(ts($clock->time) + 2);
                if ($name === 'a') {
                    same($store->poll(5), OutboxPollStatus::MaintenancePerformed);
                } else {
                    same($store->claim(5), null);
                }
                same($store->poll(5), OutboxPollStatus::Idle);
            }
            same([$store->failedCount, $store->pendingCount], [2, 0]);
        },
        'legacy outbox idle remains indeterminate and successful settlements remain published' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock);
            $legacy = new StoreFaultProbe($store);
            $scheduler = new Scheduler($legacy, $clock);
            $collector = new Collector();
            $publisher = new OutboxPublisher($legacy, $collector, 5);
            same($publisher->pollOne(), PublishPollResult::IndeterminateIdle);
            same($publisher->publishOne(), PublishResult::Idle);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $scheduler->tick();
            same($publisher->pollOne(), PublishPollResult::Published);
            same(count($collector->items), 1);
            same($publisher->pollOne(), PublishPollResult::IndeterminateIdle);
        },
        'detailed publication preserves lost lease and occurrence identity for both store capabilities' => static function (): void {
            foreach ([false, true] as $legacy) {
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock);
                $port = $legacy ? new StoreFaultProbe($store) : $store;
                $scheduler = new Scheduler($port, $clock);
                $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
                $scheduler->tick();
                $seen = [];
                $publisher = new OutboxPublisher($port, new CallbackDispatcher(static function (Occurrence $run) use (&$seen, $clock): void {
                    $seen[] = $run->id;
                    $clock->time = at(15);
                }), 5);
                same($publisher->pollOne(), PublishPollResult::LeaseLost);
                same($store->pendingCount, 1);
                $collector = new Collector();
                same((new OutboxPublisher($port, $collector, 5))->pollOne(), PublishPollResult::Published);
                same([$store->pendingCount, $collector->items[0]->id], [0, $seen[0]]);
            }
        },
        'detailed publication preserves dispatch exceptions and deferred retry' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $scheduler->tick();
            $collector = new Collector();
            $error = new RuntimeException('downstream acceptance uncertain');
            $collector->error = $error;
            $publisher = new OutboxPublisher($store, $collector, 5, new FixedPublicationRetryPolicy(2));
            same(throws(RuntimeException::class, $publisher->pollOne(...)), $error);
            same($publisher->pollOne(), PublishPollResult::Idle);
            $clock->time = at(12);
            $collector->error = null;
            same($publisher->pollOne(), PublishPollResult::Published);
            same(count($collector->items), 2);
            same($collector->items[0]->id, $collector->items[1]->id);
            same($store->pendingCount, 0);
        },
    ];
}
