<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use InvalidArgumentException;

final readonly class OutboxPublisher
{
    public function __construct(private OutboxStoreInterface $store, private TaskDispatcherInterface $dispatcher, private int $leaseSeconds = 60)
    {
        if ($leaseSeconds < 1 || $leaseSeconds > 604800) {
            throw new InvalidArgumentException('Lease must be 1..604800 seconds.');
        }
    }

    /** Dispatch failure propagates unchanged; the claim expires for retry with the same ID. */
    public function publishOne(): PublishResult
    {
        $delivery = $this->store->claim($this->leaseSeconds);
        if ($delivery === null) {
            return PublishResult::Idle;
        }
        $this->dispatcher->dispatch($delivery->occurrence);
        return $this->store->acknowledge($delivery) ? PublishResult::Published : PublishResult::LeaseLost;
    }
}
