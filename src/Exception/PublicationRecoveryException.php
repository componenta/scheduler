<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Exception;

use RuntimeException;
use Throwable;

/** A dispatch failure followed by failure of retry classification or release. */
final class PublicationRecoveryException extends RuntimeException implements SchedulerExceptionInterface
{
    public function __construct(
        public readonly Throwable $dispatchFailure,
        public readonly Throwable $recoveryFailure,
    ) {
        parent::__construct('Publication failed and recovery did not complete.', previous: $dispatchFailure);
    }
}
