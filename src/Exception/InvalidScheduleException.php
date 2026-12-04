<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Exception;

final class InvalidScheduleException extends \InvalidArgumentException implements SchedulerExceptionInterface {}
