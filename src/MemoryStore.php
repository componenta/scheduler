<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\CapacityException;
use Componenta\Scheduler\Exception\ScheduleContractException;
use Componenta\Scheduler\Internal\IndexedMinHeap;
use Componenta\Scheduler\Internal\PendingIndex;
use Componenta\Scheduler\Internal\PendingOccurrence;
use Componenta\Scheduler\Internal\Time;
use Componenta\Scheduler\Internal\WaitingOrderNode;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/** Process-local reference adapter. No durability or cross-process synchronization. */
final class MemoryStore implements ConditionalPauseStoreInterface, PollingOutboxStoreInterface, FailedOutboxStoreInterface
{
    /** @deprecated Default policy ceiling, not a universal maximum. */
    public const MAX_LEASE_SECONDS = DeliveryLimits::DEFAULT_MAX_SECONDS;
    /** @var array<string, ScheduleState> */
    private array $states = [];
    private readonly IndexedMinHeap $dueIndex;
    /** @var array<string, string|null> Generation tombstone with optional successor ID. */
    private array $retired = [];
    /** @var array<string, PendingOccurrence> */
    private array $outbox = [];
    private readonly PendingIndex $pendingIndex;
    /** @var array<string, FailedOccurrence> */
    private array $failed = [];
    /** @var list<string>|null Derived binary-ordered keys; invalidated on membership changes. */
    private ?array $failureOrder = null;
    private int $leaseClock = 0;
    private ?int $leaseClockSample = null;
    private int $claimSequence = 0;
    public int $pendingCount { get => count($this->outbox); }
    public int $failedCount { get => count($this->failed); }
    public int $scheduleCount { get => count($this->states); }
    public int $retiredCount { get => count($this->retired); }

    /** Advisory snapshot; reading it neither samples the clock nor advances leases. */
    public MemoryStoreDiagnostics $diagnostics {
        get {
            $gc = self::suspendCollection();
            try {
                return new MemoryStoreDiagnostics(
                    scheduleCount: $this->scheduleCount,
                    retiredCount: $this->retiredCount,
                    pendingCount: $this->pendingCount,
                    failedCount: $this->failedCount,
                    scheduleCapacity: $this->scheduleCapacity,
                    retiredCapacity: $this->retiredCapacity,
                    outboxCapacity: $this->outboxCapacity,
                    maxSchedulesPerTick: $this->planningLimits->maxSchedulesPerTick,
                    maxRunsPerTask: $this->planningLimits->maxRunsPerTask,
                    leaseClockSampleMicros: $this->leaseClockSample,
                    leaseClockHighWaterMicros: $this->leaseClock,
                );
            } finally {
                self::restoreCollection($gc);
            }
        }
    }

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly ?int $outboxCapacity = 10000,
        private readonly ?int $scheduleCapacity = 10000,
        private readonly ?int $retiredCapacity = 10000,
        private readonly ?int $maxDeliveryAttempts = null,
        private readonly PlanningLimits $planningLimits = new PlanningLimits(),
        private readonly DeliveryLimits $deliveryLimits = new DeliveryLimits(),
        private readonly ?int $maxQuarantinesPerClaim = null,
        ?int $maxPromotionsPerClaim = null,
    )
    {
        if (($outboxCapacity !== null && $outboxCapacity < 1) || ($scheduleCapacity !== null && $scheduleCapacity < 1) || ($retiredCapacity !== null && $retiredCapacity < 1)) {
            throw new InvalidArgumentException('Store capacities must be positive or null.');
        }
        if ($maxDeliveryAttempts !== null && $maxDeliveryAttempts < 1) {
            throw new InvalidArgumentException('Delivery attempt limit must be positive.');
        }
        if ($maxQuarantinesPerClaim !== null && $maxQuarantinesPerClaim < 1) {
            throw new InvalidArgumentException('Quarantine batch limit must be positive or null.');
        }
        if ($maxPromotionsPerClaim !== null && $maxPromotionsPerClaim < 1) {
            throw new InvalidArgumentException('Readiness promotion limit must be positive or null.');
        }
        $this->dueIndex = new IndexedMinHeap();
        $this->pendingIndex = new PendingIndex($maxPromotionsPerClaim);
        // Resolve every lazily used transition dependency before this authority
        // becomes available to callers. An application autoloader can execute
        // arbitrary code even when automatic cycle collection is disabled.
        foreach ([
            ScheduleState::class, Time::class, Occurrence::class, PendingOccurrence::class,
            Delivery::class, FailedOccurrence::class, MemoryStoreDiagnostics::class,
            RegistrationStatus::class, RetirementResult::class, ReplacementResult::class,
            CommitResult::class, OutboxPollStatus::class, CapacityException::class,
            ScheduleContractException::class, WaitingOrderNode::class,
        ] as $dependency) {
            if (!class_exists($dependency)) {
                throw new \LogicException('Missing MemoryStore dependency: ' . $dependency);
            }
        }
    }

    private function __clone() {}

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('MemoryStore is a live process-local authority, not a serializable snapshot.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('MemoryStore cannot be restored by unserialization.');
    }

    // Prevent integer-string key normalization and preserve binary ordering semantics.
    private static function key(string $id): string
    {
        return 'task:' . $id;
    }

    public function register(ScheduleState $initial): bool
    {
        self::validateInitial($initial);
        $gc = self::suspendCollection();
        try {
            $key = self::key($initial->task->id);
            if (isset($this->states[$key]) || array_key_exists($key, $this->retired)) {
                return false;
            }
            if ($this->scheduleCapacity !== null && $this->scheduleCount >= $this->scheduleCapacity) {
                throw new CapacityException('Schedule capacity exhausted.');
            }
            // Each store owns its own immutable snapshots, even if a caller reuses the initial value.
            $this->putState($key, new ScheduleState($initial->task, 0, $initial->nextRun));
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function state(string $taskId): ?ScheduleState
    {
        return $this->states[self::key($taskId)] ?? null;
    }

    public function status(string $taskId): RegistrationStatus
    {
        $gc = self::suspendCollection();
        try {
            $key = self::key($taskId);
            if (isset($this->states[$key])) {
                return RegistrationStatus::Registered;
            }
            return array_key_exists($key, $this->retired) ? RegistrationStatus::Retired : RegistrationStatus::Unknown;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function retire(string $taskId): RetirementResult
    {
        $gc = self::suspendCollection();
        try {
            $key = self::key($taskId);
            if (array_key_exists($key, $this->retired)) {
                return RetirementResult::AlreadyRetired;
            }
            $state = $this->states[$key] ?? null;
            if ($state === null) {
                return RetirementResult::Missing;
            }
            if ($this->retiredCapacity !== null && $this->retiredCount >= $this->retiredCapacity) {
                return RetirementResult::Capacity;
            }
            // Retain the old snapshot until after the transition, even if its custom
            // schedule releases application resources when the last reference dies.
            $this->retired[$key] = null;
            unset($this->states[$key]);
            $this->dueIndex->remove($key);
            return RetirementResult::Retired;
        } finally {
            self::restoreCollection($gc);
            // Release the potentially application-owned schedule only after
            // both the authoritative state and its index are consistent.
            unset($state);
        }
    }

    public function replace(string $taskId, ScheduleState $initial): ReplacementResult
    {
        self::validateInitial($initial);
        $newId = $initial->task->id;
        if ($newId === $taskId) {
            throw new InvalidArgumentException('Replacement requires a new generation ID.');
        }
        $gc = self::suspendCollection();
        try {
            $key = self::key($taskId);
            $newKey = self::key($newId);
            if (array_key_exists($key, $this->retired)) {
                return $this->retired[$key] === $newId ? ReplacementResult::AlreadyReplaced : ReplacementResult::Retired;
            }
            $state = $this->states[$key] ?? null;
            if ($state === null) {
                return ReplacementResult::Missing;
            }
            if (isset($this->states[$newKey]) || array_key_exists($newKey, $this->retired)) {
                return ReplacementResult::DuplicateId;
            }
            if ($this->retiredCapacity !== null && $this->retiredCount >= $this->retiredCapacity) {
                return ReplacementResult::Capacity;
            }
            $replacement = new ScheduleState($initial->task, 0, $initial->nextRun);
            // No collaborator calls between writes. Net registered count is unchanged.
            $this->retired[$key] = $newId;
            unset($this->states[$key]);
            $this->dueIndex->remove($key);
            $this->putState($newKey, $replacement);
            return ReplacementResult::Replaced;
        } finally {
            self::restoreCollection($gc);
            // Release the potentially application-owned schedule only after
            // both the authoritative state and its index are consistent.
            unset($state);
        }
    }

    private static function validateInitial(ScheduleState $initial): void
    {
        if ($initial->revision !== 0 || $initial->paused) {
            throw new InvalidArgumentException('Initial state must be active at revision zero.');
        }
    }

    public function setPaused(string $taskId, bool $paused): bool
    {
        $gc = self::suspendCollection();
        try {
            $key = self::key($taskId);
            $state = $this->states[$key] ?? null;
            if ($state === null) {
                return false;
            }
            if ($state->paused !== $paused) {
                $this->putState($key, new ScheduleState($state->task, self::nextRevision($state), $state->nextRun, $paused));
            }
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function pauseIfCurrent(ScheduleState $expected): bool
    {
        $gc = self::suspendCollection();
        try {
            $key = self::key($expected->task->id);
            if (($this->states[$key] ?? null) !== $expected || $expected->paused || $expected->nextRun === null) {
                return false;
            }
            $this->putState($key, new ScheduleState($expected->task, self::nextRevision($expected), $expected->nextRun, true));
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function due(DateTimeImmutable $at, int $limit): array
    {
        if (!$this->planningLimits->acceptsScheduleLimit($limit)) {
            throw new InvalidArgumentException('Invalid due limit.');
        }
        $now = Time::second($at);
        $gc = self::suspendCollection();
        try {
            $due = [];
            foreach ($this->dueIndex->prefix($now, $limit) as $key) {
                $due[] = $this->states[$key];
            }
            return $due;
        } finally {
            self::restoreCollection($gc);
        }
    }

    /** Update the authoritative snapshot and its derived index without callbacks. */
    private function putState(string $key, ScheduleState $state): void
    {
        $this->states[$key] = $state;
        if ($state->paused || $state->nextRun === null) {
            $this->dueIndex->remove($key);
        } else {
            // ScheduleState normalizes the date to a native exact UTC instant.
            $this->dueIndex->set($key, $state->nextRun->getTimestamp());
        }
    }

    public function commit(SchedulePlan $plan): CommitResult
    {
        $gc = self::suspendCollection();
        try {
            $expected = $plan->expected;
            $key = self::key($expected->task->id);
            $state = $this->states[$key] ?? null;
            if ($state === null || $state !== $expected || $state->paused || $state->nextRun === null) {
                return CommitResult::Conflict;
            }
            $runs = count($plan->runTimes);
            if (($this->planningLimits->maxRunsPerTask !== null && $runs > $this->planningLimits->maxRunsPerTask) ||
                ($this->outboxCapacity !== null && $runs > $this->outboxCapacity - $this->pendingCount - $this->failedCount)) {
                return CommitResult::Capacity;
            }
            // Prepare everything fallible before mutation. No user callbacks in the transition.
            $next = new ScheduleState($state->task, self::nextRevision($state), $plan->nextRun, false);
            $staged = [];
            foreach ($plan->runTimes as $time) {
                $occurrence = new Occurrence($state->task, $time);
                if (isset($this->outbox[$occurrence->id]) || isset($this->failed[$occurrence->id]) || isset($staged[$occurrence->id])) {
                    throw new ScheduleContractException('Unexpected duplicate occurrence identity.');
                }
                $staged[$occurrence->id] = new PendingOccurrence($occurrence, Time::MIN);
            }
            foreach ($staged as $id => $entry) {
                $this->appendPending($id, $entry);
            }
            $this->putState($key, $next);
            return CommitResult::Committed;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function claim(int $leaseSeconds): ?Delivery
    {
        $result = $this->poll($leaseSeconds);
        return $result instanceof Delivery ? $result : null;
    }

    public function poll(int $leaseSeconds): Delivery|OutboxPollStatus
    {
        if (!$this->deliveryLimits->acceptsLease($leaseSeconds)) {
            throw new InvalidArgumentException('Lease outside the configured duration range.');
        }
        $sample = Time::microseconds($this->clock->now());
        $gc = self::suspendCollection();
        try {
            $now = $this->observeLeaseClock($sample);
            $exhausted = [];
            foreach ($this->pendingIndex->eligible($now) as $id) {
                $entry = $this->outbox[$id];
                if ($this->maxDeliveryAttempts !== null && $entry->attempts >= $this->maxDeliveryAttempts) {
                    // Stop before preparing another exhausted item. A fresh entry
                    // immediately following a full batch can still be acquired.
                    if ($this->maxQuarantinesPerClaim !== null && count($exhausted) >= $this->maxQuarantinesPerClaim) {
                        break;
                    }
                    // The last acquisition token stays available after release but
                    // without a live deadline it grants no authority. Derive a distinct
                    // failure generation so stale administrative requests cannot settle
                    // a later failure after redrive.
                    $token = $entry->token ?? throw new ScheduleContractException('Exhausted occurrence has no acquisition token.');
                    $exhausted[$id] = new FailedOccurrence(
                        $entry->occurrence,
                        hash('sha256', "componenta-scheduler:failure:v1\0" . $token),
                        $entry->attempts,
                        Time::atMicroseconds($now),
                    );
                    continue;
                }
                $until = self::deadline($now, $leaseSeconds);
                if ($this->claimSequence === PHP_INT_MAX || $entry->attempts === PHP_INT_MAX) {
                    throw new CapacityException('Claim sequence or attempt counter exhausted.');
                }
                $sequence = $this->claimSequence + 1;
                $token = bin2hex(random_bytes(16)) . ':' . $sequence;
                $attempt = $entry->attempts + 1;
                $delivery = new Delivery($entry->occurrence, $token, Time::atMicroseconds($until), $attempt);
                $claimed = new PendingOccurrence($entry->occurrence, $entry->availableAt, $token, $until, $attempt);
                // Commit prepared maintenance only after all fallible claim preparation.
                $this->quarantine($exhausted);
                // Rotate the acquired item behind other pending entries. A poison
                // occurrence cannot indefinitely monopolize a finite eligible set.
                $this->appendPending($id, $claimed);
                $this->claimSequence = $sequence;
                return $delivery;
            }
            $this->quarantine($exhausted);
            return $exhausted === [] ? OutboxPollStatus::Idle : OutboxPollStatus::MaintenancePerformed;
        } finally {
            self::restoreCollection($gc);
        }
    }

    /** @param array<string, FailedOccurrence> $exhausted */
    private function quarantine(array $exhausted): void
    {
        if ($exhausted !== []) {
            $this->failureOrder = null;
        }
        foreach ($exhausted as $id => $failure) {
            $this->failed[$id] = $failure;
            $this->removePending($id);
        }
    }

    /** Update authoritative entries and their derived index without callbacks. */
    private function appendPending(string $id, PendingOccurrence $entry): void
    {
        $this->outbox[$id] = $entry;
        $this->pendingIndex->append($id, max($entry->availableAt, $entry->leaseUntil ?? 0));
    }

    private function updatePending(string $id, PendingOccurrence $entry): void
    {
        $this->outbox[$id] = $entry;
        $this->pendingIndex->update($id, max($entry->availableAt, $entry->leaseUntil ?? 0));
    }

    private function removePending(string $id): void
    {
        unset($this->outbox[$id]);
        $this->pendingIndex->remove($id);
    }

    /** Process-local observation; unlike a remote store this reads only object state.
     *
     * @phpstan-pure
     */
    public function failure(string $occurrenceId): ?FailedOccurrence
    {
        return $this->failed[$occurrenceId] ?? null;
    }

    public function failures(?string $afterId = null, int $limit = 100): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Invalid failure page limit.');
        }
        $gc = self::suspendCollection();
        try {
            if ($this->failureOrder === null) {
                $ids = array_keys($this->failed);
                sort($ids, SORT_STRING);
                $this->failureOrder = $ids;
            }
            $ids = $this->failureOrder;
            $low = 0;
            if ($afterId !== null) {
                // Upper bound also accepts cursors which are not stored IDs.
                $high = count($ids);
                while ($low < $high) {
                    $mid = $low + intdiv($high - $low, 2);
                    if (strcmp($ids[$mid], $afterId) <= 0) {
                        $low = $mid + 1;
                    } else {
                        $high = $mid;
                    }
                }
            }
            $page = [];
            foreach (array_slice($ids, $low, $limit) as $id) {
                $page[] = $this->failed[$id];
            }
            return $page;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function redrive(FailedOccurrence $failure): bool
    {
        $gc = self::suspendCollection();
        try {
            $id = $failure->occurrence->id;
            $stored = $this->failed[$id] ?? null;
            if ($stored === null || $stored->failureId !== $failure->failureId) {
                return false;
            }
            $entry = new PendingOccurrence($stored->occurrence, Time::MIN);
            unset($this->failed[$id]);
            $this->failureOrder = null;
            $this->appendPending($id, $entry);
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function discard(FailedOccurrence $failure): bool
    {
        $gc = self::suspendCollection();
        try {
            $id = $failure->occurrence->id;
            $stored = $this->failed[$id] ?? null;
            if ($stored === null || $stored->failureId !== $failure->failureId) {
                return false;
            }
            unset($this->failed[$id]);
            $this->failureOrder = null;
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery
    {
        if (!$this->deliveryLimits->acceptsLease($leaseSeconds)) {
            throw new InvalidArgumentException('Lease outside the configured duration range.');
        }
        $sample = Time::microseconds($this->clock->now());
        $gc = self::suspendCollection();
        try {
            $now = $this->observeLeaseClock($sample);
            $id = $delivery->occurrence->id;
            $entry = $this->outbox[$id] ?? null;
            if ($entry === null || $entry->token === null || $entry->leaseUntil === null || !self::owns($entry, $delivery, $now)) {
                return null;
            }
            $until = max($entry->leaseUntil, self::deadline($now, $leaseSeconds));
            $renewed = new Delivery($entry->occurrence, $entry->token, Time::atMicroseconds($until), $entry->attempts);
            if ($until !== $entry->leaseUntil) {
                $this->updatePending($id, new PendingOccurrence($entry->occurrence, $entry->availableAt, $entry->token, $until, $entry->attempts));
            }
            return $renewed;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function acknowledge(Delivery $delivery): bool
    {
        $sample = Time::microseconds($this->clock->now());
        $gc = self::suspendCollection();
        try {
            $now = $this->observeLeaseClock($sample);
            $id = $delivery->occurrence->id;
            $entry = $this->outbox[$id] ?? null;
            if (!self::owns($entry, $delivery, $now)) {
                return false;
            }
            $this->removePending($id);
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    public function release(Delivery $delivery, int $delaySeconds = 0): bool
    {
        if (!$this->deliveryLimits->acceptsDelay($delaySeconds)) {
            throw new InvalidArgumentException('Delay outside the configured duration range.');
        }
        $sample = Time::microseconds($this->clock->now());
        $gc = self::suspendCollection();
        try {
            $now = $this->observeLeaseClock($sample);
            $id = $delivery->occurrence->id;
            $entry = $this->outbox[$id] ?? null;
            if ($entry === null || !self::owns($entry, $delivery, $now)) {
                return false;
            }
            $this->updatePending($id, new PendingOccurrence($entry->occurrence, self::deadline($now, $delaySeconds), token: $entry->token, attempts: $entry->attempts));
            return true;
        } finally {
            self::restoreCollection($gc);
        }
    }

    private static function owns(?PendingOccurrence $entry, Delivery $delivery, int $now): bool
    {
        return $entry !== null && $entry->token !== null && $entry->token === $delivery->token && $entry->leaseUntil !== null && $entry->leaseUntil > $now;
    }

    private function observeLeaseClock(int $sample): int
    {
        // The injected clock was sampled outside the critical section. A
        // reentrant clock may have advanced the high-water mark in the meantime.
        // Never allow an observed expiry to be undone by wall-clock rollback.
        $this->leaseClockSample = $sample;
        return $this->leaseClock = max($this->leaseClock, $sample);
    }

    /**
     * Suppress automatic cycle collection only while reading or changing related
     * authoritative structures. Otherwise PHP can invoke an unrelated object's
     * destructor between a revision/token check and the final indexed write.
     * No user callbacks, lazy autoloading or Fiber suspension belong inside.
     */
    private static function suspendCollection(): bool
    {
        $enabled = \gc_enabled();
        if ($enabled) {
            \gc_disable();
        }
        return $enabled;
    }

    private static function restoreCollection(bool $enabled): void
    {
        if ($enabled) {
            \gc_enable();
        }
    }

    private static function deadline(int $now, int $seconds): int
    {
        // Check before multiplying, even with unlimited policy ceilings.
        if ($seconds > intdiv(Time::MAX_MICROS - $now, Time::MICROS_PER_SECOND)) {
            throw new InvalidArgumentException('Deadline exceeds supported epoch.');
        }
        return $now + $seconds * Time::MICROS_PER_SECOND;
    }

    private static function nextRevision(ScheduleState $state): int
    {
        if ($state->revision === PHP_INT_MAX) {
            throw new CapacityException('Revision exhausted.');
        }
        return $state->revision + 1;
    }
}
