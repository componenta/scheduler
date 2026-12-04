<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

enum MissedRunPolicy: string
{
    case CatchUp = 'catch-up';
    case Latest = 'latest';
    case Skip = 'skip';
}
