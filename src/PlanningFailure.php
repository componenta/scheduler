<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Throwable;

/** A failed planning attempt against a specific observed generation/revision. */
final readonly class PlanningFailure
{
    public function __construct(
        public string $taskId,
        public int $revision,
        public Throwable $cause,
        /** Null: not attempted; false: snapshot no longer current; true: paused. */
        public ?bool $pauseApplied,
    ) {}
}
