<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Scope is planning only, not storage failures or actual task execution. */
enum PlanningFailurePolicy
{
    case FailFast;
    case Continue;
    case PauseFailed;
}
