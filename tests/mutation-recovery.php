<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CronSchedule, ExcludedSchedule, ExclusionWindow, IntervalSchedule, MemoryStore, MissedRunPolicy, OnceSchedule, Planner, ScheduleInterface, ScheduleState, Scheduler};
use Componenta\Scheduler\Exception\{InvalidScheduleException, ScheduleContractException, SearchLimitException};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function mutationRecoveryCases(): array
{
    return [
        'cron rejects invalid months even when restricted day predicates use OR' => static function (): void {
            // With both day fields restricted, calendar feasibility validation
            // is not a substitute for validating the month field itself.
            foreach (['0', '13', '0,1', '12,13', '0-1', '12-13'] as $month) {
                throws(InvalidScheduleException::class, static fn () => new CronSchedule("0 0 1 $month MON"));
            }
            // One valid list member must not hide a reversed range elsewhere.
            foreach (['20-10,30 * * * *', '0 20-10,5 * * *', '0 0 20-10,1 * *', '0 0 * DEC-JAN,MAR *', '0 0 * * FRI-MON,SUN'] as $expression) {
                throws(InvalidScheduleException::class, static fn () => new CronSchedule($expression));
            }
            $schedule = new CronSchedule('0 0 1 JAN,DEC MON');
            same(ts($schedule->nextRunAfter(at('2026-11-30T23:59:59Z'))), ts(at('2026-12-01T00:00:00Z')));
        },
        'direct registration rejects invalid initial revision or pause before mutation' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $t = task('registration', new OnceSchedule(at(10)));
            foreach ([new ScheduleState($t, 1, at(10)), new ScheduleState($t, 0, at(10), true)] as $invalid) {
                throws(InvalidArgumentException::class, static fn () => $store->register($invalid));
                same($store->state($t->id), null);
                same($store->scheduleCount, 0);
                same($store->due(at(10), 1), []);
            }
            same($scheduler->register($t, at(10)), true);
            $before = $store->state($t->id);
            throws(InvalidArgumentException::class, static fn () => $store->register(new ScheduleState($t, 1, at(10))));
            same($store->state($t->id), $before);
            same($scheduler->tick()->staged, 1);
        },
        'same generation replacement rejects before any schedule evaluation' => static function (): void {
            [, $store, $scheduler] = setup(10);
            same($scheduler->register(task('same', new OnceSchedule(at(10))), at(0)), true);
            $before = $store->state('same');
            $s = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw new RuntimeException('Unexpected forward evaluation'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { throw new RuntimeException('Unexpected backward evaluation'); }
            };
            throws(InvalidArgumentException::class, static fn () => $scheduler->replace('same', task('same', $s), at(10)));
            same($store->state('same'), $before);
            same($store->retiredCount, 0);
            same($store->pendingCount, 0);
        },
        'latest planner rejects earlier cursor before attempting forward lookup' => static function (): void {
            $s = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { throw new RuntimeException('Unexpected forward evaluation'); }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return \Componenta\Scheduler\Tests\at(9); }
            };
            $state = new ScheduleState(task('latest', $s, MissedRunPolicy::Latest), 0, at(10));
            throws(ScheduleContractException::class, static fn () => (new Planner())->plan($state, at(20), 1));
        },
        'positive inclusive registration does not require backward search' => static function (): void {
            // A valid directional provider can exhaust its backward search
            // budget while finding an immediate forward occurrence.
            $s = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return $after->getTimestamp() < 10 ? at(10) : null; }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { throw new SearchLimitException('Backward search limit'); }
            };
            [, $store, $scheduler] = setup(10);
            same($scheduler->register(task('forward', $s), at(10)), true);
            same(ts($store->state('forward')?->nextRun), 10);
            same($scheduler->tick()->staged, 1);
        },
        'zero-delay release at epoch zero remains immediately eligible' => static function (): void {
            [, $store, $scheduler] = setup(0);
            $scheduler->register(task('epoch', new OnceSchedule(at(0))), at(0));
            same($scheduler->tick()->staged, 1);
            $a = $store->claim(1);
            same($store->release($a), true);
            $b = $store->claim(1);
            same($b !== null, true);
            same($b->attempt, 2);
            same($b->occurrence->id, $a->occurrence->id);
            same($b->leaseUntil->format('U.u'), '1.000000');
            same($store->acknowledge($a), false);
            same($store->acknowledge($b), true);
        },
        'exclusion decorator advances across a whole interval within a bounded number of lookups' => static function (): void {
            $inner = new class implements ScheduleInterface {
                private int $lookups = 0;
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable {
                    if (++$this->lookups > 4) { throw new RuntimeException('Excessive exclusion lookups'); }
                    return at($after->getTimestamp() + 1);
                }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable {
                    if (++$this->lookups > 4) { throw new RuntimeException('Excessive exclusion lookups'); }
                    return $at;
                }
            };
            $s = new ExcludedSchedule($inner, new ExclusionWindow(at(1), at(1_000_000_000)));
            same(ts($s->previousRunAtOrBefore(at(1_000_000_000))), 0);
            same(ts($s->nextRunAfter(at(0))), 1_000_000_001);
        },
        'bounded conformance reports absent administration explicitly' => static function (): void {
            $factory = static function (): StoreFixture {
                $clock = new TestClock(at(1767225600));
                $store = new MemoryStore($clock, maxDeliveryAttempts: 2);
                return new StoreFixture($store, $store, static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; });
            };
            foreach (StoreConformance::boundedCases($factory) as $case) {
                $e = throws(RuntimeException::class, $case);
                same($e->getMessage(), 'Missing failure capability.');
            }
        },
    ];
}
