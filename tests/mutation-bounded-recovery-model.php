<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, FailedOccurrence, MemoryStore, Occurrence, OnceSchedule, RetirementResult, ScheduledTask, Scheduler};
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Public state-machine oracle for the reference store, independent of the
 * waiting/ready data structures and their particular promotion strategy.
 *
 * @return array<string, \Closure(): void>
 */
function boundedRecoveryModelCases(): array
{
    return [
        'combined maintenance budgets preserve progress and failure fencing over mixed fractional-clock traces' => static function (): void {
            foreach ([[null, null], [1, 1], [7, 3]] as [$promotionBudget, $quarantineBudget]) {
                $capacity = 80;
                $attemptLimit = 2;
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock, outboxCapacity: $capacity, maxDeliveryAttempts: $attemptLimit,
                    maxQuarantinesPerClaim: $quarantineBudget, maxPromotionsPerClaim: $promotionBudget);
                $scheduler = new Scheduler($store, $clock);
                // The associative map's order is the specified rotation order;
                // no heap, AVL tree, watermark index or cached page is used.
                $pending = $failed = $tokens = $failureIds = [];
                $handles = $oldFailures = [];
                $now = 10_000_000;
                $observed = 0;
                $sequence = 0;
                $counts = array_fill_keys(['claim', 'quarantine', 'ack', 'release', 'renew', 'redrive', 'discard', 'stale', 'blocked'], 0);
                $micros = static fn (DateTimeImmutable $date): int => $date->getTimestamp() * 1_000_000 + (int) $date->format('u');
                $setTime = static function (int $value) use ($clock): void {
                    $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($value, 1_000_000), $value % 1_000_000));
                    if ($date === false) { throw new RuntimeException('Invalid model time.'); }
                    $clock->time = $date->setTimezone(new DateTimeZone('UTC'));
                };
                $view = static fn (Occurrence $run): array => [$run->id, $run->taskId, $run->handler, $run->payload, $run->scheduledAt->format('U.u e')];
                $stage = static function () use ($store, $scheduler, &$pending, &$failed, &$sequence, &$counts, $capacity): void {
                    $task = new ScheduledTask('bounded-model:' . ++$sequence, 'model.run', "\0\xff" . $sequence, new OnceSchedule(at(0)));
                    same($scheduler->register($task, at(0)), true);
                    $report = $scheduler->tick(1, 1);
                    if (count($pending) + count($failed) === $capacity) {
                        same([$report->staged, $report->advanced, $report->capacityBlocked], [0, 0, 1]);
                        same(ts($store->state($task->id)?->nextRun), 0);
                        ++$counts['blocked'];
                    } else {
                        same([$report->staged, $report->advanced, $report->capacityBlocked], [1, 1, 0]);
                        $run = new Occurrence($task, at(0));
                        $pending[$run->id] = ['run' => $run, 'available' => 0, 'until' => 0, 'attempt' => 0, 'token' => null];
                    }
                    // Retirement must not discard already staged work.
                    same($scheduler->retire($task->id), RetirementResult::Retired);
                };
                $claim = static function (int $seconds) use ($store, $attemptLimit, $promotionBudget, $quarantineBudget, &$now, &$observed, &$pending, &$failed, &$handles, &$oldFailures, &$tokens, &$failureIds, &$counts, $micros, $view): ?Delivery {
                    $observed = max($observed, $now);
                    $exhausted = [];
                    $next = null;
                    foreach ($pending as $id => $entry) {
                        if (max($entry['available'], $entry['until']) > $observed) { continue; }
                        if ($entry['attempt'] >= $attemptLimit) { $exhausted[] = $id; continue; }
                        $next = $id;
                        break;
                    }
                    $delivery = $store->claim($seconds);
                    $moved = $store->failedCount - count($failed);
                    $upper = min(count($exhausted), $quarantineBudget ?? PHP_INT_MAX);
                    same($moved >= 0 && $moved <= $upper, true);
                    if ($promotionBudget === null) { same($moved, $upper); }
                    // Only a prefix of exhausted eligible records can be
                    // quarantined. No later record may jump the rotation order.
                    foreach (array_slice($exhausted, 0, $moved) as $id) {
                        $record = $store->failure($id) ?? throw new RuntimeException('Missing quarantined occurrence.');
                        same($view($record->occurrence), $view($pending[$id]['run']));
                        same($record->attempts, $attemptLimit);
                        same($micros($record->failedAt), $observed);
                        same(isset($failureIds[$record->failureId]), false);
                        $failureIds[$record->failureId] = true;
                        $failed[$id] = $record;
                        $oldFailures[] = $record;
                        unset($pending[$id]);
                        ++$counts['quarantine'];
                    }
                    if ($delivery === null) {
                        // A finite promotion budget may expose a shorter safe
                        // prefix, but it may not return idle without progress
                        // while eligible work exists. Quarantine-only polls
                        // are permitted when that prefix has no fresh item.
                        if ($next !== null || $exhausted !== []) { same($moved > 0, true); }
                        if ($promotionBudget === null && $moved === count($exhausted)) { same($next, null); }
                        return null;
                    }
                    same($moved, count($exhausted));
                    same($delivery->occurrence->id, $next);
                    $entry = $pending[$next];
                    same($view($delivery->occurrence), $view($entry['run']));
                    same($delivery->attempt, ++$entry['attempt']);
                    same($micros($delivery->leaseUntil), $observed + $seconds * 1_000_000);
                    same(isset($tokens[$delivery->token]), false);
                    $tokens[$delivery->token] = true;
                    $entry['token'] = $delivery->token;
                    $entry['until'] = $micros($delivery->leaseUntil);
                    unset($pending[$next]);
                    $pending[$next] = $entry;
                    $handles[] = $delivery;
                    ++$counts['claim'];
                    return $delivery;
                };
                $verify = static function () use ($store, &$pending, &$failed): void {
                    same([$store->pendingCount, $store->failedCount], [count($pending), count($failed)]);
                    $ordered = $failed;
                    ksort($ordered, SORT_STRING);
                    same($store->failures(limit: 1000), array_values($ordered));
                };
                // Begin with a simultaneous expiration, ensuring both index
                // and quarantine maintenance are exercised before random steps.
                for ($i = 0; $i < 40; ++$i) { $stage(); }
                for ($i = 0; $i < 40; ++$i) { same($claim(1) !== null, true); }
                $now += 1_000_000;
                $setTime($now);
                for ($i = 0; $i < 40; ++$i) { same($claim(1) !== null, true); }
                $now += 1_000_000;
                $setTime($now);
                while ($pending !== []) { same($claim(1), null); }
                $verify();
                mt_srand(348327);
                for ($i = 0; $i < 4000; ++$i) {
                    $handle = $handles[mt_rand(max(0, count($handles) - 60), count($handles) - 1)];
                    $now = $i % 13 === 0 ? $micros($handle->leaseUntil) + mt_rand(-1, 1) : max(0, $now + mt_rand(-900_000, 1_500_000));
                    $setTime($now);
                    $seconds = mt_rand(1, 12);
                    switch (mt_rand(0, 8)) {
                        case 0:
                        case 1:
                            $stage();
                            break;
                        case 2:
                        case 3:
                            $claim($seconds);
                            break;
                        case 4:
                        case 5:
                        case 6:
                            $observed = max($observed, $now);
                            $id = $handle->occurrence->id;
                            $entry = $pending[$id] ?? null;
                            $owns = $entry !== null && $entry['token'] === $handle->token && $entry['until'] > $observed;
                            $settlement = mt_rand(0, 2);
                            if ($settlement === 0) {
                                same($store->acknowledge($handle), $owns);
                                if ($owns) { unset($pending[$id]); ++$counts['ack']; }
                            } elseif ($settlement === 1) {
                                $delay = mt_rand(0, 12);
                                same($store->release($handle, $delay), $owns);
                                if ($owns) {
                                    $entry['available'] = $observed + $delay * 1_000_000;
                                    $entry['until'] = 0;
                                    $pending[$id] = $entry;
                                    ++$counts['release'];
                                }
                            } else {
                                $renewed = $store->renew($handle, $seconds);
                                if ($owns) {
                                    $entry['until'] = max($entry['until'], $observed + $seconds * 1_000_000);
                                    same($renewed !== null, true);
                                    same($view($renewed->occurrence), $view($entry['run']));
                                    same([$renewed->token, $renewed->attempt, $micros($renewed->leaseUntil)], [$entry['token'], $entry['attempt'], $entry['until']]);
                                    $pending[$id] = $entry;
                                    ++$counts['renew'];
                                } else { same($renewed, null); }
                            }
                            if (!$owns) { ++$counts['stale']; }
                            break;
                        default:
                            $record = $oldFailures[mt_rand(max(0, count($oldFailures) - 40), count($oldFailures) - 1)];
                            $id = $record->occurrence->id;
                            $owns = ($failed[$id] ?? null) === $record;
                            if (mt_rand(0, 1) === 0) {
                                same($store->redrive($record), $owns);
                                if ($owns) {
                                    unset($failed[$id]);
                                    $pending[$id] = ['run' => $record->occurrence, 'available' => 0, 'until' => 0, 'attempt' => 0, 'token' => null];
                                    ++$counts['redrive'];
                                }
                            } else {
                                same($store->discard($record), $owns);
                                if ($owns) { unset($failed[$id]); ++$counts['discard']; }
                            }
                            if (!$owns) { ++$counts['stale']; }
                    }
                    same([$store->pendingCount, $store->failedCount], [count($pending), count($failed)]);
                    if ($i % 19 === 0) { $verify(); }
                }
                // Advance beyond every possible live lease and delay; every
                // poll must remove at least one pending item by settlement or
                // quarantine. This also detects stranded or duplicated entries.
                $now = max($observed, $now) + 100_000_000;
                $setTime($now);
                while ($pending !== []) {
                    $before = count($pending);
                    $delivery = $claim(1);
                    if ($delivery !== null) {
                        same($store->acknowledge($delivery), true);
                        unset($pending[$delivery->occurrence->id]);
                    }
                    same(count($pending) < $before, true);
                }
                $verify();
                foreach ($failed as $record) { same($store->discard($record), true); }
                $failed = [];
                $verify();
                same($claim(1), null);
                foreach ($counts as $operation => $count) {
                    if ($count < 3) { throw new RuntimeException('Insufficient model activity: ' . $operation . ' ' . json_encode($counts)); }
                }
            }
        },
    ];
}
