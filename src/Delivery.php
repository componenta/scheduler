<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/** A lease token fences acknowledgments; it does not fence application side effects. */
final readonly class Delivery
{
    public DateTimeImmutable $leaseUntil;

    public function __construct(public Occurrence $occurrence, public string $token, DateTimeImmutable $leaseUntil)
    {
        if ($token === '') {
            throw new InvalidArgumentException('Lease token cannot be empty.');
        }
        $this->leaseUntil = Time::atMicroseconds(Time::microseconds($leaseUntil));
    }
}
