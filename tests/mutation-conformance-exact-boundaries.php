<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, FailedOccurrence, OnceSchedule, ScheduledTask, ScheduleInterface, ScheduleState};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function conformanceExactBoundaryCases(): array
{
    return [
        'core store conformance accepts adapters at the documented minimum capacity' => static function (): void {
            $fresh = static function (): StoreFixture {
                $clock = new TestClock(at(1767225500));
                $store = new \Componenta\Scheduler\MemoryStore(
                    $clock,
                    outboxCapacity: 3,
                    retiredCapacity: 2,
                    maxDeliveryAttempts: 3,
                );
                return new StoreFixture(
                    $store,
                    $store,
                    static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; },
                    $store,
                );
            };
            $cases = StoreConformance::coreCases($fresh);
            same(count($cases) > 0, true);
            foreach ($cases as $case) {
                $case();
            }
        },
        'conformance detects acceptance of each exact first invalid duration' => static function (): void {
            foreach ([
                ['claim', 0, 0, null],
                ['claim', 0, 604801, null],
                ['renew', 1, 0, null],
                ['renew', 1, 604801, null],
                ['release', 1, -1, false],
                ['release', 1, 604801, false],
            ] as [$target, $arg, $invalid, $accepted]) {
                $applied = false;
                $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result, array $args) use ($target, $arg, $invalid, $accepted, &$applied): mixed {
                    if ($method === $target && ($args[$arg] ?? null) === $invalid) {
                        $applied = true;
                        return $accepted;
                    }
                    return $result;
                });
                $case = StoreConformance::coreCases(static fn (): StoreFixture => $fixture)['store: invalid lease arguments do not settle an occurrence'];
                same(throws(RuntimeException::class, $case)->getMessage(), 'Invalid argument was accepted.');
                same($applied, true);
            }
        },
        'conformance detects acquisition exactly one microsecond before expiry or deferred eligibility' => static function (): void {
            foreach ([
                ['store: lease expiry and fencing', '1767225605.899999', 'Lease was shortened.'],
                ['store: renewal and delayed release', '1767225612.499999', 'Delayed release became ready too early.'],
            ] as [$scenario, $boundary, $diagnostic]) {
                $time = null;
                $previous = null;
                $applied = false;
                $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result) use (&$time, &$previous, $boundary, &$applied): mixed {
                    if ($method !== 'claim') { return $result; }
                    if ($result instanceof Delivery) { $previous = $result; }
                    if ($result === null && $time?->format('U.u') === $boundary) {
                        $applied = true;
                        return $previous ?? throw new RuntimeException('Negative control had no acquisition.');
                    }
                    return $result;
                });
                $wrapped = new StoreFixture($fixture->schedules, $fixture->outbox, static function (DateTimeImmutable $instant) use ($fixture, &$time): void {
                    $time = $instant;
                    $fixture->setTime($instant);
                }, $fixture->failures);
                $case = StoreConformance::coreCases(static fn (): StoreFixture => $wrapped)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
        'conformance detects due snapshots exposed exactly one second before their cursor' => static function (): void {
            foreach ([
                ['store: due ordering and pause', 1767225599, 'Future work is not due.'],
                ['store: registration definition survives lifecycle transitions', 1767225609, 'Definition became due too early.'],
            ] as [$scenario, $boundary, $diagnostic]) {
                $applied = false;
                $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result, array $args) use ($boundary, &$applied): mixed {
                    if ($method === 'due' && $args[0]->getTimestamp() === $boundary && $result === []) {
                        $applied = true;
                        $instant = at($boundary + 1);
                        return [new ScheduleState(task('early', new OnceSchedule($instant)), 0, $instant)];
                    }
                    return $result;
                });
                $case = StoreConformance::coreCases(static fn (): StoreFixture => $fixture)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
        'conformance detects token reuse across occurrences and each earlier delivery cycle' => static function (): void {
            foreach ([
                ['core', 'store: lease ownership is scoped to the occurrence and actual deadline', 2, 1, 'Acquisitions must have distinct identities.'],
                ['core', 'store: third acquisition fences every previous token', 2, 1, 'Incorrect second acquisition.'],
                ['core', 'store: third acquisition fences every previous token', 3, 2, 'Acquisition reused a previous token.'],
                ['bounded', 'store: exhausted attempts and fenced recovery', 5, 1, 'Redrive reused a prior acquisition token.'],
                ['bounded', 'store: exhausted attempts and fenced recovery', 5, 2, 'Redrive reused a prior acquisition token.'],
            ] as [$profile, $scenario, $target, $source, $diagnostic]) {
                $tokens = [];
                $applied = false;
                $fixture = faultFixture($profile, static function (string $method, int $ordinal, mixed $result) use ($target, $source, &$tokens, &$applied): mixed {
                    if ($method !== 'claim' || !$result instanceof Delivery) { return $result; }
                    $tokens[$ordinal] = $result->token;
                    if ($ordinal !== $target) { return $result; }
                    $applied = true;
                    return new Delivery($result->occurrence, $tokens[$source], $result->leaseUntil, $result->attempt);
                });
                $case = faultProfile($profile, static fn (): StoreFixture => $fixture)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        },
        'conformance rejects identical failure generations on separate occurrence pages' => static function (): void {
            $firstId = null;
            $applied = false;
            $fixture = faultFixture('bounded', static function (string $method, int $ordinal, mixed $result) use (&$firstId, &$applied): mixed {
                if ($method === 'failures' && $ordinal === 1) {
                    $firstId = $result[0]->failureId;
                }
                if ($method === 'failures' && $ordinal === 2) {
                    $applied = true;
                    $record = $result[0];
                    return [new FailedOccurrence($record->occurrence, $firstId, $record->attempts, $record->failedAt)];
                }
                return $result;
            });
            $case = StoreConformance::boundedCases(static fn (): StoreFixture => $fixture)['store: failure pages are bounded and strictly ordered'];
            same(throws(RuntimeException::class, $case)->getMessage(), 'Distinct failures share an identity.');
            same($applied, true);
        },
        'definition conformance observes every documented sample in both directions' => static function (): void {
            foreach ([0, 9, 10, 16, 19, 24] as $offset) {
                foreach ([true, false] as $forward) {
                    $query = 1767225600 + $offset;
                    $applied = false;
                    $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result) use ($query, $forward, &$applied): mixed {
                        if ($method !== 'state' || $ordinal !== 1) { return $result; }
                        $applied = true;
                        $task = $result->task;
                        $schedule = new class($task->schedule, $query, $forward) implements ScheduleInterface {
                            public function __construct(private ScheduleInterface $inner, private int $query, private bool $forward) {}
                            public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
                            {
                                $actual = $this->inner->nextRunAfter($after);
                                if (!$this->forward || $after->getTimestamp() !== $this->query) { return $actual; }
                                return $actual === null ? at($this->query + 1) : null;
                            }
                            public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
                            {
                                $actual = $this->inner->previousRunAtOrBefore($at);
                                if ($this->forward || $at->getTimestamp() !== $this->query) { return $actual; }
                                return $actual === null ? \Componenta\Scheduler\Tests\at($this->query) : null;
                            }
                        };
                        $changed = new ScheduledTask($task->id, $task->handler, $task->payload, $schedule, $task->missedRunPolicy, $task->graceSeconds);
                        return new ScheduleState($changed, $result->revision, $result->nextRun, $result->paused);
                    });
                    $case = StoreConformance::coreCases(static fn (): StoreFixture => $fixture)['store: registration definition survives lifecycle transitions'];
                    same(throws(RuntimeException::class, $case)->getMessage(), 'Registration snapshot changed.');
                    same($applied, true);
                }
            }
        },
    ];
}
