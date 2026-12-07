<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\{CommitResult, Delivery, MemoryStore, Occurrence, OnceSchedule, RegistrationStatus, ScheduleState};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use RuntimeException;

/** Isolated authority; faults alter only public observations or settlement outcomes. */
function conditionalFaultFixture(?callable $alter = null, ?callable $pause = null): StoreFixture
{
    $clock = new TestClock(at(1767225500));
    $store = new MemoryStore($clock);
    $port = new StoreFaultProbe($store, $alter);
    $conditional = new ConditionalPauseProbe(
        $store,
        $pause === null ? static fn (MemoryStore $s, ScheduleState $state): bool => $s->pauseIfCurrent($state) : Closure::fromCallable($pause),
        $port,
    );
    return new StoreFixture($conditional, $port, static function (DateTimeImmutable $time) use ($clock): void {
        $clock->time = $time;
    }, $port);
}

/** @return array<string, Closure(): void> */
function conditionalPauseFaultCases(): array
{
    $first = 'store: conditional pause fences stale plans and preserves staged work';
    $second = 'store: conditional pause rejects foreign retired and exhausted snapshots';
    $revision = static fn (ScheduleState $state): ScheduleState => new ScheduleState($state->task, $state->revision + 1, $state->nextRun, $state->paused);
    $wrongPayload = static fn (Delivery $d): Delivery => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, payload: 'corrupted'), $d->token, $d->leaseUntil, $d->attempt);
    $ghostState = static fn (): ScheduleState => new ScheduleState(task('ghost', new OnceSchedule(at(1767225600))), 0, at(1767225600));
    $ghostDelivery = static fn (): Delivery => new Delivery(new Occurrence($ghostState()->task, at(1767225600)), 'ghost-token', at(1767225610));
    // The authority index distinguishes the main store from the independent store.
    $faults = [
        $first => [
            [1, 'due', 1, static fn () => [$ghostState()], 'Conditional pause left work due.'],
            [1, 'commit', 2, static fn () => CommitResult::Committed, 'Pre-pause plan was accepted.'],
            [1, 'state', 4, $revision, 'Rejected pause changed state.'],
            [1, 'state', 5, $revision, 'Resume changed the definition or cursor.'],
            [1, 'state', 6, $revision, 'Rejected stale pause changed the resumed snapshot.'],
            [1, 'commit', 3, static fn () => CommitResult::Committed, 'Pre-pause plan was accepted after resume.'],
            [1, 'claim', 1, $wrongPayload, 'Conditional pause changed staged work.'],
            [1, 'acknowledge', 1, static fn () => false, 'Acknowledgement failed.'],
            [1, 'claim', 3, $ghostDelivery, 'Conditional pause lost or invented staged work.'],
        ],
        $second => [
            [1, 'state', 2, $revision, 'Rejected foreign pause changed state.'],
            [2, 'state', 2, $revision, 'Foreign authority changed.'],
            [1, 'status', 1, static fn () => RegistrationStatus::Registered, 'Rejected pause reserved a missing ID.'],
            [1, 'state', 4, $revision, 'Rejected exhausted pause changed state.'],
            [1, 'status', 2, static fn () => RegistrationStatus::Registered, 'Rejected pause revived a retired generation.'],
            [1, 'state', 5, $ghostState, 'Rejected pause revived a retired generation.'],
            [1, 'claim', 1, $wrongPayload, 'Rejected pause changed staged work.'],
            [1, 'acknowledge', 1, static fn () => false, 'Rejected pause left extra staged work.'],
            [1, 'claim', 2, $ghostDelivery, 'Rejected pause left extra staged work.'],
        ],
    ];
    $cases = [];
    foreach ($faults as $scenario => $group) {
        $cases['fault detection: conditional pause observations: ' . $scenario] = static function () use ($scenario, $group): void {
            foreach ($group as [$authority, $method, $ordinal, $corrupt, $diagnostic]) {
                $created = 0;
                $applied = false;
                $fresh = static function () use (&$created, $authority, $method, $ordinal, $corrupt, &$applied): StoreFixture {
                    if (++$created !== $authority) {
                        return conditionalFaultFixture();
                    }
                    return conditionalFaultFixture(static function (string $name, int $call, mixed $result) use ($method, $ordinal, $corrupt, &$applied): mixed {
                        if ($name !== $method || $call !== $ordinal) { return $result; }
                        $applied = true;
                        return $corrupt($result);
                    });
                };
                $case = StoreConformance::conditionalPauseCases($fresh)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($applied, true);
            }
        };
    }
    $cases['fault detection: conditional pause rejects each independent stale snapshot'] = static function () use ($first, $second): void {
        foreach ([
            [$first, 3, 'Already paused snapshot was accepted.'],
            [$first, 4, 'Pre-pause snapshot was accepted after resume.'],
            [$first, 5, 'Paused snapshot was accepted after resume.'],
            [$second, 2, 'Missing snapshot was accepted.'],
            [$second, 3, 'Exhausted snapshot was accepted.'],
            [$second, 4, 'Retired snapshot was accepted.'],
        ] as [$scenario, $ordinal, $diagnostic]) {
            $created = $calls = 0;
            $applied = false;
            $fresh = static function () use (&$created, &$calls, $ordinal, &$applied): StoreFixture {
                if (++$created !== 1) { return conditionalFaultFixture(); }
                return conditionalFaultFixture(pause: static function (MemoryStore $store, ScheduleState $state) use (&$calls, $ordinal, &$applied): bool {
                    if (++$calls === $ordinal) {
                        $applied = true;
                        return true;
                    }
                    return $store->pauseIfCurrent($state);
                });
            };
            $case = StoreConformance::conditionalPauseCases($fresh)[$scenario];
            same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
            same($applied, true);
        }
    };
    $cases['conditional pause conformance rejects fixtures without the declared capability'] = static function () use ($first, $second): void {
        $cases = StoreConformance::conditionalPauseCases(static fn (): StoreFixture => faultFixture('core'));
        foreach ([$first, $second] as $name) {
            same(throws(RuntimeException::class, $cases[$name])->getMessage(), 'Missing conditional pause capability.');
        }
    };
    return $cases;
}
