<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CommitResult, MemoryStore, OnceSchedule, Planner, RegistrationStatus, ReplacementResult, RetirementResult, ScheduleInterface, Scheduler};
use DateTimeImmutable;

/** @return array<string, \Closure(): void> */
function lifecycleCases(): array
{
    return [
        'retirement preserves pending work and prevents generation reuse' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $task = task('old', new OnceSchedule(at(10)));
            same($scheduler->status('old'), RegistrationStatus::Unknown);
            same($scheduler->retire('old'), RetirementResult::Missing);
            same($scheduler->register($task, at(0)), true);
            same($scheduler->status('old'), RegistrationStatus::Registered);
            $scheduler->tick();
            $delivery = $store->claim(10);
            same($scheduler->retire('old'), RetirementResult::Retired);
            same($scheduler->retire('old'), RetirementResult::AlreadyRetired);
            same($scheduler->status('old'), RegistrationStatus::Retired);
            same($store->state('old'), null);
            same($store->scheduleCount, 0);
            same($store->retiredCount, 1);
            same($scheduler->resume('old'), false);
            same($store->acknowledge($delivery), true);
            same($scheduler->register($task, at(0)), false);
            same($scheduler->tick()->staged, 0);
        },
        'replacement is atomic at full registration capacity and keeps old pending occurrence' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, scheduleCapacity: 1);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('old', new OnceSchedule(at(10))), at(0));
            $scheduler->tick();
            $new = task('new', new OnceSchedule(at(10)));
            same($scheduler->replace('old', $new, at(0)), ReplacementResult::Replaced);
            same($scheduler->replace('old', $new, at(0)), ReplacementResult::AlreadyReplaced);
            same($store->scheduleCount, 1);
            same($store->retiredCount, 1);
            same($scheduler->status('old'), RegistrationStatus::Retired);
            same($scheduler->status('new'), RegistrationStatus::Registered);
            same($store->state('new')?->revision, 0);
            same($scheduler->tick()->staged, 1);
            $a = $store->claim(10); $b = $store->claim(10);
            same($a->occurrence->taskId, 'old'); same($b->occurrence->taskId, 'new');
            same($a->occurrence->id === $b->occurrence->id, false);
            same($scheduler->retire('new'), RetirementResult::Retired);
            same($scheduler->replace('old', $new, at(0)), ReplacementResult::AlreadyReplaced);
        },
        'replacement rejects existing or retired target without mutating source' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $old = task('old', new OnceSchedule(at(10)));
            $new = task('new', new OnceSchedule(at(10)));
            same($scheduler->replace('old', $new, at(0)), ReplacementResult::Missing);
            $scheduler->register($old, at(0)); $scheduler->register($new, at(0));
            $before = $store->state('old');
            same($scheduler->replace('old', $new, at(0)), ReplacementResult::DuplicateId);
            same($store->state('old'), $before);
            same($scheduler->retire('new'), RetirementResult::Retired);
            same($scheduler->replace('old', $new, at(0)), ReplacementResult::DuplicateId);
            same($store->state('old'), $before);
            throws(\InvalidArgumentException::class, static fn () => $scheduler->replace('old', $old, at(0)));
            same($scheduler->retire('old'), RetirementResult::Retired);
            same($scheduler->replace('old', task('third', new OnceSchedule(at(10))), at(0)), ReplacementResult::Retired);
            same($scheduler->status('third'), RegistrationStatus::Unknown);
        },
        'tombstone capacity rejects retirement and replacement atomically' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, retiredCapacity: 1);
            $scheduler = new Scheduler($store, $clock);
            foreach (['a', 'b'] as $id) { $scheduler->register(task($id, new OnceSchedule(at(10))), at(0)); }
            same($scheduler->retire('a'), RetirementResult::Retired);
            $before = $store->state('b');
            same($scheduler->retire('b'), RetirementResult::Capacity);
            same($scheduler->replace('b', task('c', new OnceSchedule(at(10))), at(0)), ReplacementResult::Capacity);
            same($store->state('b'), $before);
            same($scheduler->status('c'), RegistrationStatus::Unknown);
            same($store->retiredCount, 1);
            same($scheduler->tick()->staged, 1);
        },
        'retirement invalidates a previously calculated plan' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('old', new OnceSchedule(at(10))), at(0));
            $plan = (new Planner())->plan($store->state('old'), at(10), 1);
            same($scheduler->retire('old'), RetirementResult::Retired);
            same($store->commit($plan), CommitResult::Conflict);
            same($store->pendingCount, 0);
        },
        'replacement invalidates concurrent planning across a real Fiber suspension' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $schedule = new class implements ScheduleInterface {
                public bool $suspend = false;
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable {
                    if ($this->suspend) { $this->suspend = false; \Fiber::suspend(); }
                    return $after->getTimestamp() < 10 ? at(10) : null;
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at->getTimestamp() >= 10 ? \Componenta\Scheduler\Tests\at(10) : null; }
            };
            $scheduler->register(task('old', $schedule), at(0));
            $schedule->suspend = true;
            $fiber = new \Fiber(static fn () => $scheduler->tick());
            $fiber->start(); same($fiber->isSuspended(), true);
            same($scheduler->replace('old', task('new', new OnceSchedule(at(10))), at(0)), ReplacementResult::Replaced);
            $fiber->resume(); same($fiber->getReturn()->conflicts, 1);
            same($store->pendingCount, 0);
            same($scheduler->tick()->staged, 1);
            same($store->claim(10)?->occurrence->taskId, 'new');
        },
        'failed replacement trigger leaves original registration unchanged' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('old', new OnceSchedule(at(10))), at(0));
            $before = $store->state('old');
            $bad = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw new \RuntimeException('broken schedule'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return null; }
            };
            throws(\RuntimeException::class, static fn () => $scheduler->replace('old', task('new', $bad), at(1)));
            same($store->state('old'), $before);
            same($scheduler->status('new'), RegistrationStatus::Unknown);
            same($store->retiredCount, 0);
        },
        'direct store replacement validates input before mutating state' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('old', new OnceSchedule(at(10))), at(0));
            $before = $store->state('old');
            $task = task('new', new OnceSchedule(at(10)));
            foreach ([new \Componenta\Scheduler\ScheduleState($task, 1, at(10)), new \Componenta\Scheduler\ScheduleState($task, 0, at(10), true)] as $invalid) {
                throws(\InvalidArgumentException::class, static fn () => $store->replace('old', $invalid));
                same($store->state('old'), $before);
                same($store->status('new'), RegistrationStatus::Unknown);
                same($store->retiredCount, 0);
            }
            $scheduler->pause('old');
            same($scheduler->replace('old', $task, at(0)), ReplacementResult::Replaced);
            same($store->state('new')?->paused, false);
            same($scheduler->tick()->staged, 1);
        },
        'replacement transition is complete before releasing old schedule resources' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $observations = [];
            $schedule = new class(static function () use ($store, &$observations): void {
                $observations[] = [$store->status('old'), $store->status('new'), $store->scheduleCount, $store->retiredCount];
            }) implements ScheduleInterface {
                public function __construct(private \Closure $observe) {}
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return $after->getTimestamp() < 10 ? at(10) : null; }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at->getTimestamp() >= 10 ? \Componenta\Scheduler\Tests\at(10) : null; }
                public function __destruct() { ($this->observe)(); }
            };
            $scheduler->register(task('old', $schedule), at(0));
            unset($schedule);
            same($observations, []);
            same($scheduler->replace('old', task('new', new OnceSchedule(at(10))), at(0)), ReplacementResult::Replaced);
            same($observations, [[RegistrationStatus::Retired, RegistrationStatus::Registered, 1, 1]]);
        },
        'lifecycle matches independent model for 4000 deterministic transitions' => static function (): void {
            mt_srand(906531);
            $clock = new TestClock(at(10));
            for ($trial = 0; $trial < 40; ++$trial) {
                $store = new MemoryStore($clock, scheduleCapacity: 4, retiredCapacity: 5);
                $scheduler = new Scheduler($store, $clock);
                $active = []; $retired = [];
                for ($step = 0; $step < 100; ++$step) {
                    $id = 'id' . mt_rand(0, 9); $newId = 'id' . mt_rand(0, 9);
                    $op = mt_rand(0, 2);
                    $task = task($id, new OnceSchedule(at(10)));
                    if ($op === 0) {
                        if (isset($active[$id]) || array_key_exists($id, $retired)) { same($scheduler->register($task, at(0)), false); }
                        elseif (count($active) === 4) { throws(\Componenta\Scheduler\Exception\CapacityException::class, static fn () => $scheduler->register($task, at(0))); }
                        else { same($scheduler->register($task, at(0)), true); $active[$id] = true; }
                    } elseif ($op === 1) {
                        if (array_key_exists($id, $retired)) { $expected = RetirementResult::AlreadyRetired; }
                        elseif (!isset($active[$id])) { $expected = RetirementResult::Missing; }
                        elseif (count($retired) === 5) { $expected = RetirementResult::Capacity; }
                        else { $expected = RetirementResult::Retired; unset($active[$id]); $retired[$id] = null; }
                        same($scheduler->retire($id), $expected);
                    } elseif ($newId !== $id) {
                        if (array_key_exists($id, $retired)) { $expected = $retired[$id] === $newId ? ReplacementResult::AlreadyReplaced : ReplacementResult::Retired; }
                        elseif (!isset($active[$id])) { $expected = ReplacementResult::Missing; }
                        elseif (isset($active[$newId]) || array_key_exists($newId, $retired)) { $expected = ReplacementResult::DuplicateId; }
                        elseif (count($retired) === 5) { $expected = ReplacementResult::Capacity; }
                        else { $expected = ReplacementResult::Replaced; unset($active[$id]); $retired[$id] = $newId; $active[$newId] = true; }
                        same($scheduler->replace($id, task($newId, new OnceSchedule(at(10))), at(0)), $expected);
                    } else {
                        throws(\InvalidArgumentException::class, static fn () => $scheduler->replace($id, $task, at(0)));
                    }
                    same($store->scheduleCount, count($active)); same($store->retiredCount, count($retired));
                    for ($n = 0; $n < 10; ++$n) {
                        $key = 'id' . $n;
                        $expected = isset($active[$key]) ? RegistrationStatus::Registered : (array_key_exists($key, $retired) ? RegistrationStatus::Retired : RegistrationStatus::Unknown);
                        same($scheduler->status($key), $expected);
                        same($store->state($key) !== null, isset($active[$key]));
                    }
                }
            }
        },
    ];
}
