<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** Immutable proposal; the store must atomically compare the snapshot revision and stage its runs. */
final readonly class SchedulePlan
{
    public DateTimeImmutable $observedAt;
    public ?DateTimeImmutable $nextRun;
    /** @var list<DateTimeImmutable> */
    public array $runTimes;

    /** @param array<array-key, mixed> $runTimes */
    public function __construct(public ScheduleState $expected, DateTimeImmutable $observedAt, ?DateTimeImmutable $nextRun, array $runTimes)
    {
        $now = Time::exact($observedAt);
        if ($expected->paused || $expected->nextRun === null || Time::exact($expected->nextRun) > $now) {
            throw new InvalidArgumentException('Plan requires a due active state.');
        }
        $first = Time::exact($expected->nextRun);
        $next = $nextRun === null ? null : Time::exact($nextRun);
        if ($next !== null && $next <= $first) {
            throw new InvalidArgumentException('Cursor must advance.');
        }
        if (!array_is_list($runTimes) || count($runTimes) > Planner::MAX_RUNS) {
            throw new InvalidArgumentException('Invalid run list.');
        }
        $normalized = [];
        $previous = $first - 1;
        foreach ($runTimes as $time) {
            if (!$time instanceof DateTimeImmutable) {
                throw new InvalidArgumentException('Invalid run time.');
            }
            $second = Time::exact($time);
            if ($second <= $previous || $second > $now || ($next !== null && $second >= $next)) {
                throw new InvalidArgumentException('Run times must be increasing, due and below the new cursor.');
            }
            $normalized[] = Time::at($second);
            $previous = $second;
        }
        if ($normalized === [] && $next !== null && $next <= $now) {
            throw new InvalidArgumentException('An empty plan must move beyond the observed instant or exhaust the schedule.');
        }
        $this->runTimes = $normalized;
        $this->observedAt = Time::at($now);
        $this->nextRun = $next === null ? null : Time::at($next);
    }
}
