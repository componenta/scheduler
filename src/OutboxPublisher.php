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
        private DeliveryLimits $deliveryLimits = new DeliveryLimits(),
    ) {
        if (!$deliveryLimits->acceptsLease($leaseSeconds)) {
            throw new InvalidArgumentException('Lease outside the configured duration range.');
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
        return $this->publish($delivery);
    }

    /** Poll once, preserving maintenance-only progress when supported by the store. */
    public function pollOne(): PublishPollResult
    {
        if (!$this->store instanceof PollingOutboxStoreInterface) {
            return match ($this->publishOne()) {
                PublishResult::Idle => PublishPollResult::IndeterminateIdle,
                PublishResult::Published => PublishPollResult::Published,
                PublishResult::LeaseLost => PublishPollResult::LeaseLost,
            };
        }
        $result = $this->store->poll($this->leaseSeconds);
        if ($result instanceof OutboxPollStatus) {
            return match ($result) {
                OutboxPollStatus::Idle => PublishPollResult::Idle,
                OutboxPollStatus::MaintenancePerformed => PublishPollResult::MaintenancePerformed,
            };
        }
        return $this->publish($result) === PublishResult::Published
            ? PublishPollResult::Published : PublishPollResult::LeaseLost;
    }

    private function publish(Delivery $delivery): PublishResult
    {
        try {
            $this->dispatcher->dispatch($delivery->occurrence);
        } catch (Throwable $failure) {
            if ($this->retryPolicy !== null) {
                try {
                    $delay = $this->retryPolicy->delayAfterFailure($delivery->occurrence, $delivery->attempt, $failure);
                    if ($delay !== null) {
                        if (!$this->deliveryLimits->acceptsDelay($delay)) {
                            throw new ScheduleContractException('Retry policy returned a delay outside the configured duration range.');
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
