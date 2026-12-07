<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\CapacityException;
use Componenta\Scheduler\Exception\PlanningRecoveryException;
use Componenta\Scheduler\Exception\ScheduleContractException;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Throwable;

final readonly class Scheduler
{
    /** @deprecated Default policy ceiling, not a universal maximum. */
    public const MAX_SCHEDULES_PER_TICK = PlanningLimits::DEFAULT_MAX_SCHEDULES;

    private ?ConditionalPauseStoreInterface $pauseStore;

    public function __construct(
        private ScheduleStoreInterface $store,
        private ClockInterface $clock,
        private Planner $planner = new Planner(),
        private PlanningFailurePolicy $failurePolicy = PlanningFailurePolicy::FailFast,
        private CapacityRecoveryPolicy $capacityRecovery = CapacityRecoveryPolicy::Block,
    ) {
        if ($failurePolicy === PlanningFailurePolicy::PauseFailed) {
            if (!$store instanceof ConditionalPauseStoreInterface) {
                throw new InvalidArgumentException('PauseFailed requires a conditional pause store.');
            }
            $this->pauseStore = $store;
        } else {
            $this->pauseStore = null;
        }
    }

    /** The first occurrence at or after startAt is eligible. */
    public function register(ScheduledTask $task, DateTimeImmutable $startAt): bool
    {
        return $this->store->register(self::initialState($task, $startAt));
    }

    public function status(string $taskId): RegistrationStatus
    {
        return $this->store->status($taskId);
    }

    public function retire(string $taskId): RetirementResult
    {
        return $this->store->retire($taskId);
    }

    /** Replacement uses a new generation ID; its cursor is independent of the old one. */
    public function replace(string $taskId, ScheduledTask $replacement, DateTimeImmutable $startAt): ReplacementResult
    {
        if ($taskId === $replacement->id) {
            throw new InvalidArgumentException('Replacement requires a new generation ID.');
        }
        return $this->store->replace($taskId, self::initialState($replacement, $startAt));
    }

    private static function initialState(ScheduledTask $task, DateTimeImmutable $startAt): ScheduleState
    {
        $first = Time::atOrAfter($task->schedule, Time::exact($startAt));
        return new ScheduleState($task, 0, $first === null ? null : Time::at($first));
    }

    public function pause(string $taskId): bool
    {
        return $this->store->setPaused($taskId, true);
    }

    public function resume(string $taskId): bool
    {
        return $this->store->setPaused($taskId, false);
    }

    /** Sample the clock once. Commit each due snapshot successfully at most once in this tick. */
    public function tick(int $limit = 100, int $maxRunsPerTask = 100, ?int $maxPlannedRunsPerTick = null): TickReport
    {
        if (!$this->planner->limits->acceptsScheduleLimit($limit) || !$this->planner->limits->acceptsRunLimit($maxRunsPerTask) ||
            ($maxPlannedRunsPerTick !== null && $maxPlannedRunsPerTick < 1)) {
            throw new InvalidArgumentException('Tick limits exceed the configured positive range.');
        }
        $now = Time::at(Time::second($this->clock->now()));
        $states = $this->store->due($now, $limit);
        if (count($states) > $limit || !array_is_list($states)) {
            throw new ScheduleContractException('Invalid due batch.');
        }
        // Validate the batch before advancing any state.
        $seen = [];
        $previous = null;
        foreach ($states as $state) {
            if (!$state instanceof ScheduleState || $state->paused || $state->nextRun === null || $state->nextRun > $now || isset($seen[$state->task->id])) {
                throw new ScheduleContractException('Invalid or duplicate due snapshot.');
            }
            if ($previous !== null && ($state->nextRun < $previous->nextRun ||
                ($state->nextRun == $previous->nextRun && strcmp($state->task->id, $previous->task->id) <= 0))) {
                throw new ScheduleContractException('Due snapshots are not ordered by cursor and task ID.');
            }
            $seen[$state->task->id] = true;
            $previous = $state;
        }
        $examined = $advanced = $staged = $conflicts = $blocked = 0;
        $remaining = $maxPlannedRunsPerTick;
        $failures = [];
        foreach ($states as $state) {
            if ($remaining === 0) {
                break;
            }
            ++$examined;
            $allowance = $remaining === null ? $maxRunsPerTask : min($remaining, $maxRunsPerTask);
            try {
                $plan = $this->planner->plan($state, $now, $allowance);
            } catch (Throwable $failure) {
                if ($this->failurePolicy === PlanningFailurePolicy::FailFast) {
                    throw $failure;
                }
                try {
                    $paused = $this->pauseStore?->pauseIfCurrent($state);
                } catch (Throwable $recoveryFailure) {
                    throw new PlanningRecoveryException($failure, $recoveryFailure);
                }
                // A failed plan may already have consumed its entire allowance.
                if ($remaining !== null) {
                    $remaining -= $allowance;
                }
                $failures[] = new PlanningFailure($state->task->id, $state->revision, $failure, $paused);
                continue;
            }
            if ($remaining !== null) {
                // Charge the original proposal even if storage later rejects or
                // reduces it. Only planning slots, not commit attempts, are bounded.
                $remaining -= count($plan->runTimes);
            }
            while (true) {
                $runs = count($plan->runTimes);
                if ($runs > PHP_INT_MAX - $staged) {
                    throw new CapacityException('Tick staged counter exhausted.');
                }
                $result = $this->store->commit($plan);
                if ($result !== CommitResult::Capacity || $this->capacityRecovery !== CapacityRecoveryPolicy::ReduceBatch || $runs < 2) {
                    break;
                }
                // A confirmed Capacity has no effects. Retain the original snapshot
                // and observation; the first omitted occurrence becomes the cursor.
                // Never re-run schedule callbacks or retry a conflict/exception.
                $prefix = intdiv($runs, 2);
                $plan = new SchedulePlan($plan->expected, $plan->observedAt, $plan->runTimes[$prefix], array_slice($plan->runTimes, 0, $prefix));
            }
            switch ($result) {
                case CommitResult::Committed: ++$advanced; $staged += $runs; break;
                case CommitResult::Conflict: ++$conflicts; break;
                case CommitResult::Capacity: ++$blocked; break;
            }
        }
        return new TickReport($now, $examined, $advanced, $staged, $conflicts, $blocked, $failures, count($states) - $examined);
    }
}
