<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Throwable;

/** Select deferred publication after a thrown dispatcher error, not business execution retry. */
interface PublicationRetryPolicyInterface
{
    /**
     * Return a nonnegative delay within the publisher/store's configured policy
     * and supported time domain, or null to leave the existing claim
     * to expire normally. Called once per thrown dispatch failure. Attempt counts
     * acquisitions in the current delivery cycle. No lease authority is supplied.
     * The downstream effect may already have occurred; preserve occurrence identity.
     */
    public function delayAfterFailure(Occurrence $occurrence, int $attempt, Throwable $failure): ?int;
}
