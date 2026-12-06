<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, Planner, RetirementResult, ScheduleState, Scheduler};
use Componenta\Scheduler\Exception\CapacityException;
use Componenta\Scheduler\Internal\PendingOccurrence;
use ReflectionProperty;

/**
 * Reference-adapter white-box setup only: the counters are valid reachable
 * states, but reaching them through 2^63-1 public operations is impractical.
 * All operations and observable assertions after setup use the public API.
 *
 * @return array<string, \Closure(): void>
 */
function overflowCases(): array
{
    return [
        'revision exhaustion rejects pause and commit without changing snapshots or indexes' => static function (): void {
            [, $store, $scheduler] = setup(10);
            same($scheduler->register(task('revision', new OnceSchedule(at(10))), at(0)), true);
            $property = new ReflectionProperty(MemoryStore::class, 'states');
            $states = $property->getValue($store);
            $key = array_key_first($states);
            $original = $store->state('revision');
            $states[$key] = new ScheduleState($original->task, PHP_INT_MAX - 1, $original->nextRun);
            $property->setValue($store, $states);
            // Last representable revision is allowed, and a no-op pause does
            // not consume another revision. Use a second case for commit.
            same($scheduler->pause('revision'), true);
            $last = $store->state('revision');
            same($last->revision, PHP_INT_MAX);
            same($scheduler->pause('revision'), true);
            same($store->state('revision'), $last);
            throws(CapacityException::class, static fn () => $scheduler->resume('revision'));
            same($store->state('revision'), $last);
            same($store->due(at(10), 1), []);
            same($store->pendingCount, 0);
            same($scheduler->retire('revision'), RetirementResult::Retired);

            [, $store, $scheduler] = setup(10);
            same($scheduler->register(task('commit', new OnceSchedule(at(10))), at(0)), true);
            $states = $property->getValue($store);
            $key = array_key_first($states);
            $original = $store->state('commit');
            $full = new ScheduleState($original->task, PHP_INT_MAX, $original->nextRun);
            $states[$key] = $full;
            $property->setValue($store, $states);
            $plan = (new Planner())->plan($full, at(10), 1);
            throws(CapacityException::class, static fn () => $store->commit($plan));
            same($store->state('commit'), $full);
            same($store->due(at(10), 1), [$full]);
            same($store->pendingCount, 0);
            same($store->failedCount, 0);
            same($store->claim(10), null);
        },
        'claim sequence exhaustion preserves prepared failure maintenance and current ownership' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, maxDeliveryAttempts: 1);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('first', new OnceSchedule(at(10))), at(0));
            same($scheduler->tick()->staged, 1);
            $counter = new ReflectionProperty(MemoryStore::class, 'claimSequence');
            $counter->setValue($store, PHP_INT_MAX - 1);
            $first = $store->claim(5);
            same($first->attempt, 1);
            same($store->renew($first, 10)?->leaseUntil->getTimestamp(), 20);
            same($store->release($first), true);
            $scheduler->register(task('second', new OnceSchedule(at(10))), at(0));
            same($scheduler->tick()->staged, 1);
            // Preparing quarantine for first must not commit when acquiring
            // second fails. The exhaustion belongs to the sequence alone.
            for ($i = 0; $i < 2; ++$i) {
                throws(CapacityException::class, static fn () => $store->claim(5));
                same($store->pendingCount, 2);
                same($store->failedCount, 0);
                same($store->failure($first->occurrence->id), null);
                same($store->acknowledge($first), false);
            }
        },
        'last representable acquisition attempt is valid and next attempt fails atomically' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('attempts', new OnceSchedule(at(10))), at(0));
            same($scheduler->tick()->staged, 1);
            $first = $store->claim(5);
            same($store->release($first), true);
            $property = new ReflectionProperty(MemoryStore::class, 'outbox');
            $entries = $property->getValue($store);
            $id = $first->occurrence->id;
            $entry = $entries[$id];
            // The eligibility index is unchanged: only the count is advanced.
            $entries[$id] = new PendingOccurrence($entry->occurrence, $entry->availableAt, $entry->token, $entry->leaseUntil, PHP_INT_MAX - 1);
            $property->setValue($store, $entries);
            // Every acquisition advances the global sequence too. Preserve
            // that reachable-state invariant in the accelerated setup.
            (new ReflectionProperty(MemoryStore::class, 'claimSequence'))->setValue($store, PHP_INT_MAX - 1);
            $last = $store->claim(5);
            same($last->attempt, PHP_INT_MAX);
            same($last->occurrence->id, $id);
            same($last->token === $first->token, false);
            same($store->renew($last, 10)?->attempt, PHP_INT_MAX);
            same($store->release($last), true);
            for ($i = 0; $i < 2; ++$i) {
                throws(CapacityException::class, static fn () => $store->claim(5));
                same($store->pendingCount, 1);
                same($store->failedCount, 0);
                same($store->failure($id), null);
                same($store->acknowledge($last), false);
            }
        },
    ];
}
