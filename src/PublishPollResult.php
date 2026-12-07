<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Detailed publication outcomes; does not change the legacy PublishResult enum. */
enum PublishPollResult
{
    /** No eligible work at the storage observation, not an empty-queue guarantee. */
    case Idle;
    /** No acquisition, but storage made maintenance progress. Poll again. */
    case MaintenancePerformed;
    /** A legacy store returned null; maintenance and readiness are unknown. */
    case IndeterminateIdle;
    case Published;
    case LeaseLost;
}
