<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use InvalidArgumentException;

/** Duration policy ceilings; the supported time domain remains mandatory. */
final readonly class DeliveryLimits
{
    public const DEFAULT_MAX_SECONDS = 604800;

    public function __construct(
        public ?int $maxLeaseSeconds = self::DEFAULT_MAX_SECONDS,
        public ?int $maxDelaySeconds = self::DEFAULT_MAX_SECONDS,
    ) {
        if (($maxLeaseSeconds !== null && ($maxLeaseSeconds < 1 || $maxLeaseSeconds > Time::MAX)) ||
            ($maxDelaySeconds !== null && ($maxDelaySeconds < 0 || $maxDelaySeconds > Time::MAX))) {
            throw new InvalidArgumentException('Delivery policy ceilings must fit the supported epoch.');
        }
    }

    /** Removes policy ceilings, not the representable duration or deadline bounds. */
    public static function unlimited(): self
    {
        return new self(null, null);
    }

    public function acceptsLease(int $seconds): bool
    {
        return $seconds >= 1 && $seconds <= ($this->maxLeaseSeconds ?? Time::MAX);
    }

    public function acceptsDelay(int $seconds): bool
    {
        return $seconds >= 0 && $seconds <= ($this->maxDelaySeconds ?? Time::MAX);
    }
}
