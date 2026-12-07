<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum PublishResult
{
    /** No acquisition in this poll; maintenance may have occurred and work may remain. */
    case Idle;
    case Published;
    case LeaseLost;
}
