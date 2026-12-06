<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use InvalidArgumentException;

/** Policy ceilings, not actual batch sizes. Every call still has a finite positive limit. */
final readonly class PlanningLimits
{
    public const DEFAULT_MAX_SCHEDULES = 1000;
    public const DEFAULT_MAX_RUNS = 1000;

    public function __construct(
        public ?int $maxSchedulesPerTick = self::DEFAULT_MAX_SCHEDULES,
        public ?int $maxRunsPerTask = self::DEFAULT_MAX_RUNS,
    ) {
        if (($maxSchedulesPerTick !== null && $maxSchedulesPerTick < 1) || ($maxRunsPerTask !== null && $maxRunsPerTask < 1)) {
            throw new InvalidArgumentException('Planning limits must be positive or null.');
        }
    }

    public static function unlimited(): self
    {
        return new self(null, null);
    }

    public function acceptsScheduleLimit(int $limit): bool
    {
        return $limit > 0 && ($this->maxSchedulesPerTick === null || $limit <= $this->maxSchedulesPerTick);
    }

    public function acceptsRunLimit(int $limit): bool
    {
        return $limit > 0 && ($this->maxRunsPerTask === null || $limit <= $this->maxRunsPerTask);
    }
}
