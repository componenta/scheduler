<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Policy for a matching local time with multiple absolute representations. */
enum CronFoldPolicy: string
{
    case Both = 'both';
    case Earlier = 'earlier';
    case Later = 'later';
    case Skip = 'skip';
}
