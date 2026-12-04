<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use DateTimeImmutable;

/**
 * A deterministic, immutable set of UTC whole-second occurrences in the supported epoch.
 * Queries accept fractional seconds. Return null only when no occurrence exists in the
 * requested direction in the supported domain. Bounded searches may throw explicitly.
 */
interface ScheduleInterface
{
    /** The earliest occurrence strictly after the supplied instant. */
    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable;

    /** The latest occurrence at or before the supplied instant. */
    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable;
}
