<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Policy for a matching local time that does not exist due to a forward offset change. */
enum CronGapPolicy: string
{
    case Skip = 'skip';
    case AtTransition = 'at-transition';
}
