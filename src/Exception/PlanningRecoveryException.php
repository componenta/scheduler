<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Exception;

use RuntimeException;
use Throwable;

/** A planning error followed by a failed (possibly uncertain) conditional pause. */
final class PlanningRecoveryException extends RuntimeException implements SchedulerExceptionInterface
{
    public function __construct(
        public readonly Throwable $planningFailure,
        public readonly Throwable $recoveryFailure,
    ) {
        parent::__construct('Planning failed and conditional pause did not complete.', previous: $planningFailure);
    }
}
