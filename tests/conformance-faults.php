<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\{CommitResult, Delivery, FailedOccurrence, FailedOutboxStoreInterface, IntervalSchedule, MemoryStore, MissedRunPolicy, Occurrence, OnceSchedule, OutboxStoreInterface, RegistrationStatus, ReplacementResult, RetirementResult, ScheduleInterface, SchedulePlan, ScheduleState, ScheduleStoreInterface, ScheduledTask};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Test-only fault injector: one public interaction can return an incorrect observation. */
final class StoreFaultProbe implements ScheduleStoreInterface, OutboxStoreInterface, FailedOutboxStoreInterface
{
    /** @var array<string, int> */
    private array $calls = [];
    private Closure $alter;

    public function __construct(private MemoryStore $store, ?callable $alter = null)
    {
        $this->alter = $alter === null ? static fn (string $method, int $ordinal, mixed $result): mixed => $result : Closure::fromCallable($alter);
    }

    private function call(string $method, mixed ...$arguments): mixed
    {
        $ordinal = $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
        try {
            $actual = $this->store->{$method}(...$arguments);
        } catch (Throwable $failure) {
            $actual = $failure;
        }
        $result = ($this->alter)($method, $ordinal, $actual, $arguments);
        if ($result instanceof Throwable) {
            throw $result;
        }
        return $result;
    }

    public function register(ScheduleState $initial): bool { return $this->call(__FUNCTION__, $initial); }
    public function state(string $taskId): ?ScheduleState { return $this->call(__FUNCTION__, $taskId); }
    public function status(string $taskId): RegistrationStatus { return $this->call(__FUNCTION__, $taskId); }
    public function retire(string $taskId): RetirementResult { return $this->call(__FUNCTION__, $taskId); }
    public function replace(string $taskId, ScheduleState $initial): ReplacementResult { return $this->call(__FUNCTION__, $taskId, $initial); }
    public function setPaused(string $taskId, bool $paused): bool { return $this->call(__FUNCTION__, $taskId, $paused); }
    public function due(DateTimeImmutable $at, int $limit): array { return $this->call(__FUNCTION__, $at, $limit); }
    public function commit(SchedulePlan $plan): CommitResult { return $this->call(__FUNCTION__, $plan); }
    public function claim(int $leaseSeconds): ?Delivery { return $this->call(__FUNCTION__, $leaseSeconds); }
    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery { return $this->call(__FUNCTION__, $delivery, $leaseSeconds); }
    public function acknowledge(Delivery $delivery): bool { return $this->call(__FUNCTION__, $delivery); }
    public function release(Delivery $delivery, int $delaySeconds = 0): bool { return $this->call(__FUNCTION__, $delivery, $delaySeconds); }
    public function failure(string $occurrenceId): ?FailedOccurrence { return $this->call(__FUNCTION__, $occurrenceId); }
    public function failures(?string $afterId = null, int $limit = 100): array { return $this->call(__FUNCTION__, $afterId, $limit); }
    public function redrive(FailedOccurrence $failure): bool { return $this->call(__FUNCTION__, $failure); }
    public function discard(FailedOccurrence $failure): bool { return $this->call(__FUNCTION__, $failure); }
}

function faultFixture(string $profile, ?callable $alter = null): StoreFixture
{
    // Deliberately not the conformance suite's initial instant. The fixture
    // must establish its clock before performing any time-sensitive operation.
    $clock = new TestClock(at(1767225500));
    $capacity = $profile === 'capacity' ? 1 : 100;
    $store = new MemoryStore($clock, outboxCapacity: $capacity, retiredCapacity: $capacity, maxDeliveryAttempts: $profile === 'bounded' ? 2 : null);
    $probe = new StoreFaultProbe($store, $alter);
    return new StoreFixture($probe, $probe, static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; }, $probe);
}

/** @return array<string, Closure(): void> */
function faultProfile(string $profile, callable $fresh): array
{
    return match ($profile) {
        'core' => StoreConformance::coreCases($fresh),
        'bounded' => StoreConformance::boundedCases($fresh),
        'capacity' => StoreConformance::capacityCases($fresh),
        default => throw new InvalidArgumentException('Unknown test profile.'),
    };
}

/** A valid-looking but incorrect occurrence, with a different logical task. */
function wrongOccurrence(Occurrence $original, string $id = 'wrong', ?string $handler = null, ?string $payload = null): Occurrence
{
    return new Occurrence(new ScheduledTask($id, $handler ?? $original->handler, $payload ?? $original->payload, new OnceSchedule($original->scheduledAt)), $original->scheduledAt);
}

/** Test-only view of a schedule: equivalent in another timezone, or corrupt one direction. */
function scheduleView(ScheduleState $state, ?string $missingDirection = null): ScheduleState
{
    $task = $state->task;
    $view = new class($task->schedule, $missingDirection) implements ScheduleInterface {
        public function __construct(private ScheduleInterface $inner, private ?string $missingDirection) {}
        public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable
        {
            return $this->missingDirection === 'next' ? null : $this->inner->nextRunAfter($after)?->setTimezone(new \DateTimeZone('+05:45'));
        }
        public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
        {
            return $this->missingDirection === 'previous' ? null : $this->inner->previousRunAtOrBefore($at)?->setTimezone(new \DateTimeZone('-03:30'));
        }
    };
    return new ScheduleState(new ScheduledTask($task->id, $task->handler, $task->payload, $view, $task->missedRunPolicy, $task->graceSeconds), $state->revision, $state->nextRun, $state->paused);
}

/** @return array<string, Closure(): void> */
function conformanceFaultCases(): array
{
    $flip = static fn (bool $value): bool => !$value;
    $revision = static fn (ScheduleState $s): ScheduleState => new ScheduleState($s->task, $s->revision + 1, $s->nextRun, $s->paused);
    $cursor = static fn (ScheduleState $s): ScheduleState => new ScheduleState($s->task, $s->revision, at(1767225609), $s->paused);
    $attempt = static fn (Delivery $d): Delivery => new Delivery($d->occurrence, $d->token, $d->leaseUntil, $d->attempt + 1);
    $deadline = static fn (Delivery $d): Delivery => new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt);
    $wrongTask = static fn (Delivery $d): Delivery => new Delivery(wrongOccurrence($d->occurrence), $d->token, $d->leaseUntil, $d->attempt);
    $wrongPayload = static fn (Delivery $d): Delivery => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, payload: 'truncated'), $d->token, $d->leaseUntil, $d->attempt);
    $wrongHandler = static fn (Delivery $d): Delivery => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, handler: 'wrong.handler'), $d->token, $d->leaseUntil, $d->attempt);
    $wrongFailurePayload = static fn (FailedOccurrence $f): FailedOccurrence => new FailedOccurrence(wrongOccurrence($f->occurrence, $f->occurrence->taskId, payload: 'truncated'), $f->failureId, $f->attempts, $f->failedAt);
    $ghost = static function (): Delivery {
        $instant = at(1767225600);
        $task = new ScheduledTask('ghost', 'report.run', '', new OnceSchedule($instant));
        return new Delivery(new Occurrence($task, $instant), 'ghost-token', at(1767225610));
    };
    $notDue = static function (): array {
        $instant = at(1767225600);
        return [new ScheduleState(new ScheduledTask('ghost', 'report.run', '', new OnceSchedule($instant)), 0, $instant)];
    };
    $fakeFailure = static fn (): FailedOccurrence => new FailedOccurrence($ghost()->occurrence, 'ghost-failure', 2, at(1767225605));
    // These are faulty responses at the public store boundary, not mutations of
    // private storage. Require the intended diagnostic, not just any exception.
    $groups = [
        'core' => [
            'store: due ordering and pause' => [
                ['register', 4, $flip, 'Future registration failed.'],
                ['register', 5, $flip, 'Duplicate registration changed identity.'],
                ['state', 1, $cursor, 'Duplicate changed cursor.'],
                ['due', 1, $notDue, 'Future work is not due.'],
                ['due', 2, array_reverse(...), 'Wrong bounded binary order.'],
                ['setPaused', 1, $flip, 'Pause failed.'],
                ['state', 2, $revision, 'Pause must advance revision once.'],
                ['setPaused', 2, $flip, 'Pause must advance revision once.'],
                ['state', 3, $revision, 'Repeated pause changed revision.'],
                ['due', 3, array_reverse(...), 'Paused work appeared in due page.'],
                ['setPaused', 3, $flip, 'Resume failed.'],
                ['state', 4, $revision, 'Resume did not advance revision.'],
            ],
            'store: registration definition survives lifecycle transitions' => [
                ['register', 1, $flip, 'Registration failed.'],
                ['state', 1, static fn () => null, 'Missing schedule snapshot.'],
                ['state', 1, $revision, 'Registration snapshot changed.'],
                ['state', 1, $cursor, 'Registration snapshot changed.'],
                ['register', 2, $flip, 'Duplicate registration changed identity.'],
                ['state', 2, $revision, 'Duplicate changed task definition.'],
                ['state', 2, $cursor, 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask('wrong-id', $s->task->handler, $s->task->payload, $s->task->schedule, $s->task->missedRunPolicy, $s->task->graceSeconds), $s->revision, $s->nextRun, $s->paused), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask($s->task->id, $s->task->handler, 'bad payload', $s->task->schedule, $s->task->missedRunPolicy, $s->task->graceSeconds), $s->revision, $s->nextRun, $s->paused), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask($s->task->id, 'wrong.handler', $s->task->payload, $s->task->schedule, $s->task->missedRunPolicy, $s->task->graceSeconds), $s->revision, $s->nextRun, $s->paused), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask($s->task->id, $s->task->handler, $s->task->payload, $s->task->schedule, MissedRunPolicy::Latest), $s->revision, $s->nextRun, $s->paused), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask($s->task->id, $s->task->handler, $s->task->payload, $s->task->schedule, $s->task->missedRunPolicy, 4), $s->revision, $s->nextRun, $s->paused), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask($s->task->id, $s->task->handler, $s->task->payload, new IntervalSchedule(at(1767225603), 8), $s->task->missedRunPolicy, $s->task->graceSeconds), $s->revision, $s->nextRun, $s->paused), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => scheduleView($s, 'next'), 'Duplicate changed task definition.'],
                ['state', 2, static fn (ScheduleState $s) => scheduleView($s, 'previous'), 'Duplicate changed task definition.'],
                ['due', 1, $notDue, 'Definition became due too early.'],
                ['due', 2, static fn () => [], 'Due snapshot changed.'],
                ['due', 2, static fn (array $states) => [$cursor($states[0])], 'Due snapshot changed.'],
                ['setPaused', 1, $flip, 'Pause failed.'],
                ['state', 3, static fn (ScheduleState $s) => new ScheduleState($s->task, $s->revision, $s->nextRun, false), 'Paused snapshot changed.'],
                ['due', 3, $notDue, 'Paused definition is due.'],
                ['commit', 1, static fn () => CommitResult::Committed, 'Paused plan was accepted.'],
                ['setPaused', 2, $flip, 'Resume failed.'],
                ['state', 4, $revision, 'Resumed snapshot changed.'],
                ['commit', 2, static fn () => CommitResult::Committed, 'Pre-pause plan was accepted after resume.'],
                ['commit', 3, static fn () => CommitResult::Conflict, 'Resumed plan was not committed.'],
                ['state', 5, $cursor, 'Committed snapshot changed.'],
                ['replace', 1, static fn () => ReplacementResult::Missing, 'Replacement failed.'],
                ['status', 1, static fn () => RegistrationStatus::Registered, 'Old definition remained registered.'],
                ['state', 6, static fn (ScheduleState $s) => new ScheduleState(new ScheduledTask($s->task->id, $s->task->handler, 'corrupted', $s->task->schedule, $s->task->missedRunPolicy, $s->task->graceSeconds), $s->revision, $s->nextRun, $s->paused), 'Replacement snapshot changed.'],
                ['commit', 4, static fn () => CommitResult::Conflict, 'Replacement plan was not committed.'],
                ['claim', 1, $wrongHandler, 'Lifecycle changed staged occurrence.'],
                ['claim', 2, $wrongPayload, 'Lifecycle changed staged occurrence.'],
                ['acknowledge', 1, $flip, 'Acknowledgement failed.'],
                ['claim', 3, $ghost, 'Lifecycle lost or invented staged work.'],
            ],
            'store: atomic batch and stale commit' => [
                ['commit', 1, static fn () => CommitResult::Conflict, 'Batch commit failed.'],
                ['commit', 2, static fn () => CommitResult::Committed, 'Stale commit was accepted.'],
                ['state', 3, $revision, 'Wrong advanced cursor or revision.'],
                ['state', 3, $cursor, 'Wrong advanced cursor or revision.'],
                ['state', 3, static fn (ScheduleState $s) => new ScheduleState($s->task, $s->revision, null), 'Wrong advanced cursor or revision.'],
                ['claim', 1, $wrongTask, 'Occurrence identity/content changed.'],
                ['claim', 1, static fn (Delivery $d) => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, handler: 'wrong.handler'), $d->token, $d->leaseUntil, $d->attempt), 'Occurrence identity/content changed.'],
                ['claim', 1, static fn (Delivery $d) => new Delivery(wrongOccurrence($d->occurrence, $d->occurrence->taskId, payload: 'wrong payload'), $d->token, $d->leaseUntil, $d->attempt), 'Occurrence identity/content changed.'],
                ['claim', 2, static function (Delivery $d): Delivery {
                    $instant = at(1767225600);
                    $task = new ScheduledTask('batch', 'report.run', "\0\xffpayload", new OnceSchedule($instant));
                    return new Delivery(new Occurrence($task, $instant), $d->token, $d->leaseUntil, $d->attempt);
                }, 'Duplicate staged occurrence.'],
                ['claim', 3, static function (Delivery $d): Delivery {
                    $instant = at(1767225610);
                    $task = new ScheduledTask('batch', 'report.run', "\0\xffpayload", new OnceSchedule($instant));
                    return new Delivery(new Occurrence($task, $instant), $d->token, $d->leaseUntil, $d->attempt);
                }, 'Batch lost or invented an occurrence.', ['acknowledge', 3, static fn () => true]],
                ['acknowledge', 2, $flip, 'Acknowledgement failed.'],
                ['claim', 4, $ghost, 'Unexpected extra staged occurrence.'],
            ],
            'store: lifecycle invalidates plans but retains staged work' => [
                ['state', 2, static fn () => null, 'Missing schedule snapshot.'],
                ['state', 2, $cursor, 'One-shot is not exhausted.'],
                ['status', 1, static fn () => RegistrationStatus::Retired, 'Unknown status is wrong.'],
                ['replace', 1, static fn () => ReplacementResult::Missing, 'Replacement failed.'],
                ['status', 2, static fn () => RegistrationStatus::Registered, 'Old generation still registered.'],
                ['state', 3, static fn () => $notDue()[0], 'Old generation still registered.'],
                ['register', 2, $flip, 'Retired ID was reused.'],
                ['retire', 1, static fn () => RetirementResult::Missing, 'Retirement failed.'],
                ['commit', 2, static fn () => CommitResult::Committed, 'Retired plan was accepted.'],
                ['retire', 2, static fn () => RetirementResult::Missing, 'Repeated retirement is not idempotent.'],
                ['replace', 2, static fn () => ReplacementResult::DuplicateId, 'Replacement history was lost.'],
                ['claim', 1, $wrongTask, 'Previously staged work was lost.'],
                ['claim', 1, $wrongPayload, 'Previously staged work was lost.'],
                ['claim', 1, $wrongHandler, 'Previously staged work was lost.'],
                ['acknowledge', 1, $flip, 'Retired work was restaged.'],
                ['claim', 2, $ghost, 'Retired work was restaged.'],
            ],
            'store: lease expiry and fencing' => [
                ['claim', 1, $attempt, 'Incorrect initial lease or attempt.'],
                ['claim', 1, $deadline, 'Incorrect initial lease or attempt.'],
                ['claim', 1, $wrongPayload, 'Incorrect initial lease or attempt.'],
                ['claim', 2, $ghost, 'Lease was shortened.'],
                ['acknowledge', 1, $flip, 'Expired acknowledgement must fail.'],
                ['claim', 3, $attempt, 'Redelivery identity/attempt is wrong.'],
                ['claim', 3, $wrongTask, 'Redelivery identity/attempt is wrong.'],
                ['claim', 3, $wrongPayload, 'Redelivery identity/attempt is wrong.'],
                ['claim', 3, $wrongHandler, 'Redelivery identity/attempt is wrong.'],
                ['claim', 3, $deadline, 'Redelivery identity/attempt is wrong.'],
                ['renew', 1, $ghost, 'Stale token retained authority.'],
                ['release', 1, $flip, 'Stale token retained authority.'],
                ['acknowledge', 2, $flip, 'Stale token retained authority.'],
                ['acknowledge', 3, $flip, 'Current acknowledgement did not settle.'],
                ['claim', 4, $ghost, 'Current acknowledgement did not settle.'],
                ['renew', 2, $ghost, 'Acknowledged acquisition could renew.'],
                ['release', 2, $flip, 'Acknowledged acquisition could release.'],
                ['acknowledge', 4, $flip, 'Acknowledged acquisition could acknowledge again.'],
                ['claim', 5, $ghost, 'Acknowledged occurrence was redelivered.'],
            ],
            'store: renewal and delayed release' => [
                ['claim', 1, $wrongPayload, 'Incorrect initial renewal acquisition.'],
                ['claim', 1, $deadline, 'Incorrect initial renewal acquisition.'],
                ['renew', 1, $deadline, 'Renewal shortened lease.'],
                ['renew', 1, static fn () => null, 'Renewal shortened lease.'],
                ['renew', 1, $wrongPayload, 'Renewal shortened lease.'],
                ['renew', 1, $wrongHandler, 'Renewal shortened lease.'],
                ['renew', 1, $attempt, 'Renewal shortened lease.'],
                ['renew', 2, $deadline, 'Renewal changed acquisition identity or deadline.'],
                ['renew', 2, $attempt, 'Renewal changed acquisition identity or deadline.'],
                ['renew', 2, $wrongPayload, 'Renewal changed acquisition identity or deadline.'],
                ['renew', 2, $wrongHandler, 'Renewal changed acquisition identity or deadline.'],
                ['renew', 2, static fn (Delivery $d) => new Delivery($d->occurrence, 'wrong-token', $d->leaseUntil, $d->attempt), 'Renewal changed acquisition identity or deadline.'],
                ['release', 1, $flip, 'Earlier snapshot of renewed acquisition lost authority.'],
                ['acknowledge', 1, $flip, 'Released token remained live.'],
                ['claim', 2, $ghost, 'Delayed release became ready too early.'],
                ['claim', 3, $attempt, 'Released occurrence was not recovered.'],
                ['claim', 3, $wrongTask, 'Released occurrence was not recovered.'],
                ['claim', 3, $wrongPayload, 'Released occurrence was not recovered.'],
                ['claim', 3, $deadline, 'Released occurrence was not recovered.'],
                ['acknowledge', 2, $flip, 'Recovery acknowledgement failed.'],
            ],
            'store: lease ownership is scoped to the occurrence and actual deadline' => [
                ['claim', 1, $wrongPayload, 'Wrong acquired occurrence.'],
                ['claim', 2, $attempt, 'Wrong acquisition deadline or attempt.'],
                ['claim', 2, $deadline, 'Wrong acquisition deadline or attempt.'],
                ['renew', 1, $ghost, 'Foreign token renewed a different occurrence.'],
                ['release', 1, $flip, 'Foreign token released a different occurrence.'],
                ['acknowledge', 1, $flip, 'Foreign token acknowledged a different occurrence.'],
                ['claim', 3, $ghost, 'Rejected cross-occurrence settlement changed availability.'],
                ['renew', 2, $attempt, 'Renewal trusted caller snapshot metadata.'],
                ['renew', 2, $deadline, 'Renewal trusted caller snapshot metadata.'],
                ['renew', 2, $wrongPayload, 'Renewal trusted caller snapshot metadata.'],
                ['renew', 2, static fn (Delivery $d) => new Delivery($d->occurrence, 'wrong-token', $d->leaseUntil, $d->attempt), 'Renewal trusted caller snapshot metadata.'],
                ['renew', 3, $ghost, 'Caller deadline extended an expired claim.'],
                ['release', 2, $flip, 'Caller deadline extended an expired claim.'],
                ['acknowledge', 2, $flip, 'Caller deadline extended an expired claim.'],
                ['claim', 4, $wrongTask, 'Rejected settlement changed redelivery.'],
                ['claim', 4, $attempt, 'Rejected settlement changed redelivery.'],
                ['claim', 4, $deadline, 'Rejected settlement changed redelivery.'],
                ['acknowledge', 3, $flip, 'Legitimate acquisition lost ownership.'],
                ['acknowledge', 4, $flip, 'Legitimate acquisition lost ownership.'],
                ['claim', 5, $ghost, 'Settled occurrences remained available.'],
            ],
            'store: third acquisition fences every previous token' => [
                ['claim', 1, $attempt, 'Incorrect initial acquisition.'],
                ['claim', 1, $deadline, 'Incorrect initial acquisition.'],
                ['release', 1, $flip, 'Initial release failed.'],
                ['claim', 2, $wrongPayload, 'Incorrect second acquisition.'],
                ['claim', 2, $attempt, 'Incorrect second acquisition.'],
                ['claim', 2, $deadline, 'Incorrect second acquisition.'],
                ['claim', 3, $attempt, 'Incorrect third acquisition.'],
                ['claim', 3, $wrongPayload, 'Incorrect third acquisition.'],
                ['claim', 3, $deadline, 'Incorrect third acquisition.'],
                ['renew', 1, $ghost, 'Earlier acquisition could renew.'],
                ['renew', 2, $ghost, 'Earlier acquisition could renew.'],
                ['release', 2, $flip, 'Earlier acquisition could release.'],
                ['release', 3, $flip, 'Earlier acquisition could release.'],
                ['acknowledge', 1, $flip, 'Earlier acquisition could acknowledge.'],
                ['acknowledge', 2, $flip, 'Earlier acquisition could acknowledge.'],
                ['claim', 4, $ghost, 'Current acquisition lost ownership.'],
                ['acknowledge', 3, $flip, 'Current acquisition lost ownership.'],
                ['claim', 5, $ghost, 'Settled occurrence remained available.'],
            ],
            'store: invalid lease arguments do not settle an occurrence' => [
                ['claim', 1, static fn () => null, 'Invalid argument was accepted.'],
                ['claim', 2, static fn () => null, 'Invalid argument was accepted.'],
                ['claim', 3, $attempt, 'Invalid claim consumed an attempt.'],
                ['renew', 1, static fn () => null, 'Invalid argument was accepted.'],
                ['renew', 2, static fn () => null, 'Invalid argument was accepted.'],
                ['release', 1, static fn () => false, 'Invalid argument was accepted.'],
                ['release', 2, static fn () => false, 'Invalid argument was accepted.'],
                ['claim', 4, $ghost, 'Rejected settlement altered live ownership.'],
                ['acknowledge', 1, $flip, 'Rejected settlement altered live ownership.'],
            ],
        ],
        'bounded' => [
            'store: exhausted attempts and fenced recovery' => [
                ['claim', 1, $wrongPayload, 'Incorrect initial bounded acquisition.'],
                ['claim', 1, $deadline, 'Incorrect initial bounded acquisition.'],
                ['claim', 2, $attempt, 'Final acquisition was not allowed.'],
                ['claim', 2, $wrongPayload, 'Final acquisition was not allowed.'],
                ['claim', 2, $deadline, 'Final acquisition was not allowed.'],
                ['failure', 1, $fakeFailure, 'Final acquisition was not allowed.'],
                ['release', 1, $flip, 'Final release failed.'],
                ['claim', 3, $ghost, 'Exceeded attempt budget.'],
                ['failure', 2, static fn () => null, 'Exhausted occurrence was lost.'],
                ['failure', 2, $wrongFailurePayload, 'Failure snapshot changed identity, time or attempts.'],
                ['failure', 2, static fn (FailedOccurrence $f) => new FailedOccurrence($f->occurrence, $f->failureId, 3, $f->failedAt), 'Failure snapshot changed identity, time or attempts.'],
                ['failure', 2, static fn (FailedOccurrence $f) => new FailedOccurrence($f->occurrence, $f->failureId, $f->attempts, $f->failedAt->modify('+1 second')), 'Failure snapshot changed identity, time or attempts.'],
                ['failure', 2, static fn (FailedOccurrence $f) => new FailedOccurrence(wrongOccurrence($f->occurrence), $f->failureId, $f->attempts, $f->failedAt), 'Failure snapshot changed identity, time or attempts.'],
                ['redrive', 1, $flip, 'Redrive did not fence the failure generation.'],
                ['redrive', 2, $flip, 'Redrive did not fence the failure generation.'],
                ['claim', 4, $attempt, 'Redrive did not reset the acquisition cycle.'],
                ['claim', 4, $wrongTask, 'Redrive did not reset the acquisition cycle.'],
                ['claim', 4, $wrongPayload, 'Redrive did not reset the acquisition cycle.'],
                ['claim', 4, $deadline, 'Redrive did not reset the acquisition cycle.'],
                ['claim', 5, $wrongPayload, 'Second failure acquisition changed.'],
                ['claim', 5, $attempt, 'Second failure acquisition changed.'],
                ['claim', 5, $deadline, 'Second failure acquisition changed.'],
                ['renew', 1, $ghost, 'Earlier acquisition could renew.'],
                ['renew', 2, $ghost, 'Earlier acquisition could renew.'],
                ['renew', 3, $ghost, 'Earlier acquisition could renew.'],
                ['renew', 4, $ghost, 'Earlier acquisition could renew.'],
                ['renew', 5, $ghost, 'Earlier acquisition could renew.'],
                ['release', 2, $flip, 'Earlier acquisition could release.'],
                ['release', 3, $flip, 'Earlier acquisition could release.'],
                ['release', 5, $flip, 'Earlier acquisition could release.'],
                ['release', 6, $flip, 'Earlier acquisition could release.'],
                ['release', 7, $flip, 'Earlier acquisition could release.'],
                ['acknowledge', 1, $flip, 'Earlier acquisition could acknowledge.'],
                ['acknowledge', 2, $flip, 'Earlier acquisition could acknowledge.'],
                ['acknowledge', 3, $flip, 'Earlier acquisition could acknowledge.'],
                ['acknowledge', 4, $flip, 'Earlier acquisition could acknowledge.'],
                ['acknowledge', 5, $flip, 'Earlier acquisition could acknowledge.'],
                ['release', 4, $flip, 'Release failed.'],
                ['release', 8, $flip, 'Second failure was not quarantined.'],
                ['claim', 6, $ghost, 'Second failure was not quarantined.'],
                ['failure', 3, static fn () => null, 'Missing second failure.'],
                ['failure', 3, $wrongFailurePayload, 'Second failure snapshot changed.'],
                ['failure', 3, static fn (FailedOccurrence $f) => new FailedOccurrence($f->occurrence, $f->failureId, 3, $f->failedAt), 'Second failure snapshot changed.'],
                ['failure', 3, static fn (FailedOccurrence $f) => new FailedOccurrence($f->occurrence, $f->failureId, $f->attempts, $f->failedAt->modify('+1 second')), 'Second failure snapshot changed.'],
                ['discard', 1, $flip, 'Old failure can settle a new generation.'],
                ['redrive', 3, $flip, 'Old failure can settle a new generation.'],
                ['discard', 2, $flip, 'Discard failed.'],
                ['failure', 4, $fakeFailure, 'Discard failed.'],
            ],
            'store: failure pages are bounded and strictly ordered' => [
                ['release', 2, $flip, 'Release failed.'],
                ['claim', 5, $ghost, 'Exceeded attempt budget.'],
                ['failures', 1, static fn () => [], 'Missing first-page record.'],
                ['failures', 1, static fn (array $page) => [$page[0], $page[0]], 'First page exceeded its limit.'],
                ['failures', 1, static fn (array $page) => [$wrongFailurePayload($page[0])], 'First failure snapshot changed.'],
                ['failures', 2, static fn () => [], 'Missing next-page record.'],
                ['failures', 2, static fn (array $page) => [$page[0], $page[0]], 'Failure page order/cursor is wrong.'],
                ['failures', 2, static fn (array $page) => [$wrongFailurePayload($page[0])], 'Next failure snapshot changed.'],
                ['failures', 3, static fn () => [$fakeFailure()], 'Unexpected trailing failure.'],
                ['redrive', 1, $flip, 'Foreign failure identity redrove a different occurrence.'],
                ['discard', 1, $flip, 'Foreign failure identity discarded a different occurrence.'],
                ['failure', 1, static fn () => null, 'Cross-occurrence recovery changed stored failures.'],
                ['failure', 2, static fn () => null, 'Cross-occurrence recovery changed stored failures.'],
                ['claim', 6, $ghost, 'Cross-occurrence recovery staged work.'],
                ['discard', 2, $flip, 'Discard failed.'],
                ['failures', 4, static fn () => [$fakeFailure()], 'Discarded records remained visible.'],
            ],
        ],
        'capacity' => [
            'store: oversized batch cannot stage a prefix' => [
                ['commit', 1, static fn () => CommitResult::Committed, 'Oversized batch was accepted.'],
                ['state', 2, $revision, 'Rejected batch partially committed.'],
                ['state', 2, $cursor, 'Rejected batch partially committed.'],
                ['claim', 1, $ghost, 'Rejected batch partially committed.'],
                ['commit', 2, static fn () => CommitResult::Capacity, 'Smaller batch did not recover.'],
                ['claim', 2, $wrongPayload, 'Wrong occurrence after recovery.'],
                ['acknowledge', 1, $flip, 'Wrong occurrence after recovery.'],
                ['claim', 3, $ghost, 'Recovery left additional occurrences.'],
            ],
            'store: capacity rejection is atomic' => [
                ['commit', 2, static fn () => CommitResult::Committed, 'Full outbox accepted another occurrence.'],
                ['state', 3, $revision, 'Capacity rejection advanced cursor.'],
                ['state', 4, $cursor, 'Capacity rejection advanced cursor.'],
                ['claim', 1, $wrongTask, 'Rejected commit changed existing work.'],
                ['claim', 1, $wrongPayload, 'Rejected commit changed existing work.'],
                ['acknowledge', 1, $flip, 'Rejected commit changed existing work.'],
                ['commit', 3, static fn () => CommitResult::Capacity, 'Capacity was not recoverable.'],
                ['retire', 1, static fn () => RetirementResult::Missing, 'Tombstone capacity is not enforced.'],
                ['retire', 2, static fn () => RetirementResult::Retired, 'Tombstone capacity is not enforced.'],
                ['status', 1, static fn () => RegistrationStatus::Retired, 'Rejected replacement changed lifecycle state.'],
                ['replace', 1, static fn () => ReplacementResult::Replaced, 'Rejected replacement changed lifecycle state.'],
                ['status', 2, static fn () => RegistrationStatus::Registered, 'Rejected replacement changed lifecycle state.'],
                ['claim', 2, $wrongTask, 'Lifecycle rejection changed staged work.'],
                ['claim', 2, $wrongPayload, 'Lifecycle rejection changed staged work.'],
                ['acknowledge', 2, $flip, 'Lifecycle rejection changed staged work.'],
            ],
        ],
    ];
    $cases = [];
    foreach ($groups as $profile => $scenarios) {
        foreach ($scenarios as $scenario => $faults) {
            $cases['fault detection: ' . $scenario] = static function () use ($profile, $scenario, $faults): void {
                foreach ($faults as $index => $fault) {
                    [$method, $ordinal, $corrupt, $expected] = $fault;
                    // A fabricated wrong run can still be accepted by the broken
                    // adapter. Preserve that behavior when testing set completeness.
                    $followUp = $fault[4] ?? null;
                    $applied = false;
                    $fixture = faultFixture($profile, static function (string $actualMethod, int $actualOrdinal, mixed $result) use ($method, $ordinal, $corrupt, $followUp, &$applied): mixed {
                        if ($actualMethod === $method && $actualOrdinal === $ordinal) {
                            $applied = true;
                            return $corrupt($result);
                        }
                        if ($followUp !== null && $actualMethod === $followUp[0] && $actualOrdinal === $followUp[1]) {
                            return $followUp[2]($result);
                        }
                        return $result;
                    });
                    $case = faultProfile($profile, static fn (): StoreFixture => $fixture)[$scenario];
                    try {
                        $error = throws(RuntimeException::class, $case);
                        same($applied, true);
                        same($error->getMessage(), $expected);
                    } catch (Throwable $failure) {
                        throw new RuntimeException("Fault $index ($method#$ordinal): " . $failure->getMessage(), previous: $failure);
                    }
                }
            };
        }
    }
    $cases['definition conformance accepts equivalent reconstructed schedule observations'] = static function (): void {
        $fixture = faultFixture('core', static function (string $method, int $ordinal, mixed $result): mixed {
            // These are observations only, not the snapshot passed to commit.
            if ($method === 'state' && $ordinal === 1) { return scheduleView($result); }
            if ($method === 'due' && $ordinal === 2) { return [scheduleView($result[0])]; }
            return $result;
        });
        StoreConformance::coreCases(static fn (): StoreFixture => $fixture)['store: registration definition survives lifecycle transitions']();
    };
    return $cases;
}
