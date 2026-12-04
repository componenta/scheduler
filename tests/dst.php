<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CronSchedule, CronGapPolicy, CronFoldPolicy, MissedRunPolicy};
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function dstCases(): array
{
    return [
        'DST fold policies select absolute earlier, later, both or neither' => static function (): void {
            $zone = new DateTimeZone('Europe/Stockholm');
            $first = ts(at('2026-10-25 00:30Z'));
            $second = ts(at('2026-10-25 01:30Z'));
            $before = ts(at('2026-10-24 00:30Z'));
            $after = ts(at('2026-10-26 01:30Z'));
            foreach ([
                [CronFoldPolicy::Both, $first, $second, $second, $first],
                [CronFoldPolicy::Earlier, $first, $after, $first, $first],
                [CronFoldPolicy::Later, $second, $second, $second, $before],
                [CronFoldPolicy::Skip, $after, $after, $before, $before],
            ] as [$policy, $n1, $n2, $p1, $p2]) {
                $s = CronSchedule::daily(2, 30, $zone, foldPolicy: $policy);
                same(ts($s->nextRunAfter(at($first - 1))), $n1);
                same(ts($s->nextRunAfter(at($first))), $n2);
                same(ts($s->previousRunAtOrBefore(at($second))), $p1);
                same(ts($s->previousRunAtOrBefore(at($second - 1))), $p2);
            }
        },
        'DST gaps can collapse missing times at transition and deduplicate natural runs' => static function (): void {
            $zone = new DateTimeZone('Europe/Stockholm');
            $transition = ts(at('2026-03-29 01:00Z'));
            $s = new CronSchedule('0,15,30,45 2,3 * * *', $zone, gapPolicy: CronGapPolicy::AtTransition);
            same(ts($s->nextRunAfter(at($transition - 1))), $transition);
            same(ts($s->nextRunAfter(at($transition))), $transition + 900);
            same(ts($s->previousRunAtOrBefore(at($transition))), $transition);
            same(ts($s->previousRunAtOrBefore(at($transition - 1))), ts(at('2026-03-28 02:45Z')));
            $s = CronSchedule::daily(2, 30, $zone, gapPolicy: CronGapPolicy::AtTransition);
            same(ts($s->nextRunAfter(at($transition - 1))), $transition);
            same(ts($s->previousRunAtOrBefore(at($transition))), $transition);
            same(ts($s->nextRunAfter(at($transition))), ts(at('2026-03-30 00:30Z')));
            same(ts($s->previousRunAtOrBefore(at('2026-03-29 01:00:00.500000Z'))), $transition);
            $default = CronSchedule::daily(2, 30, $zone);
            same(ts($default->nextRunAfter(at($transition - 1))), ts(at('2026-03-30 00:30Z')));
        },
        'non-hour and date-line offset changes obey the same policies' => static function (): void {
            $zone = new DateTimeZone('Australia/Lord_Howe');
            $fold = CronSchedule::daily(1, 45, $zone, foldPolicy: CronFoldPolicy::Later);
            same(ts($fold->nextRunAfter(at('2026-04-04 14:44:59Z'))), ts(at('2026-04-04 15:15Z')));
            same(ts($fold->previousRunAtOrBefore(at('2026-04-04 15:14:59Z'))), ts(at('2026-04-03 14:45Z')));
            $gap = CronSchedule::daily(2, 15, $zone, gapPolicy: CronGapPolicy::AtTransition);
            same(ts($gap->nextRunAfter(at('2026-10-03 15:29:59Z'))), ts(at('2026-10-03 15:30Z')));
            $apia = CronSchedule::daily(12, 0, new DateTimeZone('Pacific/Apia'), gapPolicy: CronGapPolicy::AtTransition);
            same(ts($apia->nextRunAfter(at('2011-12-30 09:59:59Z'))), ts(at('2011-12-30 10:00Z')));
            same(ts($apia->previousRunAtOrBefore(at('2011-12-30 10:00Z'))), ts(at('2011-12-30 10:00Z')));
            same(ts($apia->nextRunAfter(at('2011-12-30 10:00Z'))), ts(at('2011-12-30 22:00Z')));
        },
        'a historical fractional-minute offset gap can fire on a UTC second other than zero' => static function (): void {
            $zone = new DateTimeZone('Africa/Monrovia');
            $s = CronSchedule::daily(0, 30, $zone, gapPolicy: CronGapPolicy::AtTransition);
            $t = ts(at('1972-01-07 00:44:30Z'));
            same(ts($s->nextRunAfter(at($t - 1))), $t);
            same(ts($s->previousRunAtOrBefore(at($t))), $t);
            same(ts($s->nextRunAfter(at($t))), ts(at('1972-01-08 00:30Z')));
        },
        'gap handling respects calendar conditions on missing local date' => static function (): void {
            $zone = new DateTimeZone('Pacific/Apia');
            $s = CronSchedule::monthly(30, 12, 0, $zone, gapPolicy: CronGapPolicy::AtTransition);
            same(ts($s->nextRunAfter(at('2011-12-30 09:59:59Z'))), ts(at('2011-12-30 10:00Z')));
            $s = CronSchedule::monthly(31, 12, 0, $zone, gapPolicy: CronGapPolicy::AtTransition);
            same(ts($s->nextRunAfter(at('2011-12-30 09:59:59Z'))), ts(at('2011-12-30 22:00Z')));
            $s = CronSchedule::weekly(5, 12, 0, $zone, gapPolicy: CronGapPolicy::AtTransition);
            same(ts($s->nextRunAfter(at('2011-12-30 09:59:59Z'))), ts(at('2011-12-30 10:00Z')));
        },
        'fixed offsets and epoch limits are independent of DST policy' => static function (): void {
            foreach (CronGapPolicy::cases() as $gap) {
                foreach (CronFoldPolicy::cases() as $fold) {
                    $s = new CronSchedule('* * * * *', new DateTimeZone('UTC'), $gap, $fold);
                    same(ts($s->previousRunAtOrBefore(at(0))), 0);
                    same(ts($s->nextRunAfter(at(0))), 60);
                    same($s->nextRunAfter(at(253402300799)), null);
                    same(ts($s->previousRunAtOrBefore(at(253402300799))), 253402300740);
                    $s = CronSchedule::daily(0, 0, new DateTimeZone('+05:45'), $gap, $fold);
                    same(ts($s->nextRunAfter(at('2026-12-01 00:00Z'))), ts(at('2026-12-01 18:15Z')));
                }
            }
        },
        'planner stages one stable occurrence when a gap and a natural run coincide' => static function (): void {
            $t = ts(at('2026-03-29 01:00Z'));
            [, $store, $scheduler] = setup($t);
            $s = new CronSchedule('0,30 2,3 * * *', new DateTimeZone('Europe/Stockholm'), CronGapPolicy::AtTransition);
            $scheduler->register(task('dst', $s, MissedRunPolicy::CatchUp), at($t));
            same($scheduler->tick()->staged, 1);
            same($scheduler->tick()->staged, 0);
            same(ts($store->claim(10)?->occurrence->scheduledAt), $t);
            same(ts($store->state('dst')?->nextRun), $t + 1800);
        },
        'DST policy search agrees with independent minute enumeration near 10 transitions' => static function (): void {
            $events = [
                ['Europe/Stockholm', '2026-03-29 01:00Z'],
                ['Europe/Stockholm', '2026-10-25 01:00Z'],
                ['America/New_York', '2026-03-08 07:00Z'],
                ['America/New_York', '2026-11-01 06:00Z'],
                ['Australia/Lord_Howe', '2026-04-04 15:00Z'],
                ['Australia/Lord_Howe', '2026-10-03 15:30Z'],
                ['Pacific/Apia', '2011-12-30 10:00Z'],
                ['Pacific/Chatham', '2026-04-04 14:00Z'],
                ['Africa/Casablanca', '2026-02-15 02:00Z'],
                ['Africa/Casablanca', '2026-03-22 02:00Z'],
            ];
            $matches = static fn (int $wall): bool => in_array((int) gmdate('G', $wall), [0,1,2,3,4,5,12], true)
                && (int) gmdate('i', $wall) % 15 === 0;
            foreach ($events as [$name, $date]) {
                $zone = new DateTimeZone($name);
                $center = ts(at($date));
                $wallToUtc = [];
                $jumps = [];
                $previous = null;
                // Enumerate actual instants and record their local labels without
                // reading the transition table or using the production search.
                for ($utc = $center - 4 * 86400; $utc <= $center + 4 * 86400; $utc += 60) {
                    $local = at($utc)->setTimezone($zone);
                    $wall = $utc + $local->getOffset();
                    if ($matches($wall)) {
                        $wallToUtc[$wall][] = $utc;
                    }
                    if ($previous !== null && $wall > $previous + 60) {
                        for ($missing = $previous + 60; $missing < $wall; $missing += 60) {
                            if ($matches($missing)) {
                                $jumps[$utc][] = $missing;
                            }
                        }
                    }
                    $previous = $wall;
                }
                foreach (CronGapPolicy::cases() as $gap) {
                    foreach (CronFoldPolicy::cases() as $fold) {
                        $expected = [];
                        foreach ($wallToUtc as $representations) {
                            if (count($representations) === 1 || $fold === CronFoldPolicy::Both) {
                                foreach ($representations as $instant) { $expected[$instant] = true; }
                            } elseif ($fold === CronFoldPolicy::Earlier) {
                                $expected[min($representations)] = true;
                            } elseif ($fold === CronFoldPolicy::Later) {
                                $expected[max($representations)] = true;
                            }
                        }
                        if ($gap === CronGapPolicy::AtTransition) {
                            foreach ($jumps as $instant => $missingTimes) {
                                foreach ($missingTimes as $missing) {
                                    if (!isset($wallToUtc[$missing])) { $expected[$instant] = true; break; }
                                }
                            }
                        }
                        ksort($expected, SORT_NUMERIC);
                        $s = new CronSchedule('*/15 0-5,12 * * *', $zone, $gap, $fold);
                        foreach ([-86400,-7201,-3601,-1800,-61,-1,0,1,60,1800,3601,86400] as $delta) {
                            $query = $center + $delta;
                            $previous = $next = null;
                            foreach ($expected as $instant => $_) {
                                if ($instant <= $query) { $previous = $instant; }
                                else { $next = $instant; break; }
                            }
                            if ($previous === null || $next === null) { throw new \RuntimeException('Oracle range exhausted.'); }
                            same(ts($s->nextRunAfter(at($query))), $next);
                            same(ts($s->previousRunAtOrBefore(at($query))), $previous);
                        }
                    }
                }
            }
        },
    ];
}
