<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum RetirementResult
{
    case Retired;
    case AlreadyRetired;
    case Missing;
    case Capacity;
}
