<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** An exhausted publication budget, not proof that the downstream task failed. */
final readonly class FailedOccurrence
{
    public DateTimeImmutable $failedAt;

    public function __construct(
        public Occurrence $occurrence,
        public string $failureId,
        public int $attempts,
        DateTimeImmutable $failedAt,
    ) {
        if ($failureId === '' || $attempts < 1) {
            throw new InvalidArgumentException('Failure identity and positive attempt count are required.');
        }
        $this->failedAt = Time::atMicroseconds(Time::microseconds($failedAt));
    }
}
