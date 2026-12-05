<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CallbackDispatcher, CompositeSchedule, CronSchedule, CronGapPolicy, DateListSchedule, Delivery, ExcludedSchedule, ExclusionWindow, IntervalSchedule, MemoryStore, MissedRunPolicy, NonOverlappingDispatcher, Occurrence, OnceSchedule, Planner, ScheduleInterface, SchedulePlan, ScheduleState, Scheduler};
use Componenta\Scheduler\Exception\{CapacityException, ScheduleContractException, SearchLimitException};
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use DateTimeZone;
use Fiber;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/** Test clock that can return a sample captured before another Fiber's operation. */
final class SuspendingClock implements ClockInterface
{
    public bool $suspend = false;
    public ?\Throwable $failure = null;

    public function __construct(public DateTimeImmutable $time) {}

    public function now(): DateTimeImmutable
    {
        $sample = $this->time;
        if ($this->suspend) {
            $this->suspend = false;
            Fiber::suspend();
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return $sample;
    }
}

/** @return array<string, \Closure(): void> */
function mutationAuditCases(): array
{
    return [
        'a paused clock sample cannot reacquire or settle work owned by a newer Fiber' => static function (): void {
            foreach (['claim', 'renew', 'release', 'acknowledge'] as $operation) {
                $clock = new SuspendingClock(at(10));
                $store = new MemoryStore($clock);
                $scheduler = new Scheduler($store, $clock);
                $scheduler->register(task('race', new OnceSchedule(at(10))), at(0));
                same($scheduler->tick()->staged, 1);
                $old = $operation === 'claim' ? null : $store->claim(5);
                $clock->time = at(12);
                $clock->suspend = true;
                $fiber = new Fiber(static function () use ($store, $operation, $old): Delivery|bool|null {
                    return match ($operation) {
                        'claim' => $store->claim(5),
                        'renew' => $store->renew($old, 5),
                        'release' => $store->release($old),
                        'acknowledge' => $store->acknowledge($old),
                    };
                });
                $fiber->start();
                same($fiber->isSuspended(), true);
                $clock->time = at(15);
                $current = $store->claim(5);
                same($current !== null, true);
                same($current->attempt, $old === null ? 1 : 2);
                same($current->leaseUntil->getTimestamp(), 20);
                $fiber->resume();
                same($fiber->getReturn(), in_array($operation, ['claim', 'renew'], true) ? null : false);
                same($store->pendingCount, 1);
                same($store->claim(1), null);
                same($store->acknowledge($current), true);
                same($store->pendingCount, 0);
            }
        },
        'a paused clock sample cannot resurrect an observed expiry without a replacement acquisition' => static function (): void {
            foreach (['claim', 'renew', 'release', 'acknowledge'] as $operation) {
                $clock = new SuspendingClock(at(10));
                $store = new MemoryStore($clock);
                $scheduler = new Scheduler($store, $clock);
                $scheduler->register(task('expiry', new OnceSchedule(at(10))), at(0));
                same($scheduler->tick()->staged, 1);
                $old = $store->claim(5);
                $clock->time = at(12);
                $clock->suspend = true;
                $fiber = new Fiber(static function () use ($store, $operation, $old): Delivery|bool|null {
                    return match ($operation) {
                        'claim' => $store->claim(5),
                        'renew' => $store->renew($old, 5),
                        'release' => $store->release($old),
                        'acknowledge' => $store->acknowledge($old),
                    };
                });
                $fiber->start();
                same($fiber->isSuspended(), true);
                $clock->time = at(15);
                same($store->acknowledge($old), false);
                $fiber->resume();
                $result = $fiber->getReturn();
                if ($operation === 'claim') {
                    same($result instanceof Delivery, true);
                    $current = $result;
                } else {
                    same($result, $operation === 'renew' ? null : false);
                    $current = $store->claim(5);
                }
                same($current->attempt, 2);
                same($current->leaseUntil->getTimestamp(), 20);
                same($current->occurrence->id, $old->occurrence->id);
                same($current->token === $old->token, false);
                same($store->acknowledge($current), true);
            }
        },
        'clock failure cannot quarantine or consume pending work or settle an active token' => static function (): void {
            $clock = new SuspendingClock(at(10));
            $store = new MemoryStore($clock, maxDeliveryAttempts: 1);
            $scheduler = new Scheduler($store, $clock);
            foreach (['a', 'b'] as $id) { $scheduler->register(task($id, new OnceSchedule(at(10))), at(0)); }
            same($scheduler->tick()->staged, 2);
            $a = $store->claim(5);
            $error = new \RuntimeException('clock unavailable');
            $clock->failure = $error;
            foreach ([static fn () => $store->claim(5), static fn () => $store->renew($a, 5), static fn () => $store->release($a), static fn () => $store->acknowledge($a)] as $op) {
                same(throws(\RuntimeException::class, $op), $error);
                same($store->pendingCount, 2);
                same($store->failedCount, 0);
            }
            $clock->time = at(15);
            same(throws(\RuntimeException::class, static fn () => $store->claim(5)), $error);
            same($store->failedCount, 0);
            $clock->failure = null;
            $b = $store->claim(5);
            same($b->attempt, 1);
            same($b->occurrence->taskId, 'b');
            same($store->acknowledge($b), true);
            same($store->claim(5), null);
            same($store->failure($a->occurrence->id)?->attempts, 1);
        },
        'process local store refuses cloning serialization and same generation replacement without effects' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $task = task('same', new OnceSchedule(at(10)));
            same($scheduler->register($task, at(0)), true);
            $before = $store->state('same');
            throws(\Error::class, static fn () => clone $store);
            throws(\LogicException::class, static fn () => serialize($store));
            throws(\LogicException::class, static fn () => $store->__unserialize([]));
            throws(InvalidArgumentException::class, static fn () => $store->replace('same', new ScheduleState($task, 0, at(10))));
            same($store->state('same'), $before);
            same($store->scheduleCount, 1);
            same($store->retiredCount, 0);
            same($scheduler->tick()->staged, 1);
            same($store->claim(10)?->occurrence->taskId, 'same');
        },
        'live non-overlap guard cannot be cloned or serialized into a phantom active lock' => static function (): void {
            $guard = new NonOverlappingDispatcher(new CallbackDispatcher(static function (): void { Fiber::suspend(); }));
            $run = new Occurrence(task('overlap', new OnceSchedule(at(0))), at(0));
            $fiber = new Fiber(static fn () => $guard->dispatch($run));
            $fiber->start();
            same($fiber->isSuspended(), true);
            throws(\Error::class, static fn () => clone $guard);
            $fiber->resume();
            same($fiber->isTerminated(), true);
            $idle = new NonOverlappingDispatcher(new Collector());
            throws(\LogicException::class, static fn () => serialize($idle));
            throws(\LogicException::class, static fn () => $idle->__unserialize([]));
            $idle->dispatch($run);
        },
        'failure default page is exactly one hundred and discard preserves the remaining sorted records' => static function (): void {
            $clock = new TestClock(at(10));
            $store = new MemoryStore($clock, maxDeliveryAttempts: 1);
            $scheduler = new Scheduler($store, $clock);
            for ($i = 0; $i < 101; ++$i) {
                $scheduler->register(task('failure:' . $i, new OnceSchedule(at(10))), at(0));
            }
            same($scheduler->tick(101)->staged, 101);
            $ids = [];
            for ($i = 0; $i < 101; ++$i) {
                $d = $store->claim(5);
                same($d !== null, true);
                $ids[] = $d->occurrence->id;
                same($store->release($d), true);
            }
            same($store->claim(5), null);
            same($store->failedCount, 101);
            sort($ids, SORT_STRING);
            $page = $store->failures();
            same(array_map(static fn ($f): string => $f->occurrence->id, $page), array_slice($ids, 0, 100));
            $tail = $store->failures($page[99]->occurrence->id);
            same(count($tail), 1);
            same($tail[0]->occurrence->id, $ids[100]);
            same($store->discard($page[0]), true);
            same($store->discard($tail[0]), true);
            same(array_map(static fn ($f): string => $f->occurrence->id, $store->failures()), array_slice($ids, 1, 99));
        },
        'composite nearest occurrence is independent of member order and handles epoch zero' => static function (): void {
            $members = [new OnceSchedule(at(0)), new OnceSchedule(at(10)), new DateListSchedule(), new OnceSchedule(at(20)), new OnceSchedule(at(30))];
            $orders = [$members, array_reverse($members), [$members[3], $members[1], $members[4], $members[0], $members[2]]];
            foreach ($orders as $order) {
                $schedule = new CompositeSchedule(...$order);
                foreach ([0, 1, 9, 10, 11, 19, 20, 21, 29, 30, 31] as $q) {
                    $prev = $next = null;
                    foreach ([0, 10, 20, 30] as $value) {
                        if ($value <= $q) { $prev = $value; }
                        else { $next = $value; break; }
                    }
                    same(ts($schedule->nextRunAfter(at($q))), $next);
                    same(ts($schedule->previousRunAtOrBefore(at($q))), $prev);
                }
            }
        },
        'calendar hour steps start at midnight and a named variadic exclusion preserves numeric list keys' => static function (): void {
            $s = new CronSchedule('0 */2 * * *');
            same(ts($s->previousRunAtOrBefore(at(0))), 0);
            same(ts($s->nextRunAfter(at(0))), 7200);
            same(ts($s->previousRunAtOrBefore(at(86399))), 79200);
            same(ts($s->nextRunAfter(at(86399))), 86400);
            $window = ExclusionWindow::instant(at(10));
            $excluded = new ExcludedSchedule(new IntervalSchedule(at(0), 1), named: $window);
            same(array_is_list($excluded->windows), true);
            same($excluded->windows[0], $window);
            same(ts($excluded->previousRunAtOrBefore(at(11))), 11);
            same(ts($excluded->previousRunAtOrBefore(at(10))), 9);
        },
        'cron distinguishes a bounded search failure from exhaustion at the epoch boundary' => static function (): void {
            // In the installed tzdb, Stockholm's extrapolated rule jumps from
            // 02 to 03 on the last Sunday of March. This schedule selects only
            // a missing minute; the wildcard step forces the DOM/DOW conjunction.
            $zone = new DateTimeZone('Europe/Stockholm');
            $s = new CronSchedule('30 2 25-31 MAR */7', $zone);
            throws(SearchLimitException::class, static fn () => $s->nextRunAfter(at('2100-01-01T00:00:00Z')));
            throws(SearchLimitException::class, static fn () => $s->previousRunAtOrBefore(at('2501-01-01T00:00:00Z')));
            same($s->nextRunAfter(at('9999-04-01T00:00:00Z')), null);
            $mapped = new CronSchedule('30 2 25-31 MAR */7', $zone, CronGapPolicy::AtTransition);
            $lastSunday = at('2100-03-31T01:00:00Z');
            $lastSunday = $lastSunday->modify('-' . $lastSunday->format('w') . ' days');
            same(ts($mapped->nextRunAfter(at('2100-01-01T00:00:00Z'))), ts($lastSunday));
        },
        'latest planner rejects a next occurrence equal to the sampled observation' => static function (): void {
            $bad = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return at(20); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return \Componenta\Scheduler\Tests\at(10); }
            };
            $state = new ScheduleState(task('bad', $bad, MissedRunPolicy::Latest), 0, at(10));
            throws(ScheduleContractException::class, static fn () => (new Planner())->plan($state, at(20), 1));
            // An equal cursor is illegal even if no occurrence is staged.
            throws(InvalidArgumentException::class, static fn () => new SchedulePlan($state, at(10), at(10), []));
        },
        'deadline overflow on release leaves the active claim intact' => static function (): void {
            $clock = new TestClock(Time::atMicroseconds(Time::MAX_MICROS - 2_000_000));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('end', new OnceSchedule(at(Time::MAX - 2))), at(0));
            same($scheduler->tick()->staged, 1);
            $d = $store->claim(1);
            same($d !== null, true);
            // Unlike claim/renew, release does not construct a Delivery, so a
            // missing overflow guard cannot be masked by a later constructor.
            throws(InvalidArgumentException::class, static fn () => $store->release($d, 3));
            same($store->acknowledge($d), true);
            same($store->pendingCount, 0);
        },
    ];
}
