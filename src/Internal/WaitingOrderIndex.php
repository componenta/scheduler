<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

/**
 * Waiting entries indexed by unique positive rotation order. Each AVL subtree
 * records its minimum eligibility time, so the first eligible order is found
 * by following one root-to-leaf path, independent of the number now due.
 *
 * @internal
 */
final class WaitingOrderIndex
{
    private ?WaitingOrderNode $root = null;

    public function set(int $order, string $id, int $eligibleAt): void
    {
        $this->root = self::insert($this->root, $order, $id, $eligibleAt);
    }

    public function remove(int $order): void
    {
        $this->root = self::delete($this->root, $order);
    }

    public function deadline(int $order): ?int
    {
        $node = $this->root;
        while ($node !== null) {
            if ($order === $node->order) {
                return $node->eligibleAt;
            }
            $node = $order < $node->order ? $node->left : $node->right;
        }
        return null;
    }

    /** @return array{int, string}|null */
    public function firstEligible(int $now): ?array
    {
        $node = $this->root;
        while ($node !== null && $node->earliest <= $now) {
            if ($node->left !== null && $node->left->earliest <= $now) {
                $node = $node->left;
            } elseif ($node->eligibleAt <= $now) {
                return [$node->order, $node->id];
            } else {
                $node = $node->right;
            }
        }
        return null;
    }

    private static function insert(?WaitingOrderNode $node, int $order, string $id, int $eligibleAt): WaitingOrderNode
    {
        if ($node === null) {
            return new WaitingOrderNode($order, $id, $eligibleAt);
        }
        if ($order < $node->order) {
            $node->left = self::insert($node->left, $order, $id, $eligibleAt);
        } elseif ($order > $node->order) {
            $node->right = self::insert($node->right, $order, $id, $eligibleAt);
        } else {
            $node->id = $id;
            $node->eligibleAt = $eligibleAt;
        }
        return self::balance($node);
    }

    private static function delete(?WaitingOrderNode $node, int $order): ?WaitingOrderNode
    {
        if ($node === null) {
            return null;
        }
        if ($order < $node->order) {
            $node->left = self::delete($node->left, $order);
        } elseif ($order > $node->order) {
            $node->right = self::delete($node->right, $order);
        } else {
            if ($node->left === null) {
                return $node->right;
            }
            if ($node->right === null) {
                return $node->left;
            }
            $successor = $node->right;
            while ($successor->left !== null) {
                $successor = $successor->left;
            }
            $node->order = $successor->order;
            $node->id = $successor->id;
            $node->eligibleAt = $successor->eligibleAt;
            $node->right = self::delete($node->right, $successor->order);
        }
        return self::balance($node);
    }

    private static function balance(WaitingOrderNode $node): WaitingOrderNode
    {
        $node->refresh();
        $left = $node->left;
        $right = $node->right;
        $difference = ($left?->height ?? 0) - ($right?->height ?? 0);
        if ($difference > 1 && $left !== null) {
            $inner = $left->right;
            if ($inner !== null && $inner->height > ($left->left?->height ?? 0)) {
                $node->left = $left = self::rotateLeft($left, $inner);
            }
            return self::rotateRight($node, $left);
        }
        if ($difference < -1 && $right !== null) {
            $inner = $right->left;
            if ($inner !== null && $inner->height > ($right->right?->height ?? 0)) {
                $node->right = $right = self::rotateRight($right, $inner);
            }
            return self::rotateLeft($node, $right);
        }
        return $node;
    }

    private static function rotateLeft(WaitingOrderNode $node, WaitingOrderNode $pivot): WaitingOrderNode
    {
        $node->right = $pivot->left;
        $pivot->left = $node;
        $node->refresh();
        $pivot->refresh();
        return $pivot;
    }

    private static function rotateRight(WaitingOrderNode $node, WaitingOrderNode $pivot): WaitingOrderNode
    {
        $node->left = $pivot->right;
        $pivot->right = $node;
        $node->refresh();
        $pivot->refresh();
        return $pivot;
    }
}
