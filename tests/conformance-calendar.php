<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, CronFoldPolicy, CronGapPolicy, CronSchedule, DateListSchedule, ExcludedSchedule, ExclusionWindow, ScheduledTask, ScheduleState};
use DateTimeZone;
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use RuntimeException;

/** @return array<string, \Closure(): void> */
function calendarConformanceCases(): array
{
    $scenario = 'store: complex calendar definition and DST policies survive storage';
    return array_merge(StoreConformance::calendarCases(static fn (): StoreFixture => faultFixture('core')), [
        'calendar profile rejects codecs losing offset policies, bounds, exclusions or manual dates' => static function () use ($scenario): void {
            $expected = [
                '2026-03-28T01:30:00Z',
                '2026-03-29T01:00:00Z',
                '2026-03-29T04:00:00Z',
                '2026-10-25T01:30:00Z',
                '2026-10-25T02:00:00Z',
                '2026-10-26T01:30:00Z',
            ];
            $faults = [
                array_values(array_diff($expected, ['2026-03-29T01:00:00Z'])),
                [...array_values(array_diff($expected, ['2026-10-25T01:30:00Z'])), '2026-10-25T00:30:00Z'],
                [...$expected, '2026-03-30T00:30:00Z'],
                [...$expected, '2026-10-24T00:30:00Z'],
                [...$expected, '2026-10-27T01:30:00Z'],
                array_values(array_diff($expected, ['2026-03-29T04:00:00Z'])),
            ];
            // Exercise actual alternative offset policies as well as independent
            // literal sets. A coincident manual date must not mask either error.
            $schedules = array_map(static fn (array $dates): DateListSchedule => new DateListSchedule(...array_map(at(...), $dates)), $faults);
            foreach ([[CronGapPolicy::Skip, CronFoldPolicy::Later], [CronGapPolicy::AtTransition, CronFoldPolicy::Earlier], [CronGapPolicy::AtTransition, CronFoldPolicy::Both]] as [$gap, $fold]) {
                $cron = new CronSchedule('30 2 * * *', new DateTimeZone('Europe/Stockholm'), $gap, $fold);
                $schedules[] = new ExcludedSchedule(
                    new CompositeSchedule(
                        new BoundedSchedule($cron, at('2026-03-28T00:00:00Z'), at('2026-03-30T23:59:59Z')),
                        new BoundedSchedule($cron, at('2026-10-24T00:00:00Z'), at('2026-10-26T23:59:59Z')),
                        new DateListSchedule(at('2026-03-28T01:30:00Z'), at('2026-03-29T04:00:00Z'), at('2026-10-25T02:00:00Z')),
                    ),
                    ExclusionWindow::instant(at('2026-03-30T00:30:00Z')),
                    ExclusionWindow::instant(at('2026-10-24T00:30:00Z')),
                );
            }
            foreach ($schedules as $broken) {
                $applied = false;
                $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result) use ($broken, &$applied): mixed {
                    if ($method !== 'state' || $ordinal !== 1) { return $result; }
                    $applied = true;
                    $task = $result->task;
                    return new ScheduleState(
                        new ScheduledTask($task->id, $task->handler, $task->payload, $broken, $task->missedRunPolicy, $task->graceSeconds),
                        $result->revision,
                        $result->nextRun,
                        $result->paused,
                    );
                });
                $case = StoreConformance::calendarCases(static fn (): StoreFixture => $fixture)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), 'Calendar registration changed definition.');
                same($applied, true);
            }
        },
    ]);
}
