<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum RegistrationStatus
{
    case Unknown;
    case Registered;
    case Retired;
}
