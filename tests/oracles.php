<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CronSchedule, IntervalSchedule, MemoryStore, MissedRunPolicy, ScheduleInterface};
use DateTimeImmutable;
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function oracleCases(): array
{
    return [
        'interval enumeration oracle: 2400 query pairs' => static function (): void {
            mt_srand(741903);
            for ($i = 0; $i < 2400; ++$i) {
                $anchor = mt_rand(0, 1000);
                $step = mt_rand(1, 200);
                $query = mt_rand(0, 4000);
                $expectedNext = $anchor;
                $expectedPrevious = null;
                // Independent iterative enumeration, no division formula.
                while ($expectedNext <= $query) {
                    $expectedPrevious = $expectedNext;
                    $expectedNext += $step;
                }
                $schedule = new IntervalSchedule(at($anchor), $step);
                same(ts($schedule->nextRunAfter(at($query))), $expectedNext);
                same(ts($schedule->previousRunAtOrBefore(at($query))), $expectedPrevious);
            }
        },
        'cron UTC minute enumeration oracle: 480 query pairs' => static function (): void {
            mt_srand(452934);
            // Fixed independently stated predicates (no use of the cron parser).
            $patterns = [
                ['*/17 * * * *', static fn (int $m, int $h, int $d, int $w): bool => in_array($m, [0, 17, 34, 51], true)],
                ['5,35 0,1,2,12,23 * * *', static fn (int $m, int $h, int $d, int $w): bool => in_array($m, [5, 35], true) && in_array($h, [0, 1, 2, 12, 23], true)],
                ['0 12 * * MON,WED,FRI', static fn (int $m, int $h, int $d, int $w): bool => $m === 0 && $h === 12 && in_array($w, [1, 3, 5], true)],
                ['15 7 1,15 * SUN', static fn (int $m, int $h, int $d, int $w): bool => $m === 15 && $h === 7 && (in_array($d, [1, 15], true) || $w === 0)],
                ['*/30 1-3 * * *', static fn (int $m, int $h, int $d, int $w): bool => in_array($m, [0, 30], true) && $h >= 1 && $h <= 3],
                ['0 0 */2 * */2', static fn (int $m, int $h, int $d, int $w): bool => $m === 0 && $h === 0 && $d % 2 === 1 && $w % 2 === 0],
            ];
            $zones = ['UTC', 'Europe/Stockholm', 'America/New_York', 'Australia/Lord_Howe', 'Asia/Kathmandu', 'Pacific/Chatham', 'Africa/Casablanca', 'America/Sao_Paulo'];
            foreach ($zones as $name) {
                $zone = new DateTimeZone($name);
                $queries = [
                    at('2026-03-29 00:45:17Z')->getTimestamp(), at('2026-10-25 01:15:00Z')->getTimestamp(),
                    at('2026-03-08 06:55:00Z')->getTimestamp(), at('2026-11-01 06:15:00Z')->getTimestamp(),
                    at('2026-04-04 15:10:01Z')->getTimestamp(), at('2026-10-03 15:28:00Z')->getTimestamp(),
                ];
                for ($i = 0; $i < 4; ++$i) { $queries[] = mt_rand(1672531200, 1924991999); }
                foreach ($patterns as [$expression, $predicate]) {
                    $schedule = new CronSchedule($expression, $zone);
                    foreach ($queries as $query) {
                        $start = intdiv($query, 60) * 60;
                        foreach ([true, false] as $forward) {
                            $candidate = $forward ? $start + 60 : $start;
                            $expected = null;
                            // Scan real UTC instants; only modern whole-minute offset zones used.
                            for ($n = 0; $n <= 15 * 1440; ++$n) {
                                $local = at($candidate)->setTimezone($zone);
                                if ($predicate((int) $local->format('i'), (int) $local->format('G'), (int) $local->format('j'), (int) $local->format('w'))) {
                                    $expected = $candidate; break;
                                }
                                $candidate += $forward ? 60 : -60;
                            }
                            if ($expected === null) { throw new \RuntimeException('Oracle bound exceeded: ' . $expression); }
                            $actual = $forward ? $schedule->nextRunAfter(at($query)) : $schedule->previousRunAtOrBefore(at($query));
                            if (ts($actual) !== $expected) { throw new \RuntimeException("Cron mismatch $expression $name $query direction=" . (int) $forward . ' expected=' . $expected . ' actual=' . var_export(ts($actual), true)); }
                        }
                    }
                }
            }
        },
        'scheduler state model: 750 randomized complete traces' => static function (): void {
            mt_srand(887303);
            for ($i = 0; $i < 750; ++$i) {
                $anchor = mt_rand(0, 30);
                $start = mt_rand(0, 50);
                $now = mt_rand(0, 250);
                $period = mt_rand(1, 25);
                $limit = mt_rand(1, 10);
                $policy = MissedRunPolicy::cases()[$i % 3];
                $grace = $policy === MissedRunPolicy::Skip ? mt_rand(0, 60) : null;
                $expected = [];
                $next = $anchor;
                while ($next < $start) { $next += $period; }
                while ($next <= $now) {
                    if ($policy !== MissedRunPolicy::Skip || $now - $next <= $grace) { $expected[] = $next; }
                    $next += $period;
                }
                if ($policy === MissedRunPolicy::Latest && $expected !== []) { $expected = [$expected[count($expected) - 1]]; }
                [$clock, $store, $scheduler] = setup($now, 1000);
                same($scheduler->register(task('model', new IntervalSchedule(at($anchor), $period), $policy, $grace), at($start)), true);
                $staged = 0;
                for ($j = 0; $j < 300; ++$j) {
                    $report = $scheduler->tick(1, $limit);
                    $staged += $report->staged;
                    if ($report->examined === 0) { break; }
                }
                if ($j === 300) { throw new \RuntimeException('Scheduler failed to advance within model budget.'); }
                same(ts($store->state('model')?->nextRun), $next);
                same($staged, count($expected));
                $actual = []; $ids = [];
                while (($delivery = $store->claim(10)) !== null) {
                    $actual[] = ts($delivery->occurrence->scheduledAt);
                    $ids[] = $delivery->occurrence->id;
                    same($store->acknowledge($delivery), true);
                }
                same($actual, $expected);
                same(count(array_unique($ids)), count($ids));
                same($scheduler->tick()->staged, 0);
            }
        },
        'fiber interleaving proves stale plans cannot duplicate staging' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $s = new class implements ScheduleInterface {
                public bool $suspend = false;
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable {
                    if ($this->suspend) { $this->suspend = false; \Fiber::suspend(); }
                    return $after->getTimestamp() < 10 ? at(10) : null;
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at->getTimestamp() >= 10 ? \Componenta\Scheduler\Tests\at(10) : null; }
            };
            $scheduler->register(task('fiber', $s), at(0));
            $s->suspend = true;
            $first = new \Fiber(static fn () => $scheduler->tick());
            $first->start(); same($first->isSuspended(), true);
            same($scheduler->tick()->staged, 1);
            $first->resume(); same($first->getReturn()->conflicts, 1);
            same($store->pendingCount, 1);
        },
        'cron epoch endpoints, explicit offsets and numeric task IDs' => static function (): void {
            $s = new CronSchedule('* * * * *');
            same(ts($s->previousRunAtOrBefore(at(0))), 0);
            same(ts($s->previousRunAtOrBefore(at(253402300799))), 253402300740);
            same($s->nextRunAfter(at(253402300799)), null);
            $s = CronSchedule::daily(0, 0, new DateTimeZone('+05:45'));
            same(ts($s->nextRunAfter(at('2026-12-01 00:00Z'))), ts(at('2026-12-01 18:15Z')));
            [, $store, $scheduler] = setup(100);
            foreach (['01','1','10','2'] as $id) { $scheduler->register(task($id, new \Componenta\Scheduler\OnceSchedule(at(100))), at(0)); }
            same(array_map(static fn ($state) => $state->task->id, $store->due(at(100), 4)), ['01','1','10','2']);
        },
    ];
}
