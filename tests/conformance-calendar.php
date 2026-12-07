<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CommitResult, CompositeSchedule, CronFoldPolicy, CronGapPolicy, CronSchedule, DateListSchedule, Delivery, ExcludedSchedule, ExclusionWindow, ScheduleInterface, ScheduledTask, ScheduleState};
use DateTimeImmutable;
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
        'calendar profile rejects corrupt public observations at every lifecycle transition' => static function () use ($scenario): void {
            $wrongRevision = static fn (ScheduleState $state): ScheduleState => new ScheduleState($state->task, $state->revision + 1, $state->nextRun, $state->paused);
            $wrongSchedule = static function (ScheduleState $state): ScheduleState {
                $task = $state->task;
                return new ScheduleState(
                    new ScheduledTask($task->id, $task->handler, $task->payload, new DateListSchedule(), $task->missedRunPolicy, $task->graceSeconds),
                    $state->revision,
                    $state->nextRun,
                    $state->paused,
                );
            };
            $faults = [
                ['register', 1, static fn () => false, 'Calendar registration failed.'],
                ['due', 1, static fn (array $states): array => [$states[0], $states[0]], 'Calendar due snapshot changed definition.'],
                ['due', 1, static fn (array $states): array => [$wrongRevision($states[0])], 'Calendar due snapshot changed definition.'],
                ['due', 1, static fn (array $states): array => [$wrongSchedule($states[0])], 'Calendar due snapshot changed definition.'],
                ['setPaused', 1, static fn () => false, 'Calendar pause failed.'],
                ['state', 2, $wrongRevision, 'Calendar pause changed definition.'],
                ['state', 2, $wrongSchedule, 'Calendar pause changed definition.'],
                ['setPaused', 2, static fn () => false, 'Calendar resume failed.'],
                ['state', 3, $wrongRevision, 'Calendar resume changed definition.'],
                ['state', 3, $wrongSchedule, 'Calendar resume changed definition.'],
                ['commit', 1, static fn () => CommitResult::Conflict, 'Calendar staging failed.'],
                ['state', 4, $wrongRevision, 'Calendar advancement changed definition.'],
                ['state', 4, $wrongSchedule, 'Calendar advancement changed definition.'],
                ['claim', 1, static fn (Delivery $d): Delivery => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, payload: 'corrupted'), $d->token, $d->leaseUntil, $d->attempt), 'Calendar staging changed occurrence identity or content.'],
                ['acknowledge', 1, static fn () => false, 'Calendar acknowledgement failed.'],
            ];
            // Replaying the first acquired record as an extra observation must
            // fail even when every legitimate occurrence has been acknowledged.
            $first = null;
            $faults[] = ['claim', 7, static function () use (&$first): Delivery {
                return $first ?? throw new RuntimeException('Negative control had no acquisition.');
            }, 'Calendar staging lost or invented work.'];
            foreach ($faults as [$method, $ordinal, $corrupt, $diagnostic]) {
                $first = null;
                $applied = false;
                $fixture = faultFixture('core', static function (string $name, int $call, mixed $result) use ($method, $ordinal, $corrupt, &$first, &$applied): mixed {
                    if ($name === 'claim' && $call === 1 && $result instanceof Delivery) {
                        $first = $result;
                    }
                    if ($name !== $method || $call !== $ordinal) { return $result; }
                    $applied = true;
                    return $corrupt($result);
                });
                $case = StoreConformance::calendarCases(static fn (): StoreFixture => $fixture)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
        'calendar profile detects a defect confined to one lookup direction or a fractional boundary' => static function () use ($scenario): void {
            $runs = array_map(at(...), [
                '2026-03-28T01:30:00Z',
                '2026-03-29T01:00:00Z',
                '2026-03-29T04:00:00Z',
                '2026-10-25T01:30:00Z',
                '2026-10-25T02:00:00Z',
                '2026-10-26T01:30:00Z',
            ]);
            $queries = [[true, $runs[0]->modify('-1 microsecond')]];
            foreach ($runs as $i => $run) {
                $queries[] = [false, $run];
                if ($i > 0) {
                    $queries[] = [false, $run->modify('-1 microsecond')];
                    $queries[] = [true, $runs[$i - 1]];
                }
            }
            foreach ($queries as [$forward, $instant]) {
                $applied = false;
                $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result) use ($forward, $instant, &$applied): mixed {
                    if ($method !== 'state' || $ordinal !== 1) { return $result; }
                    $applied = true;
                    $task = $result->task;
                    // Reconstruct a schedule that differs only at one legal
                    // public query. Correct set membership at exact seconds
                    // does not imply correct nearest-neighbour queries.
                    $schedule = new class($task->schedule, $forward, $instant) implements ScheduleInterface {
                        public function __construct(private ScheduleInterface $inner, private bool $forward, private DateTimeImmutable $instant) {}
                        public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
                        {
                            return $this->forward && $after == $this->instant ? null : $this->inner->nextRunAfter($after);
                        }
                        public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
                        {
                            return !$this->forward && $at == $this->instant ? null : $this->inner->previousRunAtOrBefore($at);
                        }
                    };
                    return new ScheduleState(
                        new ScheduledTask($task->id, $task->handler, $task->payload, $schedule, $task->missedRunPolicy, $task->graceSeconds),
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
