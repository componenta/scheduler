<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

/**
 * Derived pending-outbox index. Waiting entries are ordered by eligibility time,
 * ready entries by insertion/rotation order. Only claim observes and promotes
 * waiting entries; other operations can update their deadline without changing
 * order. No user callbacks are invoked by this index.
 *
 * @internal
 */
final class PendingIndex
{
    private readonly IndexedMinHeap $waiting;
    private readonly IndexedMinHeap $ready;
    /** @var array<string, int> In insertion/rotation order. */
    private array $orders = [];
    private int $lastOrder = 0;
    private int $observed = 0;

    public function __construct()
    {
        $this->waiting = new IndexedMinHeap();
        $this->ready = new IndexedMinHeap();
    }

    /** Append a new entry or rotate an acquired entry to the end. */
    public function append(string $id, int $eligibleAt): void
    {
        $this->remove($id);
        if ($this->lastOrder === PHP_INT_MAX) {
            $this->rebaseOrders();
        }
        $this->orders[$id] = ++$this->lastOrder;
        $this->update($id, $eligibleAt);
    }

    /** Update an existing entry's eligibility without changing its order. */
    public function update(string $id, int $eligibleAt): void
    {
        $order = $this->orders[$id];
        if ($eligibleAt <= $this->observed) {
            $this->waiting->remove($id);
            $this->ready->set($id, $order);
        } else {
            $this->ready->remove($id);
            $this->waiting->set($id, $eligibleAt);
        }
    }

    public function remove(string $id): void
    {
        unset($this->orders[$id]);
        $this->waiting->remove($id);
        $this->ready->remove($id);
    }

    /**
     * Advance the derived readiness watermark, then traverse eligible IDs in
     * rotation order. If a positive promotion budget is exhausted with more
     * due waiting entries, yield nothing rather than expose a partial order.
     * The authoritative clock has already been sampled by the
     * store. The caller must not mutate this index and resume this traversal.
     *
     * @return \Generator<int, string, mixed, void>
     */
    public function eligible(int $now, ?int $maxPromotions = null): \Generator
    {
        $this->observed = max($this->observed, $now);
        $remaining = $maxPromotions;
        while (($id = $this->waiting->firstAtOrBefore($this->observed)) !== null) {
            if ($remaining === 0) {
                return;
            }
            $this->waiting->remove($id);
            $this->ready->set($id, $this->orders[$id]);
            if ($remaining !== null) {
                --$remaining;
            }
        }
        yield from $this->ready->keysAtOrBefore(PHP_INT_MAX);
    }

    /** Renumber internal priorities at overflow without changing order. */
    private function rebaseOrders(): void
    {
        $order = 0;
        foreach ($this->orders as $id => $previous) {
            $this->orders[$id] = ++$order;
            if ($this->ready->contains($id)) {
                $this->ready->set($id, $order);
            }
        }
        $this->lastOrder = $order;
    }
}
