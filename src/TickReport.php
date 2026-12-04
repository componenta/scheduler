<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use DateTimeImmutable;

final readonly class TickReport
{
    public function __construct(
        public DateTimeImmutable $observedAt,
        public int $examined,
        public int $advanced,
        public int $staged,
        public int $conflicts,
        public int $capacityBlocked,
    ) {}
}
