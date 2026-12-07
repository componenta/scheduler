<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Optional capability to distinguish maintenance-only polls from definite idle. */
interface PollingOutboxStoreInterface extends OutboxStoreInterface
{
    /**
     * Same acquisition, time, atomicity and error guarantees as claim().
     * A non-delivery result must distinguish confirmed maintenance progress
     * from no eligible work at the authoritative observation. A legacy claim
     * maps either status to null. No second poll is performed implicitly.
     *
     * @phpstan-impure
     */
    public function poll(int $leaseSeconds): Delivery|OutboxPollStatus;
}
