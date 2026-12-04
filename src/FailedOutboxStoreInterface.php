<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

/** Administrative capability for an outbox with a bounded delivery profile. */
interface FailedOutboxStoreInterface
{
    /** @phpstan-impure */
    public function failure(string $occurrenceId): ?FailedOccurrence;

    /**
     * Observe at most 1..1000 records in binary occurrence ID order, strictly after
     * afterId when provided. Pages are advisory, not a single consistent snapshot.
     *
     * @return list<FailedOccurrence>
     *
     * @phpstan-impure
     */
    public function failures(?string $afterId = null, int $limit = 100): array;

    /** Atomically move the matching failure generation back to eligible pending work.
     * Preserve occurrence identity and content, reset its attempt count and clear
     * the previous claim. False means absent or stale failure; no mutation.
     * A remote exception may mean unknown commit. Reconcile before retrying.
     *
     * @phpstan-impure
     */
    public function redrive(FailedOccurrence $failure): bool;

    /** Permanently remove only the matching failure generation, not a newer one.
     * False means absent or stale failure. A remote exception may mean unknown commit.
     *
     * @phpstan-impure
     */
    public function discard(FailedOccurrence $failure): bool;
}
