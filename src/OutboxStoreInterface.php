<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

interface OutboxStoreInterface
{
    /** Atomically claim one available occurrence for a positive lease duration, or return null.
     * Enforce the adapter's configured duration ceiling and representable deadline.
     * The portable default profile permits 1..604800 seconds.
     * Every acquisition receives a fresh token and increments the occurrence's attempt
     * count, beginning at one (or one after an administrative redrive). Expiration uses
     * the store's time authority. A bounded delivery profile may also quarantine
     * exhausted eligible records without issuing a claim. Null means no acquisition,
     * not necessarily no maintenance; quarantined records are retained. A maintenance
     * budget may stop a poll before other eligible work is reached.
     *
     * @phpstan-impure
     */
    public function claim(int $leaseSeconds): ?Delivery;

    /**
     * Extend the current unexpired claim to max(existing deadline, store time + lease).
     * The same token and attempt are retained; earlier snapshots of this acquisition
     * remain valid until release, acknowledgement or expiry. Return null if stale.
     * Duration must fit the configured lease policy and supported time domain.
     * No mutation on invalid input or stale ownership.
     * A remote exception may mean unknown renewal; it does not prove ownership.
     *
     * @phpstan-impure
     */
    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery;

    /** Remove only if the token is current and the lease is strictly unexpired.
     * False means stale, expired or absent; no mutation to the occurrence.
     * An exception can mean unknown settlement. Never replace the occurrence ID.
     *
     * @phpstan-impure
     */
    public function acknowledge(Delivery $delivery): bool;

    /**
     * Release the current unexpired claim and defer eligibility by a nonnegative
     * duration within the configured delay policy and supported time domain.
     *
     * @phpstan-impure
     */
    public function release(Delivery $delivery, int $delaySeconds = 0): bool;
}
