<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

interface TaskDispatcherInterface
{
    /** Return only after confirmed downstream acceptance; throw on unknown/failure.
     * Repeated calls may carry the same occurrence ID. Preserve it for deduplication.
     */
    public function dispatch(Occurrence $occurrence): void;
}
