<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CallbackDispatcher, CompositeSchedule, CronFoldPolicy, CronGapPolicy, CronSchedule, DateListSchedule, Delivery, ExcludedSchedule, ExclusionWindow, FixedPublicationRetryPolicy, IntervalSchedule, MemoryStore, MissedRunPolicy, NonOverlappingDispatcher, Occurrence, OnceSchedule, OutboxPublisher, Planner, ScheduleInterface, ScheduleState, Scheduler};
use Componenta\Scheduler\Exception\{CapacityException, InvalidScheduleException, ScheduleContractException};
use Componenta\Scheduler\Internal\{IndexedMinHeap, PendingIndex, Time};
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** @return array<string, \Closure(): void> */
function mutationBoundaryCases(): array
{
    return [
        'cron validates the last possible day of every month and preserves OR semantics' => static function (): void {
            // Leap-year month lengths are independently supplied by the calendar.
            for ($month = 1; $month <= 12; ++$month) {
                $first = at(sprintf('2000-%02d-01T00:00:00Z', $month));
                $last = (int) $first->format('t');
                $expected = $first->setDate(2000, $month, $last);
                $valid = new CronSchedule("0 0 $last $month *");
                same(ts($valid->nextRunAfter($first)), ts($expected));
                same(ts($valid->previousRunAtOrBefore($expected)), ts($expected));
                foreach (['*', '*/2'] as $dow) {
                    $day = $last + 1;
                    throws(InvalidScheduleException::class, static fn () => new CronSchedule("0 0 $day $month $dow"));
                }
                // A restricted weekday makes an otherwise impossible DOM legal.
                if ($last < 31) {
                    $day = $last + 1;
                    $or = new CronSchedule("0 0 $day $month MON");
                    $monday = $first->format('N') === '1' ? $first : $first->modify('next monday');
                    same(ts($or->nextRunAfter($first->modify('-1 second'))), ts($monday));
                }
            }
            foreach (['0 24 * * *', '0 0 32 * *', '0 0 32 * MON', '0 0 * 13 *', '0 0 * * 8', '0 0 31 FEB *', '0 0 * * 6-2', '0 0 * DEC-JAN *'] as $expression) {
                throws(InvalidScheduleException::class, static fn () => new CronSchedule($expression));
            }
            same(ts((new CronSchedule(' @YEARLY '))->nextRunAfter(at('2026-03-01T00:00:00Z'))), ts(at('2027-01-01T00:00:00Z')));
            $unsorted = new CronSchedule('50,10,20,10 23,0 * DEC,JAN *');
            same(ts($unsorted->nextRunAfter(at('2026-01-01T00:00:00Z'))), ts(at('2026-01-01T00:10:00Z')));
            same(ts($unsorted->previousRunAtOrBefore(at('2026-01-01T23:59:59Z'))), ts(at('2026-01-01T23:50:00Z')));
        },
        'cron includes both sides of exact forward and backward search window boundaries' => static function (): void {
            $s = new CronSchedule('0 0 29 FEB *');
            $target = ts(at('2028-02-29T00:00:00Z'));
            $window = 32 * 86400;
            foreach ([-2, -1, 0, 1, 2] as $delta) {
                same(ts($s->nextRunAfter(at($target - $window + $delta))), $target);
                same(ts($s->previousRunAtOrBefore(at($target + $window + $delta))), $target);
            }
        },
        'cron fixed offsets and transition policies preserve exact UTC epoch endpoints' => static function (): void {
            foreach (CronGapPolicy::cases() as $gap) {
                foreach (CronFoldPolicy::cases() as $fold) {
                    // The last supported UTC second maps to local midnight.
                    $last = new CronSchedule('0 0 * * *', new DateTimeZone('+00:00:01'), $gap, $fold);
                    same(ts($last->nextRunAfter(at(Time::MAX - 1))), Time::MAX);
                    same(ts($last->previousRunAtOrBefore(at(Time::MAX))), Time::MAX);
                    same($last->nextRunAfter(at(Time::MAX)), null);
                    $first = new CronSchedule('0 19 31 DEC *', new DateTimeZone('-05:00'), $gap, $fold);
                    same(ts($first->previousRunAtOrBefore(at(0))), 0);
                    same(ts($first->previousRunAtOrBefore(at(1))), 0);
                    // A fixed-offset zone with a sub-minute negative offset has
                    // a wall time before the UTC epoch at query second zero.
                    $subMinute = new CronSchedule('0 0 * * *', new DateTimeZone('-00:00:59'), $gap, $fold);
                    same(ts($subMinute->nextRunAfter(at(0))), 59);
                    same($subMinute->previousRunAtOrBefore(at(0)), null);
                    same(ts($subMinute->previousRunAtOrBefore(at(59))), 59);
                }
            }
        },
        'schedule composition exposes canonical immutable bounds and list ordering' => static function (): void {
            $one = new OnceSchedule(at(10));
            $two = new OnceSchedule(at(20));
            $empty = new DateListSchedule();
            $composite = new CompositeSchedule($two, earlier: $one, empty: $empty);
            same($composite->schedules, [$two, $one, $empty]);
            same(array_is_list($composite->schedules), true);
            same(ts($composite->nextRunAfter(at(0))), 10);
            same(ts($composite->previousRunAtOrBefore(at(30))), 20);
            same($composite->previousRunAtOrBefore(at(9)), null);
            $bounded = new BoundedSchedule($composite, at(10)->setTimezone(new DateTimeZone('+05:00')), at(20));
            same($bounded->from?->format('U e'), '10 UTC');
            same($bounded->until?->format('U e'), '20 UTC');
            same((new BoundedSchedule($composite))->from, null);
            same((new BoundedSchedule($composite))->until, null);
            same((new BoundedSchedule($composite, from: at(10)))->until, null);
            same((new BoundedSchedule($composite, until: at(20)))->from, null);
            $w = ExclusionWindow::instant(at(10));
            $excluded = new ExcludedSchedule($composite, later: ExclusionWindow::instant(at(20)), earlier: $w);
            same(array_is_list($excluded->windows), true);
            same(ts($excluded->windows[0]->from), 10);
            same($excluded->nextRunAfter(at(0)), null);
            same($excluded->previousRunAtOrBefore(at(30)), null);
            $never = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw new \RuntimeException('Unexpected delegation at exhausted epoch'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { throw new \RuntimeException('Unexpected delegation'); }
            };
            same((new ExcludedSchedule($never))->nextRunAfter(at(Time::MAX)), null);
            // Capacity is measured before normalization, and the exact boundary is allowed.
            $full = new ExcludedSchedule($composite, ...array_fill(0, 10000, $w));
            same(count($full->windows), 1);
            throws(InvalidArgumentException::class, static fn () => new ExcludedSchedule($composite, ...array_fill(0, 10001, $w)));
        },
        'time conversion and interval arithmetic are exact at both epoch ends' => static function (): void {
            foreach ([0, 1, 999999, 1000000, Time::MAX_MICROS - 1, Time::MAX_MICROS] as $micros) {
                $date = Time::atMicroseconds($micros);
                same(Time::microseconds($date), $micros);
                same($date->format('e'), 'UTC');
            }
            foreach ([-1, Time::MAX_MICROS + 1] as $bad) {
                throws(InvalidArgumentException::class, static fn () => Time::atMicroseconds($bad));
            }
            foreach ([-1, Time::MAX + 1] as $bad) {
                throws(InvalidArgumentException::class, static fn () => Time::at($bad));
            }
            $s = new IntervalSchedule(at(Time::MAX - 20), 10);
            same(ts($s->nextRunAfter(at(Time::MAX - 1))), Time::MAX);
            same(ts($s->previousRunAtOrBefore(at(Time::MAX))), Time::MAX);
            same($s->nextRunAfter(at(Time::MAX)), null);
            $s = new IntervalSchedule(at(Time::MAX - 20), 11);
            same($s->nextRunAfter(at(Time::MAX - 9)), null);
            same(ts($s->previousRunAtOrBefore(at(Time::MAX))), Time::MAX - 9);
            $bad = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return at('1970-01-01T00:00:10.1Z'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return \Componenta\Scheduler\Tests\at(-1); }
            };
            $error = throws(ScheduleContractException::class, static fn () => Time::next($bad, 0));
            same($error->getPrevious() instanceof InvalidArgumentException, true);
            $error = throws(ScheduleContractException::class, static fn () => Time::previous($bad, 10));
            same($error->getPrevious() instanceof InvalidArgumentException, true);
        },
        'scheduler default limits independently bound schedule count and per-task catch-up' => static function (): void {
            [$clock, $store, $scheduler] = setup(100, 200);
            for ($i = 0; $i < 101; ++$i) {
                $scheduler->register(task(sprintf('task:%03d', $i), new OnceSchedule(at(100))), at(0));
            }
            same($scheduler->tick()->examined, 100);
            same($store->pendingCount, 100);
            same($scheduler->tick()->staged, 1);
            [$clock, $store, $scheduler] = setup(100, 200);
            $scheduler->register(task('many', new IntervalSchedule(at(0), 1)), at(0));
            same($scheduler->tick()->staged, 100);
            same(ts($store->state('many')?->nextRun), 100);
            same($scheduler->tick()->staged, 1);
        },
        'memory store default capacities are exact and retired slots cannot be reused' => static function (): void {
            $clock = new TestClock(at(10000));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            for ($i = 0; $i < 10000; ++$i) {
                same($scheduler->register(task('r:' . $i, new OnceSchedule(at(10000))), at(0)), true);
            }
            throws(CapacityException::class, static fn () => $scheduler->register(task('overflow', new OnceSchedule(at(10000))), at(0)));
            for ($i = 0; $i < 10000; ++$i) {
                same($scheduler->retire('r:' . $i), \Componenta\Scheduler\RetirementResult::Retired);
            }
            same($store->retiredCount, 10000);
            same($store->scheduleCount, 0);
            same($scheduler->register(task('capacity', new IntervalSchedule(at(0), 1)), at(0)), true);
            same($scheduler->retire('capacity'), \Componenta\Scheduler\RetirementResult::Capacity);
            for ($i = 0; $i < 10; ++$i) {
                same($scheduler->tick(1, 1000)->staged, 1000);
            }
            same($store->pendingCount, 10000);
            same($scheduler->tick(1, 1)->capacityBlocked, 1);
            $d = $store->claim(1);
            same($d !== null, true);
            same($store->acknowledge($d), true);
            same($scheduler->tick(1, 1)->staged, 1);
        },
        'delivery and publisher honor default and exact maximum lease and retry boundaries' => static function (): void {
            [$clock, $store, $scheduler] = setup(0);
            $scheduler->register(task('lease', new OnceSchedule(at(0))), at(0));
            $scheduler->tick();
            $occurrence = new Occurrence(task('lease', new OnceSchedule(at(0))), at(0));
            $d = new Delivery($occurrence, 'token', at(0));
            same($d->attempt, 1);
            same($d->leaseUntil->format('U.u e'), '0.000000 UTC');
            $error = new \RuntimeException('dispatch failed');
            $dispatcher = new CallbackDispatcher(static function () use ($error): void { throw $error; });
            $publisher = new OutboxPublisher($store, $dispatcher);
            same(throws(\RuntimeException::class, $publisher->publishOne(...)), $error);
            $clock->time = at(59);
            same($store->claim(1), null);
            $clock->time = at(60);
            $d = $store->claim(1);
            same($d?->attempt, 2);
            same($store->release($d), true);
            new OutboxPublisher($store, $dispatcher, 1);
            $publisher = new OutboxPublisher($store, $dispatcher, 604800, new FixedPublicationRetryPolicy(604800));
            same(throws(\RuntimeException::class, $publisher->publishOne(...)), $error);
            $clock->time = at(60 + 604799);
            same($store->claim(1), null);
            $clock->time = at(60 + 604800);
            same($store->claim(1)?->attempt, 4);
        },
        'maximum microsecond lease deadline is valid but overflow cannot consume another claim' => static function (): void {
            $clock = new TestClock(Time::atMicroseconds(Time::MAX_MICROS - 1_000_000));
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('end', new OnceSchedule(at(Time::MAX - 1))), at(0));
            $scheduler->tick();
            throws(InvalidArgumentException::class, static fn () => $store->claim(2));
            $d = $store->claim(1);
            same($d?->attempt, 1);
            same(Time::microseconds($d->leaseUntil), Time::MAX_MICROS);
            same($store->renew($d, 1)?->token, $d->token);
            $clock->time = Time::atMicroseconds(Time::MAX_MICROS - 1);
            throws(InvalidArgumentException::class, static fn () => $store->renew($d, 1));
            same($store->acknowledge($d), true);
            same($store->pendingCount, 0);
        },
        'non-overlap guard is scoped to the task rather than the dispatcher instance' => static function (): void {
            $one = new Occurrence(task('one', new OnceSchedule(at(0))), at(0));
            $two = new Occurrence(task('two', new OnceSchedule(at(0))), at(0));
            $seen = [];
            $guard = null;
            $guard = new NonOverlappingDispatcher(new CallbackDispatcher(static function (Occurrence $run) use (&$guard, &$seen, $one, $two): void {
                $seen[] = $run->taskId;
                if ($run === $one) {
                    $guard->dispatch($two);
                }
            }));
            $guard->dispatch($one);
            same($seen, ['one', 'two']);
        },
        'heap empty limits and root removal and readiness moves preserve the ordered set' => static function (): void {
            $h = new IndexedMinHeap();
            $h->set('a', 1);
            $h->set('b', 2);
            same($h->prefix(2, 0), []);
            $h->remove('a');
            same($h->prefix(2, 2), ['b']);
            $h->remove('missing');
            $h->remove('b');
            same($h->prefix(2, 2), []);
            $p = new PendingIndex();
            $p->append('a', 10);
            $p->append('b', 0);
            same(iterator_to_array($p->eligible(0), false), ['b']);
            $p->update('a', 0);
            $p->update('b', 20);
            same(iterator_to_array($p->eligible(0), false), ['a']);
            $p->remove('a');
            same(iterator_to_array($p->eligible(10), false), []);
            same(iterator_to_array($p->eligible(20), false), ['b']);
        },
    ];
}
