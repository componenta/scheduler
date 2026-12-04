<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum ReplacementResult
{
    case Replaced;
    case AlreadyReplaced;
    case Missing;
    case Retired;
    case DuplicateId;
    case Capacity;
}
