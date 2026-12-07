<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

/** A node of the augmented waiting-order AVL tree. @internal */
final class WaitingOrderNode
{
    public ?self $left = null;
    public ?self $right = null;
    public int $height = 1;
    public int $earliest;

    public function __construct(public int $order, public string $id, public int $eligibleAt)
    {
        $this->earliest = $eligibleAt;
    }

    public function refresh(): void
    {
        $this->height = 1 + max($this->left?->height ?? 0, $this->right?->height ?? 0);
        $this->earliest = min($this->eligibleAt, $this->left?->earliest ?? PHP_INT_MAX, $this->right?->earliest ?? PHP_INT_MAX);
    }
}
