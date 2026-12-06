<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use InvalidArgumentException;
use Throwable;

/** Explicit opt-in to a fixed release delay for every thrown dispatch failure. */
final readonly class FixedPublicationRetryPolicy implements PublicationRetryPolicyInterface
{
    public function __construct(public int $delaySeconds, DeliveryLimits $deliveryLimits = new DeliveryLimits())
    {
        if (!$deliveryLimits->acceptsDelay($delaySeconds)) {
            throw new InvalidArgumentException('Publication retry delay outside the configured duration range.');
        }
    }

    public function delayAfterFailure(Occurrence $occurrence, int $attempt, Throwable $failure): int
    {
        return $this->delaySeconds;
    }
}
