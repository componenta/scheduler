<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CommitResult, IntervalSchedule, MemoryStore, OnceSchedule, Planner, ReplacementResult, RetirementResult, ScheduleState, Scheduler};
use Componenta\Scheduler\Internal\IndexedMinHeap;

/** @return array<string, \Closure(): void> */
function indexCases(): array
{
    return [
        'indexed heap matches independent ordered map over 12000 mutations and reads' => static function (): void {
            $heap = new IndexedMinHeap();
            $model = [];
            mt_srand(815930);
            for ($i = 0; $i < 12000; ++$i) {
                $key = 'k:' . mt_rand(0, 199);
                if (mt_rand(0, 3) === 0) {
                    $heap->remove($key);
                    unset($model[$key]);
                } else {
                    $value = mt_rand(-30, 30);
                    $heap->set($key, $value);
                    $model[$key] = $value;
                }
                $max = mt_rand(-35, 35);
                $expected = array_keys(array_filter($model, static fn (int $p): bool => $p <= $max));
                usort($expected, static fn (string $a, string $b): int => ($model[$a] <=> $model[$b]) ?: strcmp($a, $b));
                same($heap->firstAtOrBefore($max), $expected[0] ?? null);
                if ($i % 7 === 0) {
                    same(iterator_to_array($heap->keysAtOrBefore($max), false), $expected);
                    $limit = mt_rand(1, 200);
                    same($heap->prefix($max, $limit), array_slice($expected, 0, $limit));
                    // A partial traversal must not remove any entries.
                    foreach ($heap->keysAtOrBefore($max) as $first) { same($first, $expected[0]); break; }
                    same($heap->firstAtOrBefore($max), $expected[0] ?? null);
                }
            }
            foreach (array_keys($model) as $key) { $heap->remove($key); }
            same($heap->firstAtOrBefore(PHP_INT_MAX), null);
            same(iterator_to_array($heap->keysAtOrBefore(PHP_INT_MAX), false), []);
        },
        'due index matches independently sorted snapshots across mixed lifecycle and planning' => static function (): void {
            $clock = new TestClock(at(0));
            $store = new MemoryStore($clock, outboxCapacity: 20000, scheduleCapacity: 10000);
            $scheduler = new Scheduler($store, $clock);
            $ids = [];
            $sequence = 0;
            mt_srand(815931);
            for ($i = 0; $i < 6000; ++$i) {
                $now = mt_rand(0, 1000);
                $clock->time = at($now);
                $operation = mt_rand(0, 5);
                $id = $ids === [] ? null : $ids[mt_rand(0, count($ids) - 1)];
                if ($operation === 0 || $id === null) {
                    $new = 'task:' . (++$sequence);
                    $schedule = $i % 2 === 0 ? new OnceSchedule(at(mt_rand(0, 1200))) : new IntervalSchedule(at(mt_rand(0, 100)), mt_rand(1, 150));
                    same($scheduler->register(task($new, $schedule), at(mt_rand(0, 100))), true);
                    $ids[] = $new;
                } elseif ($operation === 1) {
                    $scheduler->pause($id);
                } elseif ($operation === 2) {
                    $scheduler->resume($id);
                } elseif ($operation === 3) {
                    if ($scheduler->retire($id) === RetirementResult::Retired) {
                        $ids = array_values(array_filter($ids, static fn (string $v): bool => $v !== $id));
                    }
                } elseif ($operation === 4) {
                    $new = 'task:' . (++$sequence);
                    if ($scheduler->replace($id, task($new, new OnceSchedule(at(mt_rand(0, 1200)))), at(0)) === ReplacementResult::Replaced) {
                        $ids = array_values(array_filter($ids, static fn (string $v): bool => $v !== $id));
                        $ids[] = $new;
                    }
                } else {
                    $scheduler->tick(mt_rand(1, 20), mt_rand(1, 5));
                }
                $query = at(mt_rand(0, 1200));
                $limit = mt_rand(1, 50);
                $expected = [];
                foreach ($ids as $candidate) {
                    $s = $store->state($candidate);
                    if ($s !== null && !$s->paused && $s->nextRun !== null && $s->nextRun <= $query) { $expected[] = $s; }
                }
                usort($expected, static fn (ScheduleState $a, ScheduleState $b): int => ($a->nextRun <=> $b->nextRun) ?: strcmp($a->task->id, $b->task->id));
                same($store->due($query, $limit), array_slice($expected, 0, $limit));
                same($store->scheduleCount, count($ids));
            }
        },
        'due lookup retains exact binary tie ordering and immutable snapshot identity at scale' => static function (): void {
            $clock = new TestClock(at(100));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            for ($i = 1999; $i >= 0; --$i) {
                $id = (string) $i;
                $scheduler->register(task($id, new OnceSchedule(at(100))), at(0));
            }
            $ids = array_map(strval(...), range(0, 1999));
            sort($ids, SORT_STRING);
            foreach ([1, 3, 100, 1000] as $limit) {
                $snapshots = $store->due(at(100), $limit);
                same(array_map(static fn (ScheduleState $state): string => $state->task->id, $snapshots), array_slice($ids, 0, $limit));
                foreach ($snapshots as $state) { same($state, $store->state($state->task->id)); }
            }
            same($store->due(at(99), 1000), []);
            $old = $store->state('0');
            $plan = (new Planner())->plan($old, at(100), 1);
            $scheduler->pause('0');
            same($store->commit($plan), CommitResult::Conflict);
            same($store->due(at(100), 1)[0]->task->id, '1');
            $scheduler->resume('0');
            same($store->due(at(100), 1)[0]->task->id, '0');
            $scheduler->tick(1, 1);
            same($store->due(at(100), 1)[0]->task->id, '1');
        },
        'capacity and lifecycle rejections leave the due index unchanged' => static function (): void {
            $clock = new TestClock(at(100));
            $store = new MemoryStore($clock, outboxCapacity: 1, scheduleCapacity: 2, retiredCapacity: 1);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('a', new IntervalSchedule(at(1), 1)), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(2))), at(0));
            $before = $store->due(at(100), 2);
            same($scheduler->tick(1, 2)->capacityBlocked, 1);
            same($store->due(at(100), 2), $before);
            same($scheduler->replace('a', task('b', new OnceSchedule(at(0))), at(0)), ReplacementResult::DuplicateId);
            same($store->due(at(100), 2), $before);
            same($scheduler->retire('b'), RetirementResult::Retired);
            same($scheduler->replace('a', task('c', new OnceSchedule(at(0))), at(0)), ReplacementResult::Capacity);
            same($store->due(at(100), 2), [$before[0]]);
        },
    ];
}
