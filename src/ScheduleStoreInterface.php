<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use DateTimeImmutable;

interface ScheduleStoreInterface
{
    /**
     * Register an active revision-zero generation; false on any registered or retired ID.
     *
     * @phpstan-impure
     */
    public function register(ScheduleState $initial): bool;

    /**
     * Return the registered snapshot, or null for unknown or retired generations.
     *
     * @phpstan-impure
     */
    public function state(string $taskId): ?ScheduleState;

    /**
     * Distinguish an unknown generation from one retired permanently by this authority.
     *
     * @phpstan-impure
     */
    public function status(string $taskId): RegistrationStatus;

    /**
     * Retire the current generation permanently. No effect on non-success. Previously staged work is unaffected.
     *
     * @phpstan-impure
     */
    public function retire(string $taskId): RetirementResult;

    /**
     * Atomically retire the old generation and register a different, unused active generation
     * at revision zero. AlreadyReplaced confirms the same successor ID, not content equality
     * or its continued activity. All other non-success outcomes leave state unchanged.
     * Existing outbox items are unaffected. Exceptions may mean unknown commit.
     *
     * @phpstan-impure
     */
    public function replace(string $taskId, ScheduleState $initial): ReplacementResult;

    /**
     * Pause/resume atomically; false if missing. Existing outbox items are unaffected.
     *
     * @phpstan-impure
     */
    public function setPaused(string $taskId, bool $paused): bool;

    /**
     * Advisory snapshot, ordered by next instant then binary task ID.
     *
     * @return list<ScheduleState>
     *
     * @phpstan-impure
     */
    public function due(DateTimeImmutable $at, int $limit): array;

    /** Compare revision and cursor, stage all occurrences and advance in ONE transaction.
     * Conflict/Capacity have no effects. Exceptions may mean unknown commit; re-read state.
     * Caller is a trusted planner and must use a snapshot from this store authority.
     * The store owns atomicity and occurrence identity.
     *
     * @phpstan-impure
     */
    public function commit(SchedulePlan $plan): CommitResult;
}
