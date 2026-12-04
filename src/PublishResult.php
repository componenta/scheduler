<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum PublishResult
{
    case Idle;
    case Published;
    case LeaseLost;
}
