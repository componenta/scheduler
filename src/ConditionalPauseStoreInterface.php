<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Optional capability required by PlanningFailurePolicy::PauseFailed. */
interface ConditionalPauseStoreInterface extends ScheduleStoreInterface
{
    /**
     * Atomically pause the matching active, non-exhausted snapshot from this
     * authority and advance its revision. Preserve its cursor and staged work.
     * False means stale, foreign, missing, paused or exhausted; no change.
     * An exception can mean unknown settlement; reconcile before retrying.
     *
     * @phpstan-impure
     */
    public function pauseIfCurrent(ScheduleState $expected): bool;
}
