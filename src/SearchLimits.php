<?php

declare(strict_types=1);

namespace Componenta\Scheduler;

use InvalidArgumentException;

/** Resource budget for one built-in composition lookup; null disables a limit. */
final readonly class SearchLimits
{
    public const DEFAULT_MAX_REQUESTS = 65_536;
    public const DEFAULT_MAX_DEPTH = 8_192;

    public function __construct(
        public ?int $maxRequests = self::DEFAULT_MAX_REQUESTS,
        public ?int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ) {
        if (($maxRequests !== null && $maxRequests < 1) || ($maxDepth !== null && $maxDepth < 1)) {
            throw new InvalidArgumentException('Search limits must be positive or null.');
        }
    }

    /** Use only for trusted finite graphs with an appropriate external resource budget. */
    public static function unlimited(): self
    {
        return new self(null, null);
    }
}
