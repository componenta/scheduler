<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, Scheduler};
use Componenta\Scheduler\Internal\{PendingIndex, WaitingOrderIndex, WaitingOrderNode};

/** @return array<string, \Closure(): void> */
function promotionProgressCases(): array
{
    return [
        'bounded promotion makes immediate progress in global rotation order' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, maxPromotionsPerClaim: 1);
            $scheduler = new Scheduler($store, $clock);
            foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
                same($scheduler->register(task($name, new OnceSchedule(at(0))), at(0)), true);
            }
            same($scheduler->tick()->staged, 5);
            // a has the latest due deadline, but the earliest rotation order.
            foreach (['a' => 9, 'b' => 2, 'c' => 1, 'd' => 20] as $name => $duration) {
                $delivery = $store->claim($duration) ?? throw new \RuntimeException('Expected an acquisition.');
                same($delivery->occurrence->taskId, $name);
            }
            $clock->time = at(19);
            foreach (['e', 'a', 'b', 'c'] as $name) {
                $delivery = $store->claim(5) ?? throw new \RuntimeException('Eligible work was blocked by incomplete promotion.');
                same($delivery->occurrence->taskId, $name);
                same($store->acknowledge($delivery), true);
            }
            same($store->claim(5), null);
            $clock->time = at(30);
            $delivery = $store->claim(5);
            same($delivery?->occurrence->taskId, 'd');
            same($store->acknowledge($delivery), true);
            same($store->pendingCount, 0);
        },
        'a finite promotion budget makes progress despite additional expiries on every poll' => static function (): void {
            $clock = new TestClock(at(0));
            $store = new MemoryStore($clock, maxPromotionsPerClaim: 1);
            $scheduler = new Scheduler($store, $clock);
            for ($i = 0; $i < 25; ++$i) {
                same($scheduler->register(task(sprintf('job:%02d', $i), new OnceSchedule(at(0))), at(0)), true);
            }
            same($scheduler->tick()->staged, 25);
            for ($i = 0; $i < 25; ++$i) {
                $delivery = $store->claim(1 + intdiv($i, 2));
                same($delivery?->occurrence->taskId, sprintf('job:%02d', $i));
            }
            for ($i = 0; $i < 25; ++$i) {
                $clock->time = at($i + 1);
                $delivery = $store->claim(100) ?? throw new \RuntimeException('Expired work failed to make progress.');
                same($delivery->occurrence->taskId, sprintf('job:%02d', $i));
                same($delivery->attempt, 2);
                same($store->acknowledge($delivery), true);
            }
            same($store->pendingCount, 0);
        },
        'bounded waiting order rebases both ready and waiting entries' => static function (): void {
            $index = new PendingIndex(1);
            $index->append('a', 100);
            $index->append('b', 0);
            $index->append('c', 10);
            $index->append('d', 30);
            $index->append('a', 5);
            same(iterator_to_array($index->eligible(10), false), ['b', 'c']);
            // Make the internal ordinal boundary reachable without changing
            // the ordering or eligibility of any authoritative entry.
            (new \ReflectionProperty(PendingIndex::class, 'lastOrder'))->setValue($index, PHP_INT_MAX);
            $index->append('e', 10);
            same(iterator_to_array($index->eligible(10), false), ['b', 'c', 'a', 'e']);
            same(iterator_to_array($index->eligible(30), false), ['b', 'c', 'd', 'a', 'e']);
            $index->update('d', 40);
            same(iterator_to_array($index->eligible(30), false), ['b', 'c', 'a', 'e']);
            $index->remove('a');
            same(iterator_to_array($index->eligible(40), false), ['b', 'c', 'd', 'e']);
        },
        'waiting order AVL retains balance and subtree eligibility across 20000 operations' => static function (): void {
            $index = new WaitingOrderIndex();
            $model = [];
            $root = new \ReflectionProperty(WaitingOrderIndex::class, 'root');
            // Check the structural invariant that provides the logarithmic
            // bound, independently of the rotations used to maintain it.
            $verify = static function (?WaitingOrderNode $node, int $low, ?int $high) use (&$verify): array {
                if ($node === null) { return [0, PHP_INT_MAX, 0]; }
                if ($node->order <= $low || ($high !== null && $node->order >= $high)) {
                    throw new \RuntimeException('Waiting order tree is not a strict search tree.');
                }
                [$lh, $lm, $lc] = $verify($node->left, $low, $node->order);
                [$rh, $rm, $rc] = $verify($node->right, $node->order, $high);
                same(abs($lh - $rh) <= 1, true);
                $height = max($lh, $rh) + 1;
                $minimum = min($lm, $rm, $node->eligibleAt);
                same($node->height, $height);
                same($node->earliest, $minimum);
                return [$height, $minimum, $lc + $rc + 1];
            };
            mt_srand(812631);
            for ($i = 0; $i < 20000; ++$i) {
                $order = mt_rand(1, 200);
                if ($i % 71 === 0) { $order = PHP_INT_MAX; }
                if (mt_rand(0, 3) === 0) {
                    unset($model[$order]);
                    $index->remove($order);
                } else {
                    $time = $i % 53 === 0 ? PHP_INT_MAX : mt_rand(0, 500);
                    $id = 'id:' . $order . ':' . $i;
                    $model[$order] = [$id, $time];
                    $index->set($order, $id, $time);
                }
                same($index->deadline($order), $model[$order][1] ?? null);
                $now = $i % 73 === 0 ? PHP_INT_MAX : mt_rand(0, 500);
                $expected = null;
                foreach ($model as $key => [$id, $time]) {
                    if ($time <= $now && ($expected === null || $key < $expected[0])) {
                        $expected = [$key, $id];
                    }
                }
                same($index->firstEligible($now), $expected);
                if ($i % 31 === 0) {
                    [, , $count] = $verify($root->getValue($index), 0, null);
                    same($count, count($model));
                }
            }
            foreach (array_keys($model) as $order) { $index->remove($order); }
            same($index->firstEligible(PHP_INT_MAX), null);
            same($root->getValue($index), null);
        },
    ];
}
