<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** A poll without acquisition, classified by the storage authority. */
enum OutboxPollStatus
{
    /** No eligible work at the poll's observation; future or leased work may remain. */
    case Idle;
    /** Confirmed maintenance progress without acquisition; poll again. */
    case MaintenancePerformed;
}
