<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\ScheduleContractException;
use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Pure planning, with no side effects on stores or dispatchers. */
final class Planner
{
    public const MAX_RUNS = 1000;

    public function plan(ScheduleState $state, DateTimeImmutable $now, int $limit): SchedulePlan
    {
        if ($limit < 1 || $limit > self::MAX_RUNS) {
            throw new InvalidArgumentException('Run limit must be 1..1000.');
        }
        $observed = Time::second($now);
        if ($state->paused || $state->nextRun === null || Time::exact($state->nextRun) > $observed) {
            throw new InvalidArgumentException('State is not due.');
        }
        $cursor = Time::exact($state->nextRun);
        $schedule = $state->task->schedule;
        $runs = [];
        if ($state->task->missedRunPolicy === MissedRunPolicy::Latest) {
            $latest = Time::previous($schedule, $observed);
            if ($latest === null || $latest < $cursor) {
                throw new ScheduleContractException('Latest occurrence precedes the stored cursor.');
            }
            $runs[] = Time::at($latest);
            $cursor = Time::next($schedule, $latest);
            if ($cursor !== null && $cursor <= $observed) {
                throw new ScheduleContractException('Next and previous schedule queries disagree.');
            }
        } else {
            if ($state->task->missedRunPolicy === MissedRunPolicy::Skip) {
                $grace = $state->task->graceSeconds ?? throw new \LogicException('Skip requires grace.');
                $cutoff = max(Time::MIN, $observed - $grace);
                if ($cursor < $cutoff) { $cursor = Time::atOrAfter($schedule, $cutoff); }
            }
            while ($cursor !== null && $cursor <= $observed && count($runs) < $limit) {
                $runs[] = Time::at($cursor);
                $cursor = Time::next($schedule, $cursor);
            }
        }
        return new SchedulePlan($state, Time::at($observed), $cursor === null ? null : Time::at($cursor), $runs);
    }
}
