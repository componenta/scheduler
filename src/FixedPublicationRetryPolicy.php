<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use InvalidArgumentException;
use Throwable;

/** Explicit opt-in to a fixed release delay for every thrown dispatch failure. */
final readonly class FixedPublicationRetryPolicy implements PublicationRetryPolicyInterface
{
    public function __construct(public int $delaySeconds)
    {
        if ($delaySeconds < 0 || $delaySeconds > 604800) {
            throw new InvalidArgumentException('Publication retry delay must be 0..604800 seconds.');
        }
    }

    public function delayAfterFailure(Occurrence $occurrence, int $attempt, Throwable $failure): int
    {
        return $this->delaySeconds;
    }
}
