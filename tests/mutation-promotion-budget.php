<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, Scheduler};
use Componenta\Scheduler\Internal\PendingIndex;

/** @return array<string, \Closure(): void> */
function promotionBudgetCases(): array
{
    return [
        'bounded promotion does not expose a partial rotation order' => static function (): void {
            $index = new PendingIndex();
            // Deadline order and insertion order deliberately disagree.
            foreach (['a' => 9, 'b' => 3, 'c' => 6, 'd' => 0, 'e' => 20, 'f' => 4] as $id => $deadline) {
                $index->append($id, $deadline);
            }
            same(iterator_to_array($index->eligible(10, 2), false), []);
            // The observation is monotonic even if no acquisition was made.
            // Updates/removals between incomplete polls must invalidate both
            // already promoted and not-yet-promoted entries correctly.
            $index->update('b', 15);
            $index->update('c', 0);
            $index->remove('a');
            $index->append('g', 10);
            same(iterator_to_array($index->eligible(5, 1), false), ['c', 'd', 'f', 'g']);
            same(iterator_to_array($index->eligible(15, 1), false), ['b', 'c', 'd', 'f', 'g']);
            same(iterator_to_array($index->eligible(20, 1), false), ['b', 'c', 'd', 'e', 'f', 'g']);
        },
        'promotion budget is exact and does not change order after simultaneous expiry' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, maxPromotionsPerClaim: 2);
            $scheduler = new Scheduler($store, $clock);
            foreach (['a', 'b', 'c', 'd', 'e', 'fresh'] as $name) {
                same($scheduler->register(task($name, new OnceSchedule(at(10))), at(0)), true);
            }
            same($scheduler->tick()->staged, 6);
            $old = [];
            foreach (['a' => 8, 'b' => 3, 'c' => 6, 'd' => 3, 'e' => 20] as $name => $duration) {
                $delivery = $store->claim($duration) ?? throw new \RuntimeException('Expected initial claim.');
                same($delivery->occurrence->taskId, $name);
                $old[$name] = $delivery;
            }
            $clock->time = at(18);
            // 4 due waiting records: first poll promotes exactly two, but
            // returns no partial ready prefix (fresh must not jump the queue).
            same($store->claim(5), null);
            same($store->pendingCount, 6);
            same($store->failedCount, 0);
            same($store->acknowledge($old['a']), false);
            same($store->renew($old['b'], 5), null);
            same($store->release($old['c']), false);
            $clock->time = at(12); // Cannot revive already observed expiry.
            // Release of a still-live acquisition during deferred promotion.
            same($store->release($old['e']), true);
            // Exactly two more promotions are enough; no extra idle poll.
            foreach (['fresh', 'a', 'b', 'c', 'd', 'e'] as $name) {
                $delivery = $store->claim(5) ?? throw new \RuntimeException('Unexpected maintenance-only poll.');
                same($delivery->occurrence->taskId, $name);
                same($delivery->attempt, $name === 'fresh' ? 1 : 2);
                same(ts($delivery->leaseUntil), 23);
                same($store->acknowledge($delivery), true);
            }
            same($store->pendingCount, 0);
            same($store->claim(5), null);
        },
        'promotion and quarantine budgets compose without premature failure or lost work' => static function (): void {
            $clock = new TestClock(at(10));
            foreach ([0, -1] as $invalid) {
                throws(\InvalidArgumentException::class, static fn () => new MemoryStore($clock, maxPromotionsPerClaim: $invalid));
            }
            $store = new MemoryStore($clock, maxDeliveryAttempts: 1, maxQuarantinesPerClaim: 2, maxPromotionsPerClaim: 2);
            $scheduler = new Scheduler($store, $clock);
            $old = [];
            foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
                same($scheduler->register(task($name, new OnceSchedule(at(10))), at(0)), true);
            }
            same($scheduler->tick()->staged, 5);
            for ($i = 0; $i < 5; ++$i) {
                $old[] = $store->claim(5) ?? throw new \RuntimeException('Expected initial claim.');
            }
            same($scheduler->register(task('fresh', new OnceSchedule(at(10))), at(0)), true);
            same($scheduler->tick()->staged, 1);
            same($store->claim(5)?->occurrence->taskId, 'fresh');
            $clock->time = at(15);
            // Six expired records, three polls needed to establish the order.
            foreach ([0, 0, 2, 4, 6] as $failed) {
                same($store->claim(5), null);
                same($store->failedCount, $failed);
                same($store->pendingCount, 6 - $failed);
                same(count($store->failures()), $failed);
            }
            foreach ($old as $delivery) {
                same($store->failure($delivery->occurrence->id)?->occurrence->id, $delivery->occurrence->id);
                same($store->acknowledge($delivery), false);
            }
            $failure = $store->failure($old[0]->occurrence->id) ?? throw new \RuntimeException('Missing failure.');
            same($store->redrive($failure), true);
            $new = $store->claim(5) ?? throw new \RuntimeException('Missing redrive.');
            same($new->occurrence->id, $failure->occurrence->id);
            same($new->attempt, 1);
            same($store->acknowledge($new), true);
            same($store->pendingCount, 0);
            same($store->failedCount, 5);
        },
        'bounded readiness agrees with an independent map over mixed index operations' => static function (): void {
            $index = new PendingIndex();
            $model = [];
            $now = $observed = 0;
            mt_srand(831663);
            for ($i = 0; $i < 5000; ++$i) {
                $id = 'id:' . mt_rand(0, 63);
                $now = max(0, $now + mt_rand(-3, 5));
                $deadline = $now + mt_rand(0, 30);
                switch (mt_rand(0, 3)) {
                    case 0:
                        unset($model[$id]);
                        $model[$id] = $deadline;
                        $index->append($id, $deadline);
                        break;
                    case 1:
                        if (isset($model[$id])) {
                            $model[$id] = $deadline;
                            $index->update($id, $deadline);
                        }
                        break;
                    case 2:
                        unset($model[$id]);
                        $index->remove($id);
                        break;
                    default:
                        $observed = max($observed, $now);
                        $expected = array_keys(array_filter($model, static fn (int $time): bool => $time <= $observed));
                        $budget = mt_rand(1, 4);
                        $actual = iterator_to_array($index->eligible($now, $budget), false);
                        if ($actual !== []) { same($actual, $expected); }
                        // At a fixed observation, promotion can only reduce
                        // the finite unpromoted set. No permanent starvation.
                        if ($i % 7 === 0) {
                            for ($j = 0; $j <= count($expected) && $actual !== $expected; ++$j) {
                                $actual = iterator_to_array($index->eligible($now, $budget), false);
                            }
                            same($actual, $expected);
                        }
                        break;
                }
            }
        },
    ];
}
