<?php

declare(strict_types=1);

namespace Psr\Clock;

// Test-only declaration of the PSR-20 interface; not a runtime dependency.
interface ClockInterface
{
    public function now(): \DateTimeImmutable;
}
