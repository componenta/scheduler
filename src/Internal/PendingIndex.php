<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

/**
 * Derived pending-outbox index. Ready entries use rotation order. Waiting uses
 * a deadline heap in eager mode or an augmented order tree in bounded mode.
 * Only claim observes and promotes waiting entries; other operations can
 * update their deadline without changing
 * order. No user callbacks are invoked by this index.
 *
 * @internal
 */
final class PendingIndex
{
    private IndexedMinHeap|WaitingOrderIndex $waiting;
    private readonly IndexedMinHeap $ready;
    /** @var array<string, int> In insertion/rotation order. */
    private array $orders = [];
    private int $lastOrder = 0;
    private int $observed = 0;
    private readonly int $promotionBudget;

    public function __construct(?int $maxPromotions = null)
    {
        $this->promotionBudget = $maxPromotions ?? PHP_INT_MAX;
        $this->waiting = $maxPromotions === null ? new IndexedMinHeap() : new WaitingOrderIndex();
        $this->ready = new IndexedMinHeap();
    }

    /** Append a new entry or rotate an acquired entry to the end. */
    public function append(string $id, int $eligibleAt): void
    {
        $this->remove($id);
        if ($this->lastOrder === PHP_INT_MAX) {
            $this->rebaseOrders();
        }
        $order = ++$this->lastOrder;
        $this->orders[$id] = $order;
        // remove() already cleared both indexes; no second lookup is needed.
        if ($eligibleAt <= $this->observed) {
            $this->ready->set($id, $order);
        } else {
            $this->putWaiting($id, $order, $eligibleAt);
        }
    }

    /** Update an existing entry's eligibility without changing its order. */
    public function update(string $id, int $eligibleAt): void
    {
        $order = $this->orders[$id];
        if ($eligibleAt <= $this->observed) {
            $this->removeWaiting($id, $order);
            $this->ready->set($id, $order);
        } else {
            $this->ready->remove($id);
            $this->putWaiting($id, $order, $eligibleAt);
        }
    }

    public function remove(string $id): void
    {
        $order = $this->orders[$id] ?? null;
        if ($order === null) {
            return;
        }
        unset($this->orders[$id]);
        if (!$this->ready->contains($id)) {
            $this->removeWaiting($id, $order);
        }
        $this->ready->remove($id);
    }

    private function putWaiting(string $id, int $order, int $eligibleAt): void
    {
        if ($this->waiting instanceof WaitingOrderIndex) {
            $this->waiting->set($order, $id, $eligibleAt);
        } else {
            $this->waiting->set($id, $eligibleAt);
        }
    }

    private function removeWaiting(string $id, int $order): void
    {
        if ($this->waiting instanceof WaitingOrderIndex) {
            $this->waiting->remove($order);
        } else {
            $this->waiting->remove($id);
        }
    }

    /**
     * Traverse a safe prefix of eligible IDs in global rotation order.
     * With a finite budget, promote the earliest eligible waiting orders first;
     * an unpromoted eligible order bounds the ready prefix strictly from above.
     * A nonempty eligible set therefore always supplies a nonempty prefix.
     * The caller must not mutate this index and resume this traversal.
     *
     * @return \Generator<int, string, mixed, void>
     */
    public function eligible(int $now): \Generator
    {
        $this->observed = max($this->observed, $now);
        if ($this->waiting instanceof WaitingOrderIndex) {
            $remaining = $this->promotionBudget;
            $maxOrder = PHP_INT_MAX;
            while (($entry = $this->waiting->firstEligible($this->observed)) !== null) {
                [$order, $id] = $entry;
                if ($remaining === 0) {
                    $maxOrder = $order - 1;
                    break;
                }
                $this->waiting->remove($order);
                $this->ready->set($id, $order);
                --$remaining;
            }
            yield from $this->ready->keysAtOrBefore($maxOrder);
            return;
        }
        while (($id = $this->waiting->firstAtOrBefore($this->observed)) !== null) {
            $this->waiting->remove($id);
            $this->ready->set($id, $this->orders[$id]);
        }
        yield from $this->ready->keysAtOrBefore(PHP_INT_MAX);
    }

    /** Renumber internal priorities at overflow without changing order. */
    private function rebaseOrders(): void
    {
        $order = 0;
        $waiting = $this->waiting instanceof WaitingOrderIndex ? new WaitingOrderIndex() : null;
        foreach ($this->orders as $id => $previous) {
            $this->orders[$id] = ++$order;
            if ($this->ready->contains($id)) {
                $this->ready->set($id, $order);
            } elseif ($waiting !== null && $this->waiting instanceof WaitingOrderIndex) {
                $deadline = $this->waiting->deadline($previous);
                if ($deadline !== null) {
                    $waiting->set($order, $id, $deadline);
                }
            }
        }
        if ($waiting !== null) {
            $this->waiting = $waiting;
        }
        $this->lastOrder = $order;
    }
}
