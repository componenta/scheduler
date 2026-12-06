<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, PlanningFailurePolicy, ScheduleInterface, ScheduleState, Scheduler};
use Componenta\Scheduler\Exception\PlanningRecoveryException;
use DateTimeImmutable;
use Fiber;
use RuntimeException;

/** A schedule fault is evaluated only after its first run was registered. */
function failingSchedule(RuntimeException $failure, bool $suspend = false): ScheduleInterface
{
    return new class($failure, $suspend) implements ScheduleInterface {
        public function __construct(private RuntimeException $failure, private bool $suspend) {}
        public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
        {
            if ($after->getTimestamp() < 10) { return at(10); }
            if ($this->suspend) { Fiber::suspend(); }
            throw $this->failure;
        }
        public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
        {
            return $at->getTimestamp() >= 10 ? \Componenta\Scheduler\Tests\at(10) : null;
        }
    };
}

/** @return array<string, \Closure(): void> */
function planningFailureCases(): array
{
    return [
        'default planning failure remains fail-fast and preserves exception identity' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $error = new RuntimeException('broken recurrence');
            $scheduler->register(task('a', new OnceSchedule(at(9))), at(0));
            $scheduler->register(task('b', failingSchedule($error)), at(0));
            $scheduler->register(task('c', new OnceSchedule(at(10))), at(0));
            $snapshot = $store->state('b');
            same(throws(RuntimeException::class, $scheduler->tick(...)), $error);
            same($store->state('a')?->nextRun, null);
            same($store->state('b'), $snapshot);
            same(ts($store->state('c')?->nextRun), 10);
            same($store->pendingCount, 1);
        },
        'continue reports the exact planning failure and advances other selected schedules' => static function (): void {
            [$clock, $store] = setup(10);
            $scheduler = new Scheduler($store, $clock, failurePolicy: PlanningFailurePolicy::Continue);
            $error = new RuntimeException('broken recurrence');
            $scheduler->register(task('a', new OnceSchedule(at(9))), at(0));
            $scheduler->register(task('b', failingSchedule($error)), at(0));
            $scheduler->register(task('c', new OnceSchedule(at(10))), at(0));
            $snapshot = $store->state('b');
            $report = $scheduler->tick();
            same([$report->examined, $report->advanced, $report->staged, $report->conflicts, $report->capacityBlocked, $report->planningFailed], [3, 2, 2, 0, 0, 1]);
            $failure = $report->planningFailures[0];
            same([$failure->taskId, $failure->revision, $failure->cause, $failure->pauseApplied], ['b', 0, $error, null]);
            same($store->state('b'), $snapshot);
            same($store->pendingCount, 2);
            same($scheduler->tick()->planningFailed, 1);
        },
        'pause-failed isolates a poison schedule and preserves its cursor and staged work' => static function (): void {
            [$clock, $store] = setup(10);
            $scheduler = new Scheduler($store, $clock, failurePolicy: PlanningFailurePolicy::PauseFailed);
            $scheduler->register(task('a', failingSchedule(new RuntimeException('broken'))), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
            $first = $scheduler->tick(limit: 1);
            same($first->planningFailures[0]->pauseApplied, true);
            same($first->advanced, 0);
            $state = $store->state('a');
            same([$state?->paused, $state?->revision, ts($state?->nextRun)], [true, 1, 10]);
            same($scheduler->tick(limit: 1)->staged, 1);
            same($scheduler->resume('a'), true);
            same($scheduler->tick()->planningFailures[0]->pauseApplied, true);
            same($store->pendingCount, 1);
        },
        'conditional pause cannot affect a foreign stale retired or exhausted snapshot' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            [, $other, $otherScheduler] = setup(10);
            $task = task('a', new OnceSchedule(at(10)));
            $scheduler->register($task, at(0));
            $otherScheduler->register($task, at(0));
            $snapshot = $store->state('a');
            same($other->pauseIfCurrent($snapshot), false);
            same($store->pauseIfCurrent($snapshot), true);
            same($store->pauseIfCurrent($snapshot), false);
            same($store->pauseIfCurrent($store->state('a')), false);
            same($scheduler->resume('a'), true);
            same($store->pauseIfCurrent($snapshot), false);
            same($scheduler->tick()->staged, 1);
            same($store->pauseIfCurrent($store->state('a')), false);
            $scheduler->retire('a');
            same($store->pauseIfCurrent($snapshot), false);
            same($store->pendingCount, 1);
        },
        'pause-failed does not pause a new revision after a Fiber interleaving' => static function (): void {
            [$clock, $store] = setup(10);
            $scheduler = new Scheduler($store, $clock, failurePolicy: PlanningFailurePolicy::PauseFailed);
            $scheduler->register(task('a', failingSchedule(new RuntimeException('broken'), true)), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
            $fiber = new Fiber($scheduler->tick(...));
            $fiber->start();
            same($fiber->isSuspended(), true);
            $scheduler->pause('a');
            $scheduler->resume('a');
            $new = $store->state('a');
            $fiber->resume();
            $report = $fiber->getReturn();
            same($report->planningFailures[0]->pauseApplied, false);
            same($report->staged, 1);
            same($store->state('a'), $new);
            same($new->paused, false);
        },
        'failed conditional pause propagates both failures without changing state' => static function (): void {
            [$clock, $store] = setup(10);
            $scheduler = new Scheduler($store, $clock, failurePolicy: PlanningFailurePolicy::PauseFailed);
            $failure = new RuntimeException('broken recurrence');
            $scheduler->register(task('a', failingSchedule($failure)), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
            // Accelerate the otherwise impractical counter while preserving
            // the active cursor and the due index.
            $property = new \ReflectionProperty(MemoryStore::class, 'states');
            $states = $property->getValue($store);
            $key = array_key_first($states);
            $current = $store->state('a');
            $snapshot = new ScheduleState($current->task, PHP_INT_MAX, $current->nextRun);
            $states[$key] = $snapshot;
            $property->setValue($store, $states);
            $error = throws(PlanningRecoveryException::class, $scheduler->tick(...));
            same($error->planningFailure, $failure);
            same($error->getPrevious(), $failure);
            same($error->recoveryFailure instanceof \Componenta\Scheduler\Exception\CapacityException, true);
            same($store->state('a'), $snapshot);
            same(ts($store->state('b')?->nextRun), 10);
            same($store->pendingCount, 0);
        },
        'continue never suppresses a store exception and pause requires a capable store' => static function (): void {
            [$clock, $store] = setup(10);
            $error = new RuntimeException('uncertain store commit');
            $probe = new StoreFaultProbe($store, static fn (string $method, int $ordinal, mixed $actual): mixed => $method === 'commit' ? $error : $actual);
            throws(\InvalidArgumentException::class, static fn () => new Scheduler($probe, $clock, failurePolicy: PlanningFailurePolicy::PauseFailed));
            $scheduler = new Scheduler($probe, $clock, failurePolicy: PlanningFailurePolicy::Continue);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
            same(throws(RuntimeException::class, $scheduler->tick(...)), $error);
            same($store->pendingCount, 1); // committed but response was lost
            same(ts($store->state('b')?->nextRun), 10);
        },
    ];
}
