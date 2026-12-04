<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, Scheduler};
use Componenta\Scheduler\Internal\PendingIndex;

/** @return array<string, \Closure(): void> */
function outboxIndexCases(): array
{
    return [
        'pending index retains rotation order across time promotion, renewal and sequence rebasing' => static function (): void {
            $index = new PendingIndex();
            $index->append('a', 100);
            $index->append('b', 80);
            $index->append('c', 0);
            same(iterator_to_array($index->eligible(0), false), ['c']);
            same(iterator_to_array($index->eligible(80), false), ['b', 'c']);
            $index->append('b', 120); // claim rotates b
            $index->update('a', 90); // deadline changes, position stays
            same(iterator_to_array($index->eligible(90), false), ['a', 'c']);
            $index->append('a', 130);
            $index->update('b', 100);
            $index->remove('c');
            $index->append('d', 0);
            same(iterator_to_array($index->eligible(110), false), ['b', 'd']);
            // Reach an otherwise impractical counter boundary without 2^63 inserts.
            (new \ReflectionProperty(PendingIndex::class, 'lastOrder'))->setValue($index, PHP_INT_MAX);
            $index->append('e', 110);
            same(iterator_to_array($index->eligible(110), false), ['b', 'd', 'e']);
            same(iterator_to_array($index->eligible(130), false), ['b', 'a', 'd', 'e']);
            $index->remove('a'); $index->remove('b'); $index->remove('d'); $index->remove('e');
            same(iterator_to_array($index->eligible(PHP_INT_MAX), false), []);
        },
        'outbox chooses rotation order rather than earliest deadline after simultaneous promotion' => static function (): void {
            [$clock, $store, $scheduler] = setup(100);
            foreach (['a', 'b', 'c', 'd'] as $id) { $scheduler->register(task($id, new OnceSchedule(at(0))), at(0)); }
            $scheduler->tick();
            $a = $store->claim(10); $b = $store->claim(5); $c = $store->claim(20);
            same([$a->occurrence->taskId, $b->occurrence->taskId, $c->occurrence->taskId], ['a', 'b', 'c']);
            $clock->time = at(101);
            same($store->release($a, 8), true); // a ready at 109, ahead of b at 105
            same($store->renew($b, 10)->leaseUntil->getTimestamp(), 111);
            same($store->release($b, 4), true); // b ready at 105; still behind a
            $d = $store->claim(50); same($d->occurrence->taskId, 'd');
            $clock->time = at(110);
            $againA = $store->claim(20); $againB = $store->claim(20);
            same([$againA->occurrence->taskId, $againB->occurrence->taskId], ['a', 'b']);
            same($store->acknowledge($a), false);
            same($store->acknowledge($againA), true);
            same($store->acknowledge($againB), true);
            $clock->time = at(120);
            same($store->claim(10)->occurrence->taskId, 'c');
            same($store->claim(10), null);
        },
        'outbox multi-occurrence model agrees over 9000 mixed delivery and recovery transitions' => static function (): void {
            $clock = new TestClock(at(100));
            $store = new MemoryStore($clock, maxDeliveryAttempts: 3);
            $scheduler = new Scheduler($store, $clock);
            $pending = []; $failed = []; $handles = []; $oldFailures = [];
            $now = $observed = 100;
            $sequence = 0;
            mt_srand(831062);
            for ($i = 0; $i < 9000; ++$i) {
                $now = max(0, $now + mt_rand(-3, 5));
                $clock->time = at($now);
                $op = mt_rand(0, 7);
                $duration = mt_rand(1, 25);
                if ($op === 0 || ($pending === [] && $failed === [])) {
                    $id = 'run:' . (++$sequence);
                    same($scheduler->register(task($id, new OnceSchedule(at(0))), at(0)), true);
                    same($scheduler->tick()->staged, 1);
                    $pending[$id] = ['attempt' => 0, 'available' => 0, 'until' => 0, 'token' => null, 'id' => null];
                } elseif ($op <= 2) {
                    $observed = max($observed, $now);
                    $selected = null;
                    $quarantine = [];
                    foreach ($pending as $id => $entry) {
                        if ($entry['available'] > $observed || $entry['until'] > $observed) { continue; }
                        if ($entry['attempt'] >= 3) { $quarantine[$id] = $entry; continue; }
                        $selected = $id; break;
                    }
                    $delivery = $store->claim($duration);
                    foreach ($quarantine as $id => $entry) {
                        $record = $store->failure($entry['id']);
                        same($record->occurrence->taskId, $id);
                        same($record->attempts, 3);
                        same(ts($record->failedAt), $observed);
                        $failed[$id] = $record; $oldFailures[] = $record;
                        unset($pending[$id]);
                    }
                    if ($selected === null) { same($delivery, null); }
                    else {
                        $entry = $pending[$selected];
                        same($delivery->occurrence->taskId, $selected);
                        same($delivery->attempt, ++$entry['attempt']);
                        same(ts($delivery->leaseUntil), $observed + $duration);
                        if ($entry['id'] !== null) { same($delivery->occurrence->id, $entry['id']); }
                        $entry['id'] = $delivery->occurrence->id;
                        $entry['token'] = $delivery->token;
                        $entry['until'] = $observed + $duration;
                        unset($pending[$selected]); $pending[$selected] = $entry;
                        $handles[] = $delivery;
                    }
                } elseif ($op <= 5 && $handles !== []) {
                    $observed = max($observed, $now);
                    // Bias toward recent acquisitions but keep testing old tokens.
                    $handle = $handles[mt_rand(mt_rand(0, 3) === 0 ? 0 : max(0, count($handles) - 30), count($handles) - 1)];
                    $id = $handle->occurrence->taskId;
                    $entry = $pending[$id] ?? null;
                    $owns = $entry !== null && $entry['token'] === $handle->token && $entry['until'] > $observed;
                    if ($op === 3) {
                        same($store->acknowledge($handle), $owns);
                        if ($owns) { unset($pending[$id]); }
                    } elseif ($op === 4) {
                        $delay = mt_rand(0, 35);
                        same($store->release($handle, $delay), $owns);
                        if ($owns) { $entry['available'] = $observed + $delay; $entry['until'] = 0; $pending[$id] = $entry; }
                    } else {
                        $renewal = $store->renew($handle, $duration);
                        if ($owns) {
                            $entry['until'] = max($entry['until'], $observed + $duration);
                            same(ts($renewal->leaseUntil), $entry['until']);
                            same($renewal->token, $entry['token']); same($renewal->attempt, $entry['attempt']);
                            $pending[$id] = $entry;
                        } else { same($renewal, null); }
                    }
                } elseif ($oldFailures !== []) {
                    $record = $oldFailures[mt_rand(mt_rand(0, 2) === 0 ? 0 : max(0, count($oldFailures) - 20), count($oldFailures) - 1)];
                    $id = $record->occurrence->taskId;
                    $matches = ($failed[$id] ?? null) === $record;
                    if ($op === 6) {
                        same($store->redrive($record), $matches);
                        if ($matches) {
                            unset($failed[$id]);
                            $pending[$id] = ['attempt' => 0, 'available' => 0, 'until' => 0, 'token' => null, 'id' => $record->occurrence->id];
                        }
                    } else {
                        same($store->discard($record), $matches);
                        if ($matches) { unset($failed[$id]); }
                    }
                }
                same($store->pendingCount, count($pending));
                same($store->failedCount, count($failed));
                if ($i % 31 === 0) {
                    $expected = array_values($failed);
                    usort($expected, static fn ($a, $b): int => strcmp($a->occurrence->id, $b->occurrence->id));
                    same($store->failures(limit: 1000), array_slice($expected, 0, 1000));
                }
            }
            if ($sequence < 100 || count($oldFailures) < 10) { throw new \RuntimeException('Insufficient model activity.'); }
        },
        'empty busy polls and mass expiry preserve exact ordering' => static function (): void {
            [$clock, $store, $scheduler] = setup(100, 2000);
            for ($i = 0; $i < 2000; ++$i) { $scheduler->register(task(sprintf('run:%04d', $i), new OnceSchedule(at(0))), at(0)); }
            for ($i = 0; $i < 2; ++$i) { same($scheduler->tick(1000, 1)->staged, 1000); }
            for ($i = 0; $i < 2000; ++$i) {
                $d = $store->claim($i % 2 === 0 ? 5 : 10);
                same($d->occurrence->taskId, sprintf('run:%04d', $i));
            }
            for ($i = 0; $i < 100; ++$i) { same($store->claim(5), null); }
            $clock->time = at(105);
            for ($i = 0; $i < 2000; $i += 2) {
                $d = $store->claim(50);
                same($d->occurrence->taskId, sprintf('run:%04d', $i));
                same($d->attempt, 2);
                same($store->acknowledge($d), true);
            }
            same($store->claim(5), null);
            $clock->time = at(110);
            for ($i = 1; $i < 2000; $i += 2) {
                $d = $store->claim(50);
                same($d->occurrence->taskId, sprintf('run:%04d', $i));
                same($d->attempt, 2);
                same($store->acknowledge($d), true);
            }
            same($store->pendingCount, 0); same($store->claim(5), null);
        },
    ];
}
