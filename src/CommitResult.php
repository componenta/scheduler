<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum CommitResult
{
    case Committed;
    case Conflict;
    case Capacity;
}
