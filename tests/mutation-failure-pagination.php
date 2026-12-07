<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{FailedOccurrence, IntervalSchedule, MemoryStore, Planner, PlanningLimits, Scheduler};

/** @return array<string, \Closure(): void> */
function failurePaginationCases(): array
{
    return [
        'failure pages agree with a binary-order model across insertions removals and redrives' => static function (): void {
            $clock = new TestClock(at(256));
            $limits = PlanningLimits::unlimited();
            $store = new MemoryStore($clock, outboxCapacity: null, maxDeliveryAttempts: 1, planningLimits: $limits);
            $scheduler = new Scheduler($store, $clock, new Planner($limits));
            $scheduler->register(task('pages', new IntervalSchedule(at(0), 1)), at(0));
            /** @var array<string, FailedOccurrence> $expected */
            $expected = [];
            $checkPage = static function (?string $after, int $limit) use ($store, &$expected): void {
                $ids = array_keys($expected);
                sort($ids, SORT_STRING);
                $ids = array_slice(array_values(array_filter($ids, static fn (string $id): bool => $after === null || strcmp($id, $after) > 0)), 0, $limit);
                same($store->failures($after, $limit), array_map(static fn (string $id): FailedOccurrence => $expected[$id], $ids));
            };
            $quarantine = static function (int $count) use ($store, &$expected): void {
                $ids = [];
                for ($i = 0; $i < $count; ++$i) {
                    $delivery = $store->claim(10);
                    if ($delivery === null) { throw new \RuntimeException('Expected an acquisition.'); }
                    $ids[] = $delivery->occurrence->id;
                    same($store->release($delivery), true);
                }
                same($store->claim(10), null);
                foreach ($ids as $id) {
                    $failure = $store->failure($id);
                    if ($failure === null) { throw new \RuntimeException('Expected a retained failure.'); }
                    $expected[$id] = $failure;
                }
                same($store->failedCount, count($expected));
            };
            $checkPage(null, 1); // Empty view must not hide a later insertion.
            same($scheduler->tick(1, 128)->staged, 128);
            $quarantine(128);
            $firstPage = $store->failures(limit: 13);
            $checkPage(null, 13);
            same($scheduler->tick(1, 129)->staged, 129);
            $quarantine(129);
            // Every real ID, plus absent cursors, including binary strings and
            // prefixes of IDs. The cursor is a comparison key, not a row ID.
            $ids = array_keys($expected);
            foreach ([null, '', "\0", '0', '8', 'f', "\xff", ...$ids] as $cursor) {
                foreach ([1, 7, 1000] as $size) { $checkPage($cursor, $size); }
            }
            foreach ($ids as $i => $id) {
                if ($i % 3 === 0) {
                    $old = $expected[$id];
                    same($store->discard($old), true);
                    unset($expected[$id]);
                    same($store->discard($old), false);
                } elseif ($i % 3 === 1) {
                    $old = $expected[$id];
                    same($store->redrive($old), true);
                    unset($expected[$id]);
                    $checkPage($id, 1);
                    $checkPage(null, 1000);
                    $quarantine(1);
                    same($expected[$id]->failureId === $old->failureId, false);
                    same($store->discard($old), false);
                } else {
                    $checkPage(substr($id, 0, 5), 7);
                }
                $checkPage($id, 7);
                $checkPage(null, 1000);
            }
            // Previously returned pages are independent immutable snapshots.
            same(count($firstPage), 13);
            $checkPage(null, 1000);
            foreach ($expected as $failure) { same($store->discard($failure), true); }
            $expected = [];
            $checkPage(null, 1000);
            $checkPage('8', 1);
        },
    ];
}
