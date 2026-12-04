<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

interface OutboxStoreInterface
{
    /** Atomically claim one available occurrence for 1..604800 seconds, or return null.
     * Every acquisition receives a fresh token. Expiration uses the store's time authority.
     */
    public function claim(int $leaseSeconds): ?Delivery;

    /** Remove only if the token is current and the lease is strictly unexpired.
     * False means stale, expired or absent; no mutation to the occurrence.
     * An exception can mean unknown settlement. Never replace the occurrence ID.
     */
    public function acknowledge(Delivery $delivery): bool;

    /** Release the current unexpired claim and defer eligibility by 0..604800 seconds. */
    public function release(Delivery $delivery, int $delaySeconds = 0): bool;
}
