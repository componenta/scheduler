<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Exception\PublicationRecoveryException;
use Componenta\Scheduler\Exception\ScheduleContractException;
use InvalidArgumentException;
use Throwable;

final readonly class OutboxPublisher
{
    public function __construct(
        private OutboxStoreInterface $store,
        private TaskDispatcherInterface $dispatcher,
        private int $leaseSeconds = 60,
        private ?PublicationRetryPolicyInterface $retryPolicy = null,
    ) {
        if ($leaseSeconds < 1 || $leaseSeconds > 604800) {
            throw new InvalidArgumentException('Lease must be 1..604800 seconds.');
        }
    }

    /**
     * Dispatch one claim at most. A thrown dispatch failure propagates unchanged
     * unless explicit recovery also throws. No inline retry or automatic heartbeat.
     */
    public function publishOne(): PublishResult
    {
        $delivery = $this->store->claim($this->leaseSeconds);
        if ($delivery === null) {
            return PublishResult::Idle;
        }
        try {
            $this->dispatcher->dispatch($delivery->occurrence);
        } catch (Throwable $failure) {
            if ($this->retryPolicy !== null) {
                try {
                    $delay = $this->retryPolicy->delayAfterFailure($delivery->occurrence, $delivery->attempt, $failure);
                    if ($delay !== null) {
                        if ($delay < 0 || $delay > 604800) {
                            throw new ScheduleContractException('Retry policy returned a delay outside 0..604800 seconds.');
                        }
                        // False means ownership was lost: never settle a newer claim.
                        $this->store->release($delivery, $delay);
                    }
                } catch (Throwable $recoveryFailure) {
                    throw new PublicationRecoveryException($failure, $recoveryFailure);
                }
            }
            throw $failure;
        }
        return $this->store->acknowledge($delivery) ? PublishResult::Published : PublishResult::LeaseLost;
    }
}
