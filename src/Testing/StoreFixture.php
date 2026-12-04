<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Testing;

use Closure;
use Componenta\Scheduler\FailedOutboxStoreInterface;
use Componenta\Scheduler\OutboxStoreInterface;
use Componenta\Scheduler\ScheduleStoreInterface;
use DateTimeImmutable;

/** Test-only handles to one isolated store authority and its controllable clock. */
final readonly class StoreFixture
{
    /** @var Closure(DateTimeImmutable): void */
    private Closure $setClock;

    /** @param callable(DateTimeImmutable): void $setClock */
    public function __construct(
        public ScheduleStoreInterface $schedules,
        public OutboxStoreInterface $outbox,
        callable $setClock,
        public ?FailedOutboxStoreInterface $failures = null,
    ) {
        $this->setClock = Closure::fromCallable($setClock);
    }

    public function setTime(DateTimeImmutable $time): void
    {
        ($this->setClock)($time);
    }
}
