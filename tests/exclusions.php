<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, CronSchedule, DateListSchedule, ExcludedSchedule, ExclusionWindow, IntervalSchedule, MissedRunPolicy, ScheduleInterface};
use Componenta\Scheduler\Exception\ScheduleContractException;
use DateTimeImmutable;
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function exclusionCases(): array
{
    return [
        'exclusion windows normalize exact instants and reject malformed bounds' => static function (): void {
            $window = new ExclusionWindow(at('2026-01-01 01:00+01:00'), at('2026-01-01 03:00+02:00'));
            same($window->from->format('Y-m-d H:i:s e'), '2026-01-01 00:00:00 UTC');
            same($window->until->format('Y-m-d H:i:s e'), '2026-01-01 01:00:00 UTC');
            same(ts(ExclusionWindow::instant(at(0))->until), 0);
            throws(\InvalidArgumentException::class, static fn () => new ExclusionWindow(at(2), at(1)));
            throws(\InvalidArgumentException::class, static fn () => ExclusionWindow::instant(at('1970-01-01 00:00:00.1Z')));
            throws(\InvalidArgumentException::class, static fn () => ExclusionWindow::instant(at(-1)));
        },
        'exclusions sort merge overlapping and adjacent windows without bridging holes' => static function (): void {
            $s = new ExcludedSchedule(new IntervalSchedule(at(0), 1),
                new ExclusionWindow(at(20), at(25)),
                new ExclusionWindow(at(5), at(10)),
                new ExclusionWindow(at(11), at(15)),
                ExclusionWindow::instant(at(9)),
                new ExclusionWindow(at(22), at(30)),
                ExclusionWindow::instant(at(17)),
            );
            same(array_map(static fn (ExclusionWindow $w) => [ts($w->from), ts($w->until)], $s->windows), [[5,15],[17,17],[20,30]]);
            foreach ([[4,16,4],[5,16,4],[15,16,4],[16,18,16],[17,18,16],[19,31,19],[20,31,19],[30,31,19],[31,32,31]] as [$query,$next,$previous]) {
                same(ts($s->nextRunAfter(at($query))), $next);
                same(ts($s->previousRunAtOrBefore(at($query))), $previous);
            }
        },
        'large excluded windows jump directly without enumeration or phase drift' => static function (): void {
            $inner = new class implements ScheduleInterface {
                public int $calls = 0;
                private IntervalSchedule $schedule;
                public function __construct() { $this->schedule = new IntervalSchedule(at(0), 3); }
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { ++$this->calls; return $this->schedule->nextRunAfter($after); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { ++$this->calls; return $this->schedule->previousRunAtOrBefore($at); }
            };
            $s = new ExcludedSchedule($inner, new ExclusionWindow(at(10), at(1_000_000_000)));
            same(ts($s->nextRunAfter(at(9))), 1_000_000_002);
            same($inner->calls, 2);
            same(ts($s->previousRunAtOrBefore(at(1_000_000_002))), 1_000_000_002);
            same(ts($s->previousRunAtOrBefore(at(1_000_000_001))), 9);
            same($inner->calls, 5);
            same(ts($s->nextRunAfter(at(10))), 1_000_000_002);
            same($inner->calls, 6);
        },
        'epoch endpoints and completely excluded domain do not call the wrapped schedule' => static function (): void {
            $inner = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw new \RuntimeException('Unexpected delegation'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { throw new \RuntimeException('Unexpected delegation'); }
            };
            $s = new ExcludedSchedule($inner, new ExclusionWindow(at(0), at(253402300799)));
            same($s->nextRunAfter(at(0)), null);
            same($s->previousRunAtOrBefore(at(253402300799)), null);
            same($s->previousRunAtOrBefore(at(0)), null);
            same($s->nextRunAfter(at(253402300799)), null);
            $s = new ExcludedSchedule(new IntervalSchedule(at(0), 1), ExclusionWindow::instant(at(0)), ExclusionWindow::instant(at(253402300799)));
            same(ts($s->nextRunAfter(at(0))), 1);
            same($s->previousRunAtOrBefore(at(0)), null);
            same($s->nextRunAfter(at(253402300798)), null);
            same(ts($s->previousRunAtOrBefore(at(253402300799))), 253402300798);
        },
        'empty exclusions preserve valid schedules and invalid extension responses are rejected' => static function (): void {
            $s = new ExcludedSchedule(new DateListSchedule(at(1), at(3)));
            same($s->windows, []);
            same(ts($s->nextRunAfter(at('1970-01-01T00:00:01.999999Z'))), 3);
            same(ts($s->previousRunAtOrBefore(at('1970-01-01T00:00:01.999999Z'))), 1);
            $bad = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return $after; }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at->modify('+1 second'); }
            };
            $s = new ExcludedSchedule($bad);
            throws(ScheduleContractException::class, static fn () => $s->nextRunAfter(at(1)));
            throws(ScheduleContractException::class, static fn () => $s->previousRunAtOrBefore(at(1)));
            $w = ExclusionWindow::instant(at(1));
            throws(\InvalidArgumentException::class, static fn () => ExcludedSchedule::fromIterable($s, array_fill(0, ExcludedSchedule::DEFAULT_MAX_INPUTS + 1, $w)));
        },
        'absolute exclusions distinguish folded instants and compose with scheduler' => static function (): void {
            $first = ts(at('2026-10-25 00:30Z'));
            $second = ts(at('2026-10-25 01:30Z'));
            $cron = CronSchedule::daily(2, 30, new DateTimeZone('Europe/Stockholm'));
            $s = new BoundedSchedule(new ExcludedSchedule(new CompositeSchedule($cron, new DateListSchedule(at($first))), ExclusionWindow::instant(at($first))), at($first), at($second));
            same(ts($s->nextRunAfter(at($first - 1))), $second);
            same($s->previousRunAtOrBefore(at($second - 1)), null);
            [, $store, $scheduler] = setup($second);
            $scheduler->register(task('excluded', $s, MissedRunPolicy::CatchUp), at($first));
            same($scheduler->tick()->staged, 1);
            same($scheduler->tick()->staged, 0);
            same(ts($store->claim(10)?->occurrence->scheduledAt), $second);
            same($store->state('excluded')?->nextRun, null);
        },
        'exclusion schedules match independent finite-set subtraction for 3000 query pairs' => static function (): void {
            mt_srand(70921);
            for ($i = 0; $i < 300; ++$i) {
                $dates = []; $windows = []; $expected = [];
                for ($j = 0, $count = mt_rand(0, 60); $j < $count; ++$j) {
                    $value = mt_rand(0, 200); $dates[] = at($value); $expected[$value] = true;
                }
                for ($j = 0, $count = mt_rand(0, 20); $j < $count; ++$j) {
                    $left = mt_rand(0, 200); $right = min(200, $left + mt_rand(0, 20));
                    $windows[] = new ExclusionWindow(at($left), at($right));
                    // Independent set removal, no range normalization or binary search.
                    for ($k = $left; $k <= $right; ++$k) { unset($expected[$k]); }
                }
                ksort($expected, SORT_NUMERIC);
                $s = new ExcludedSchedule(new DateListSchedule(...$dates), ...$windows);
                for ($j = 0; $j < 10; ++$j) {
                    $query = mt_rand(0, 200); $next = $previous = null;
                    foreach ($expected as $instant => $_) {
                        if ($instant <= $query) { $previous = $instant; }
                        else { $next = $instant; break; }
                    }
                    same(ts($s->nextRunAfter(at($query))), $next);
                    same(ts($s->previousRunAtOrBefore(at($query))), $previous);
                }
            }
        },
    ];
}
