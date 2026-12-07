<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\{CommitResult, Delivery, IntervalSchedule, MemoryStore, OnceSchedule, OutboxPollStatus, Planner, RegistrationStatus, ReplacementResult, RetirementResult, ScheduleInterface, ScheduleState, Scheduler};
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/** A reachable cycle until its last external reference is dropped. */
final class GcTransitionProbe
{
    private self $cycle;

    public function __construct(private readonly Closure $callback)
    {
        $this->cycle = $this;
    }

    public function __destruct()
    {
        ($this->callback)();
    }
}

/**
 * Approach the actual runtime's collection threshold, without modifying store
 * internals. Force collection afterwards if the transition did not trigger it.
 * Both serial orders are legal; assertions never require GC at a specific opcode.
 */
function underGcPressure(Closure $callback, Closure $operation, int $gap): mixed
{
    $enabled = gc_enabled();
    try {
        gc_enable();
        gc_collect_cycles();
        $cycle = new GcTransitionProbe($callback);
        unset($cycle);
        $target = gc_status()['threshold'] - $gap;
        for ($i = 0; gc_status()['roots'] < $target; ++$i) {
            if ($i > $target + 100) {
                throw new RuntimeException('Could not establish GC pressure.');
            }
            $cycle = new \stdClass();
            $cycle->self = $cycle;
            unset($cycle);
        }
        $result = $operation();
        same(gc_enabled(), true);
        gc_collect_cycles();
        return $result;
    } finally {
        gc_collect_cycles();
        if (!$enabled) {
            gc_disable();
        }
    }
}

/** @return array<string, Closure(): void> */
function gcAtomicityCases(): array
{
    return [
        'automatic cycle collection cannot overwrite lifecycle transitions during commit' => static function (): void {
            foreach (['pause', 'retire', 'replace'] as $action) {
                foreach ([6, 10, 16, 24] as $gap) {
                    $clock = new TestClock(at(1000));
                    $store = new MemoryStore($clock);
                    $scheduler = new Scheduler($store, $clock);
                    same($scheduler->register(task('old', new IntervalSchedule(at(0), 1)), at(0)), true);
                    $snapshot = $store->state('old') ?? throw new RuntimeException('Missing snapshot.');
                    $plan = (new Planner())->plan($snapshot, $clock->time, 500);
                    $replacement = new ScheduleState(task('new', new OnceSchedule(at(1000))), 0, at(1000));
                    $events = [];
                    $result = underGcPressure(static function () use ($store, $action, $replacement, &$events): void {
                        $events[] = match ($action) {
                            'pause' => $store->setPaused('old', true),
                            'retire' => $store->retire('old'),
                            'replace' => $store->replace('old', $replacement),
                        };
                    }, static fn () => $store->commit($plan), $gap);
                    same(in_array($result, [CommitResult::Committed, CommitResult::Conflict], true), true);
                    $committed = $result === CommitResult::Committed;
                    same($store->pendingCount, $committed ? 500 : 0);
                    if ($action === 'pause') {
                        same($events, [true]);
                        $state = $store->state('old');
                        same([$state?->paused, $state?->revision, ts($state?->nextRun)], [true, $committed ? 2 : 1, $committed ? 500 : 0]);
                        same($store->due(at(1000), 100), []);
                    } else {
                        same($events, [$action === 'retire' ? RetirementResult::Retired : ReplacementResult::Replaced]);
                        same($store->state('old'), null);
                        same($store->status('old'), RegistrationStatus::Retired);
                        same($store->retiredCount, 1);
                        same($store->scheduleCount, $action === 'retire' ? 0 : 1);
                        same(array_map(static fn (ScheduleState $state): string => $state->task->id, $store->due(at(1000), 100)), $action === 'retire' ? [] : ['new']);
                    }
                }
            }
        },
        'automatic cycle collection cannot issue two live acquisitions for one occurrence' => static function (): void {
            foreach ([null, 1] as $budget) {
                foreach ([5, 8, 10, 12, 16, 24] as $gap) {
                    $clock = new TestClock(at(1000));
                    $store = new MemoryStore($clock, maxPromotionsPerClaim: $budget);
                    $scheduler = new Scheduler($store, $clock);
                    same($scheduler->register(task('a', new OnceSchedule(at(1000))), at(0)), true);
                    same($scheduler->tick()->staged, 1);
                    $inner = [];
                    $outer = underGcPressure(static function () use ($store, &$inner): void {
                        $inner[] = $store->poll(5);
                    }, static fn () => $store->poll(5), $gap);
                    same(count($inner), 1);
                    $acquired = $outer instanceof Delivery ? $outer : $inner[0];
                    same($acquired instanceof Delivery, true);
                    same($outer instanceof Delivery ? $inner[0] : $outer, OutboxPollStatus::Idle);
                    same([$acquired->occurrence->taskId, $acquired->attempt, ts($acquired->leaseUntil)], ['a', 1, 1005]);
                    same($store->acknowledge($acquired), true);
                    same($store->pendingCount, 0);
                }
            }
        },
        'due pages remain coherent if collection retires a member of the page' => static function (): void {
            foreach ([6, 12, 24] as $gap) {
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock);
                $scheduler = new Scheduler($store, $clock);
                $ids = [];
                for ($i = 0; $i < 100; ++$i) {
                    $id = sprintf('task:%03d', $i);
                    $ids[] = $id;
                    same($scheduler->register(task($id, new OnceSchedule(at(10))), at(0)), true);
                }
                $events = [];
                $due = underGcPressure(static function () use ($store, &$events): void {
                    $events[] = $store->retire('task:099');
                }, static fn () => $store->due(at(10), 100), $gap);
                $actual = array_map(static fn (ScheduleState $state): string => $state->task->id, $due);
                same($events, [RetirementResult::Retired]);
                $remaining = array_slice($ids, 0, -1);
                same($actual === $ids || $actual === $remaining, true);
                same(array_map(static fn (ScheduleState $state): string => $state->task->id, $store->due(at(10), 100)), $remaining);
            }
        },
        'redrive and discard cannot both settle the same failure generation under GC pressure' => static function (): void {
            foreach ([null, 1] as $budget) {
                foreach ([6, 12, 24] as $gap) {
                    $clock = new TestClock(at(10));
                    $store = new MemoryStore($clock, maxDeliveryAttempts: 1, maxPromotionsPerClaim: $budget);
                    $scheduler = new Scheduler($store, $clock);
                    same($scheduler->register(task('a', new OnceSchedule(at(10))), at(0)), true);
                    same($scheduler->tick()->staged, 1);
                    $delivery = $store->claim(5) ?? throw new RuntimeException('Missing claim.');
                    same($store->release($delivery), true);
                    same($store->poll(5), OutboxPollStatus::MaintenancePerformed);
                    $failure = $store->failure($delivery->occurrence->id) ?? throw new RuntimeException('Missing failure.');
                    $discarded = [];
                    $redriven = underGcPressure(static function () use ($store, $failure, &$discarded): void {
                        $discarded[] = $store->discard($failure);
                    }, static fn () => $store->redrive($failure), $gap);
                    same($discarded, [!$redriven]);
                    same($store->failure($delivery->occurrence->id), null);
                    same($store->failedCount, 0);
                    same($store->pendingCount, $redriven ? 1 : 0);
                    $next = $store->claim(5);
                    if ($redriven) {
                        same([$next?->occurrence->id, $next?->attempt], [$delivery->occurrence->id, 1]);
                        same($store->acknowledge($next), true);
                    } else {
                        same($next, null);
                    }
                }
            }
        },
        'collection setting survives successful and throwing transitions and clock callbacks run outside the guard' => static function (): void {
            $previous = gc_enabled();
            try {
                foreach ([true, false] as $enabled) {
                    $enabled ? gc_enable() : gc_disable();
                    $clock = new class implements \Psr\Clock\ClockInterface {
                        public DateTimeImmutable $time;
                        /** @var list<bool> */
                        public array $observations = [];
                        public function now(): DateTimeImmutable
                        {
                            $this->observations[] = gc_enabled();
                            return $this->time;
                        }
                    };
                    $clock->time = at(253402300799);
                    $store = new MemoryStore($clock);
                    $scheduler = new Scheduler($store, $clock);
                    same($scheduler->register(task('a', new OnceSchedule(at(0))), at(0)), true);
                    same($scheduler->tick()->staged, 1);
                    same(gc_enabled(), $enabled);
                    throws(InvalidArgumentException::class, static fn () => $store->claim(1));
                    same(gc_enabled(), $enabled);
                    same($store->diagnostics->pendingCount, 1);
                    same($store->state('a')?->nextRun, null);
                    same($store->status('a'), RegistrationStatus::Registered);
                    same($store->failures(), []);
                    same($clock->observations, [$enabled, $enabled]);
                    same(gc_enabled(), $enabled);
                }
            } finally {
                $previous ? gc_enable() : gc_disable();
            }
        },
        'retiring or replacing the last schedule reference runs its destructor after the transition and GC restoration' => static function (): void {
            $previous = gc_enabled();
            try {
                foreach ([true, false] as $enabled) {
                    $enabled ? gc_enable() : gc_disable();
                    foreach ([false, true] as $replace) {
                        $clock = new TestClock(at(10));
                        $store = new MemoryStore($clock);
                        $events = [];
                        $callback = static function () use ($store, &$events): void {
                            $events[] = [gc_enabled(), $store->status('old'), $store->status('new'), $store->retiredCount, $store->scheduleCount];
                        };
                        $schedule = new class($callback) implements ScheduleInterface {
                            public function __construct(private Closure $callback) {}
                            public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return null; }
                            public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return null; }
                            public function __destruct() { ($this->callback)(); }
                        };
                        same($store->register(new ScheduleState(task('old', $schedule), 0, null)), true);
                        unset($schedule);
                        same($events, []);
                        if ($replace) {
                            same($store->replace('old', new ScheduleState(task('new', new OnceSchedule(at(10))), 0, at(10))), ReplacementResult::Replaced);
                        } else {
                            same($store->retire('old'), RetirementResult::Retired);
                        }
                        same($events, [[$enabled, RegistrationStatus::Retired, $replace ? RegistrationStatus::Registered : RegistrationStatus::Unknown, 1, $replace ? 1 : 0]]);
                    }
                }
            } finally {
                $previous ? gc_enable() : gc_disable();
            }
        },
    ];
}
