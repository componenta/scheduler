<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use DateTimeImmutable;

interface ScheduleStoreInterface
{
    /** Register a new generation (revision 0); false on duplicate ID, without changes. */
    public function register(ScheduleState $initial): bool;

    public function state(string $taskId): ?ScheduleState;

    /** Pause/resume atomically; false if missing. Existing outbox items are unaffected. */
    public function setPaused(string $taskId, bool $paused): bool;

    /**
     * Advisory snapshot, ordered by next instant then binary task ID.
     *
     * @return list<ScheduleState>
     */
    public function due(DateTimeImmutable $at, int $limit): array;

    /** Compare revision and cursor, stage all occurrences and advance in ONE transaction.
     * Conflict/Capacity have no effects. Exceptions may mean unknown commit; re-read state.
     * Caller is a trusted planner and must use a snapshot from this store authority.
     * The store owns atomicity and occurrence identity.
     */
    public function commit(SchedulePlan $plan): CommitResult;
}
