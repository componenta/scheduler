<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{DateListSchedule, ScheduledTask, ScheduleState};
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
            foreach ($faults as $dates) {
                // Use a finite, independent set of instants to simulate the
                // behavior of a codec that reconstructed the wrong recurrence.
                $broken = new DateListSchedule(...array_map(at(...), $dates));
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
