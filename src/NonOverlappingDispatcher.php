<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\OverlapException;

/**
 * Local synchronous dispatch guard. Only calls through this same instance are coordinated.
 * Does not prevent overlapping queue workers or cross-process execution.
 */
final class NonOverlappingDispatcher implements TaskDispatcherInterface
{
    /** @var array<string, true> */
    private array $active = [];

    public function __construct(private readonly TaskDispatcherInterface $inner) {}

    // Active dispatch ownership belongs to this live instance only.
    private function __clone() {}

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('A live dispatch guard cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A live dispatch guard cannot be restored by unserialization.');
    }

    public function dispatch(Occurrence $occurrence): void
    {
        $key = 'task:' . $occurrence->taskId;
        if (isset($this->active[$key])) {
            throw new OverlapException('Task already dispatching locally.');
        }
        $this->active[$key] = true;
        try {
            $this->inner->dispatch($occurrence);
        } finally {
            unset($this->active[$key]);
        }
    }
}
