<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use InvalidArgumentException;

final readonly class ScheduledTask
{
    public const DEFAULT_MAX_PAYLOAD_BYTES = 1_048_576;

    /**
     * $id identifies a registration generation, never a reusable display name.
     * $handler is an application-defined alias, not a PHP class or shell command.
     * $payload is an opaque byte string. The application owns decoding/authorization.
     * Skip requires an explicit grace in seconds; other policies do not use grace.
     */
    public function __construct(
        public string $id,
        public string $handler,
        public string $payload,
        public ScheduleInterface $schedule,
        public MissedRunPolicy $missedRunPolicy = MissedRunPolicy::Latest,
        public ?int $graceSeconds = null,
        ?int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ) {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $id) !== 1 ||
            preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}\z/', $handler) !== 1) {
            throw new InvalidArgumentException('Invalid task ID or handler alias.');
        }
        if ($maxPayloadBytes !== null && ($maxPayloadBytes < 0 || strlen($payload) > $maxPayloadBytes)) {
            throw new InvalidArgumentException('Task payload exceeds the configured nonnegative byte limit.');
        }
        if (($missedRunPolicy === MissedRunPolicy::Skip && ($graceSeconds === null || $graceSeconds < 0)) ||
            ($missedRunPolicy !== MissedRunPolicy::Skip && $graceSeconds !== null)) {
            throw new InvalidArgumentException('Only Skip accepts and requires a nonnegative grace.');
        }
    }
}
