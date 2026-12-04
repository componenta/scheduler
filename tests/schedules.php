<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, CronSchedule, DateListSchedule, IntervalSchedule, MissedRunPolicy, ScheduleInterface};
use Componenta\Scheduler\Exception\ScheduleContractException;
use DateTimeImmutable;
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function scheduleCases(): array
{
    return [
        'date list normalizes distinct instants and searches both directions' => static function (): void {
            $schedule = new DateListSchedule(at(20), at(0), at('1970-01-01T01:00:20+01:00'), at(10), at(253402300799));
            same(array_map(ts(...), $schedule->instants), [0, 10, 20, 253402300799]);
            same($schedule->instants[0]->getTimezone()->getName(), 'UTC');
            same(ts($schedule->nextRunAfter(at(0))), 10);
            same(ts($schedule->nextRunAfter(at('1970-01-01T00:00:10.999999Z'))), 20);
            same(ts($schedule->previousRunAtOrBefore(at('1970-01-01T00:00:09.999999Z'))), 0);
            same(ts($schedule->previousRunAtOrBefore(at(20))), 20);
            same($schedule->nextRunAfter(at(253402300799)), null);
            same(ts($schedule->previousRunAtOrBefore(at(253402300799))), 253402300799);
            $empty = new DateListSchedule();
            same($empty->instants, []);
            same($empty->nextRunAfter(at(0)), null);
            same($empty->previousRunAtOrBefore(at(253402300799)), null);
        },
        'date list rejects out-of-domain, fractional and excessive inputs' => static function (): void {
            throws(\InvalidArgumentException::class, static fn () => new DateListSchedule(at(-1)));
            throws(\InvalidArgumentException::class, static fn () => new DateListSchedule(at('1970-01-01T00:00:00.000001Z')));
            throws(\InvalidArgumentException::class, static fn () => new DateListSchedule(...array_fill(0, 10001, at(1))));
            $schedule = new DateListSchedule(...array_fill(0, 10000, at(1)));
            same(count($schedule->instants), 1);
            throws(\InvalidArgumentException::class, static fn () => $schedule->nextRunAfter(at(-1)));
        },
        'bounded schedule includes both endpoints without inventing off-grid runs' => static function (): void {
            $schedule = new BoundedSchedule(new IntervalSchedule(at(0), 10), from: at(20), until: at(40));
            same(ts($schedule->nextRunAfter(at(0))), 20);
            same(ts($schedule->previousRunAtOrBefore(at(20))), 20);
            same($schedule->previousRunAtOrBefore(at(19)), null);
            same(ts($schedule->nextRunAfter(at('1970-01-01T00:00:39.999999Z'))), 40);
            same($schedule->nextRunAfter(at(40)), null);
            same(ts($schedule->previousRunAtOrBefore(at(200))), 40);
            $empty = new BoundedSchedule(new IntervalSchedule(at(0), 10), at(21), at(29));
            same($empty->nextRunAfter(at(0)), null);
            same($empty->previousRunAtOrBefore(at(100)), null);
            $single = new BoundedSchedule(new IntervalSchedule(at(0), 10), at(0), at(0));
            same(ts($single->previousRunAtOrBefore(at(0))), 0);
            same($single->nextRunAfter(at(0)), null);
            $unbounded = new BoundedSchedule(new IntervalSchedule(at(0), 10));
            same(ts($unbounded->nextRunAfter(at(1))), 10);
            same(ts($unbounded->previousRunAtOrBefore(at(1))), 0);
            $lower = new BoundedSchedule(new IntervalSchedule(at(0), 10), from: at(21));
            same(ts($lower->nextRunAfter(at(0))), 30);
            $upper = new BoundedSchedule(new IntervalSchedule(at(0), 10), until: at(21));
            same(ts($upper->previousRunAtOrBefore(at(100))), 20);
            throws(\InvalidArgumentException::class, static fn () => new BoundedSchedule(new DateListSchedule(), at(20), at(10)));
            throws(\InvalidArgumentException::class, static fn () => new BoundedSchedule(new DateListSchedule(), at('1970-01-01T00:00:01.1Z')));
        },
        'bounded schedule avoids collaborator calls for provably empty directions' => static function (): void {
            $bad = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw new \RuntimeException('called next'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { throw new \RuntimeException('called previous'); }
            };
            $schedule = new BoundedSchedule($bad, at(20), at(40));
            same($schedule->nextRunAfter(at(40)), null);
            same($schedule->previousRunAtOrBefore(at(19)), null);
            throws(\RuntimeException::class, static fn () => $schedule->nextRunAfter(at(20)));
            throws(\RuntimeException::class, static fn () => $schedule->previousRunAtOrBefore(at(40)));
            $invalid = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return $after; }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at->modify('+1 second'); }
            };
            $schedule = new BoundedSchedule($invalid, at(20), at(40));
            throws(ScheduleContractException::class, static fn () => $schedule->nextRunAfter(at(20)));
            throws(ScheduleContractException::class, static fn () => $schedule->previousRunAtOrBefore(at(40)));
        },
        'bounded cron distinguishes folded wall time occurrences by absolute instant' => static function (): void {
            $cron = new CronSchedule('30 2 * * *', new DateTimeZone('Europe/Stockholm'));
            $first = at('2026-10-25T00:30:00Z'); $second = at('2026-10-25T01:30:00Z');
            $schedule = new BoundedSchedule($cron, $first, $second);
            same(ts($schedule->nextRunAfter($first)), ts($second));
            same(ts($schedule->previousRunAtOrBefore(at('2026-10-25T01:29:59Z'))), ts($first));
            same($schedule->nextRunAfter($second), null);
            $schedule = new BoundedSchedule($cron, $second, $second);
            same(ts($schedule->nextRunAfter($first)), ts($second));
            same($schedule->previousRunAtOrBefore($first), null);
        },
        'finite bounded schedule composes with the planner and exhausts deterministically' => static function (): void {
            [, $store, $scheduler] = setup(100);
            $inner = new CompositeSchedule(new DateListSchedule(at(10), at(20), at(50)), new IntervalSchedule(at(0), 10));
            $schedule = new BoundedSchedule($inner, at(15), at(50));
            same($scheduler->register(task('finite', $schedule), at(0)), true);
            same($scheduler->tick(1, 2)->staged, 2);
            same($scheduler->tick(1, 2)->staged, 2);
            same($scheduler->tick(1, 2)->staged, 0);
            same($store->state('finite')?->nextRun, null);
            $actual = [];
            while (($delivery = $store->claim(10)) !== null) { $actual[] = ts($delivery->occurrence->scheduledAt); $store->acknowledge($delivery); }
            same($actual, [20, 30, 40, 50]);
            $scheduler->register(task('latest', $schedule, MissedRunPolicy::Latest), at(0));
            same($scheduler->tick()->staged, 1);
            same(ts($store->claim(10)?->occurrence->scheduledAt), 50);
        },
        'finite and bounded schedules match linear scan for 3000 independent query pairs' => static function (): void {
            mt_srand(205521);
            for ($n = 0; $n < 500; ++$n) {
                $raw = [];
                $length = mt_rand(0, 30);
                for ($i = 0; $i < $length; ++$i) { $raw[] = mt_rand(0, 100); }
                $from = mt_rand(0, 100); $until = mt_rand($from, 100);
                $finite = new DateListSchedule(...array_map(at(...), $raw));
                $bounded = new BoundedSchedule($finite, at($from), at($until));
                for ($q = 0; $q < 3; ++$q) {
                    $query = mt_rand(0, 110);
                    foreach ([$finite, $bounded] as $idx => $schedule) {
                        $previous = $next = null;
                        foreach ($raw as $value) {
                            if ($idx === 1 && ($value < $from || $value > $until)) { continue; }
                            if ($value <= $query && ($previous === null || $value > $previous)) { $previous = $value; }
                            if ($value > $query && ($next === null || $value < $next)) { $next = $value; }
                        }
                        same(ts($schedule->nextRunAfter(at($query))), $next);
                        same(ts($schedule->previousRunAtOrBefore(at($query))), $previous);
                    }
                }
            }
        },
    ];
}
