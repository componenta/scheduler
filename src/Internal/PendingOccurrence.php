<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

use Componenta\Scheduler\Occurrence;

/** @internal */
final readonly class PendingOccurrence
{
    public function __construct(
        public Occurrence $occurrence,
        public int $availableAt,
        public ?string $token = null,
        public ?int $leaseUntil = null,
        public int $attempts = 0,
    ) {}
}
