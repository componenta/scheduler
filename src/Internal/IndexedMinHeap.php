<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

/**
 * Mutable min-heap of unique string keys ordered by (integer priority, binary key).
 * All operations are internal, with no collaborator calls. Iteration is read-only;
 * callers must not mutate this heap and then resume an outstanding traversal.
 *
 * @internal
 */
final class IndexedMinHeap
{
    /** @var array<int, string> Dense zero-based heap; indexed writes replace existing slots. */
    private array $keys = [];
    /** @var array<string, int> */
    private array $positions = [];
    /** @var array<string, int> */
    private array $priorities = [];

    public function set(string $key, int $priority): void
    {
        $position = $this->positions[$key] ?? null;
        if ($position === null) {
            $position = count($this->keys);
            $this->keys[] = $key;
            $this->positions[$key] = $position;
            $this->priorities[$key] = $priority;
            $this->up($position);
            return;
        }
        $old = $this->priorities[$key];
        $this->priorities[$key] = $priority;
        if ($priority < $old) {
            $this->up($position);
        } elseif ($priority > $old) {
            $this->down($position);
        }
    }

    public function remove(string $key): void
    {
        $position = $this->positions[$key] ?? null;
        if ($position === null) {
            return;
        }
        $lastPosition = count($this->keys) - 1;
        $last = $this->keys[$lastPosition];
        array_pop($this->keys);
        unset($this->positions[$key], $this->priorities[$key]);
        if ($position === $lastPosition) {
            return;
        }
        $this->keys[$position] = $last;
        $this->positions[$last] = $position;
        if ($position > 0 && $this->less($last, $this->keys[intdiv($position - 1, 2)])) {
            $this->up($position);
        } else {
            $this->down($position);
        }
    }

    public function contains(string $key): bool
    {
        return isset($this->positions[$key]);
    }

    public function firstAtOrBefore(int $max): ?string
    {
        $first = $this->keys[0] ?? null;
        return $first !== null && $this->priorities[$first] <= $max ? $first : null;
    }

    /**
     * Return a bounded ordered prefix. For large requested fractions of the
     * heap, native array sorting avoids the PHP-level frontier overhead.
     *
     * @return list<string>
     */
    public function prefix(int $max, int $limit): array
    {
        if ($limit < 1 || $this->firstAtOrBefore($max) === null) {
            return [];
        }
        if ($limit >= 32 && $limit >= intdiv(count($this->keys) + 3, 4)) {
            $keys = [];
            $priorities = [];
            foreach ($this->keys as $key) {
                $priority = $this->priorities[$key];
                if ($priority <= $max) {
                    $keys[] = $key;
                    $priorities[] = $priority;
                }
            }
            // SORT_REGULAR compares native integers without a float conversion;
            // SORT_STRING imposes the same binary tie order as less().
            array_multisort($priorities, SORT_ASC, SORT_REGULAR, $keys, SORT_ASC, SORT_STRING);
            return array_slice($keys, 0, $limit);
        }
        $result = [];
        foreach ($this->keysAtOrBefore($max) as $key) {
            $result[] = $key;
            if (count($result) === $limit) {
                break;
            }
        }
        return $result;
    }

    /**
     * Traverse a bounded prefix in ascending order without copying or changing
     * the original heap. Only the frontier of visited nodes is materialized.
     *
     * @return \Generator<int, string, mixed, void>
     */
    public function keysAtOrBefore(int $max): \Generator
    {
        $key = $this->firstAtOrBefore($max);
        if ($key === null) {
            return;
        }
        yield $key;
        if (count($this->keys) === 1) {
            return;
        }
        $frontier = new self();
        while (true) {
            $left = 2 * $this->positions[$key] + 1;
            for ($i = $left; $i <= $left + 1 && $i < count($this->keys); ++$i) {
                $child = $this->keys[$i];
                $priority = $this->priorities[$child];
                if ($priority <= $max) {
                    $frontier->set($child, $priority);
                }
            }
            $key = $frontier->firstAtOrBefore($max);
            if ($key === null) {
                return;
            }
            $frontier->remove($key);
            yield $key;
        }
    }

    private function less(string $a, string $b): bool
    {
        $pa = $this->priorities[$a];
        $pb = $this->priorities[$b];
        return $pa < $pb || ($pa === $pb && strcmp($a, $b) < 0);
    }

    private function up(int $position): void
    {
        while ($position > 0) {
            $parent = intdiv($position - 1, 2);
            if (!$this->less($this->keys[$position], $this->keys[$parent])) {
                break;
            }
            $this->swap($position, $parent);
            $position = $parent;
        }
    }

    private function down(int $position): void
    {
        $size = count($this->keys);
        while (($left = 2 * $position + 1) < $size) {
            $right = $left + 1;
            $child = $right < $size && $this->less($this->keys[$right], $this->keys[$left]) ? $right : $left;
            if (!$this->less($this->keys[$child], $this->keys[$position])) {
                break;
            }
            $this->swap($position, $child);
            $position = $child;
        }
    }

    private function swap(int $a, int $b): void
    {
        $left = $this->keys[$a];
        $right = $this->keys[$b];
        $this->keys[$a] = $right;
        $this->keys[$b] = $left;
        $this->positions[$right] = $a;
        $this->positions[$left] = $b;
    }
}
