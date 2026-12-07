<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use Componenta\Scheduler\Internal\Time;
use DateTimeImmutable;

/** Immutable process-local observation, not a reservation or live view. */
final readonly class MemoryStoreDiagnostics
{
    /** Null denotes an unbounded configured capacity. */
    public ?int $scheduleFree;
    public ?int $retiredFree;
    /** Pending and failed occurrences share this capacity. */
    public ?int $outboxFree;
    /** All three clock observations are null before the first valid lease sample. */
    public ?DateTimeImmutable $leaseClockSample;
    public ?DateTimeImmutable $leaseClockHighWatermark;
    public ?int $leaseClockLagMicroseconds;

    /** @internal Constructed by the storage authority from its current values. */
    public function __construct(
        public int $scheduleCount,
        public int $retiredCount,
        public int $pendingCount,
        public int $failedCount,
        public ?int $scheduleCapacity,
        public ?int $retiredCapacity,
        public ?int $outboxCapacity,
        public ?int $maxSchedulesPerTick,
        public ?int $maxRunsPerTask,
        ?int $leaseClockSampleMicros,
        int $leaseClockHighWaterMicros,
    ) {
        $this->scheduleFree = $scheduleCapacity === null ? null : $scheduleCapacity - $scheduleCount;
        $this->retiredFree = $retiredCapacity === null ? null : $retiredCapacity - $retiredCount;
        $this->outboxFree = $outboxCapacity === null ? null : $outboxCapacity - $pendingCount - $failedCount;
        if ($leaseClockSampleMicros === null) {
            $this->leaseClockSample = null;
            $this->leaseClockHighWatermark = null;
            $this->leaseClockLagMicroseconds = null;
        } else {
            $this->leaseClockSample = Time::atMicroseconds($leaseClockSampleMicros);
            $this->leaseClockHighWatermark = Time::atMicroseconds($leaseClockHighWaterMicros);
            $this->leaseClockLagMicroseconds = $leaseClockHighWaterMicros - $leaseClockSampleMicros;
        }
    }
}
