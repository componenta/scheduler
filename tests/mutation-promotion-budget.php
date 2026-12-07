<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, Scheduler};
use Componenta\Scheduler\Internal\PendingIndex;

/** @return array<string, \Closure(): void> */
function promotionBudgetCases(): array
{
    return [
        'bounded promotion exposes only the provably ordered prefix' => static function (): void {
            $index = new PendingIndex(2);
            // Deadline order and insertion order deliberately disagree.
            foreach (['a' => 9, 'b' => 3, 'c' => 6, 'd' => 0, 'e' => 20, 'f' => 4] as $id => $deadline) {
                $index->append($id, $deadline);
            }
            same(iterator_to_array($index->eligible(10), false), ['a', 'b']);
            // The observation is monotonic even if no acquisition was made.
            // Updates/removals between incomplete polls must invalidate both
            // already promoted and not-yet-promoted entries correctly.
            $index->update('b', 15);
            $index->update('c', 0);
            $index->remove('a');
            $index->append('g', 10);
            same(iterator_to_array($index->eligible(5), false), ['c', 'd', 'f', 'g']);
            same(iterator_to_array($index->eligible(15), false), ['b', 'c', 'd', 'f', 'g']);
            same(iterator_to_array($index->eligible(20), false), ['b', 'c', 'd', 'e', 'f', 'g']);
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
            // Four waiting records become due. The ready fresh record is
            // already ahead of all of them in rotation order.
            $fresh = $store->claim(5);
            same($fresh?->occurrence->taskId, 'fresh');
            same($fresh->attempt, 1);
            same($store->acknowledge($fresh), true);
            same($store->pendingCount, 5);
            same($store->failedCount, 0);
            same($store->acknowledge($old['a']), false);
            same($store->renew($old['b'], 5), null);
            same($store->release($old['c']), false);
            $clock->time = at(12); // Cannot revive already observed expiry.
            // Release of a still-live acquisition during deferred promotion.
            same($store->release($old['e']), true);
            // Exactly two more promotions are enough; no extra idle poll.
            foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
                $delivery = $store->claim(5) ?? throw new \RuntimeException('Unexpected maintenance-only poll.');
                same($delivery->occurrence->taskId, $name);
                same($delivery->attempt, 2);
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
            // Six expired records: every poll can quarantine an exact prefix.
            foreach ([2, 4, 6] as $failed) {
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
            $budget = 3;
            $index = new PendingIndex($budget);
            $model = [];
            $ready = [];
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
                        if ($deadline <= $observed) { $ready[$id] = true; }
                        else { unset($ready[$id]); }
                        break;
                    case 1:
                        if (isset($model[$id])) {
                            $model[$id] = $deadline;
                            $index->update($id, $deadline);
                            if ($deadline <= $observed) { $ready[$id] = true; }
                            else { unset($ready[$id]); }
                        }
                        break;
                    case 2:
                        unset($model[$id], $ready[$id]);
                        $index->remove($id);
                        break;
                    default:
                        $observed = max($observed, $now);
                        $expected = array_keys(array_filter($model, static fn (int $time): bool => $time <= $observed));
                        $promoted = 0;
                        $prefix = [];
                        foreach ($expected as $candidate) {
                            if (!isset($ready[$candidate])) {
                                if ($promoted === $budget) { break; }
                                $ready[$candidate] = true;
                                ++$promoted;
                            }
                            $prefix[] = $candidate;
                        }
                        $actual = iterator_to_array($index->eligible($now), false);
                        same($actual, $prefix);
                        same($actual === [], $expected === []);
                        break;
                }
            }
        },
    ];
}
