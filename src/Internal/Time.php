<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Internal;

use Componenta\Scheduler\Exception\ScheduleContractException;
use Componenta\Scheduler\ScheduleInterface;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** @internal */
final class Time
{
    public const MIN = 0;
    public const MAX = 253402300799;
    public const MICROS_PER_SECOND = 1_000_000;
    public const MAX_MICROS = 253402300799999999;

    /** Floor to a whole second, including fractional input. */
    public static function second(DateTimeImmutable $instant): int
    {
        try {
            $value = DateTimeImmutable::createFromInterface($instant)->getTimestamp();
        } catch (\DateRangeError $exception) {
            throw new InvalidArgumentException('Instant outside the supported epoch.', previous: $exception);
        }
        if ($value < self::MIN || $value > self::MAX) {
            throw new InvalidArgumentException('Instant outside 1970-01-01 through 9999-12-31 UTC.');
        }
        return $value;
    }

    public static function microseconds(DateTimeImmutable $instant): int
    {
        $copy = DateTimeImmutable::createFromInterface($instant);
        return self::second($copy) * self::MICROS_PER_SECOND + (int) $copy->format('u');
    }

    public static function atMicroseconds(int $microseconds): DateTimeImmutable
    {
        if ($microseconds < 0 || $microseconds > self::MAX_MICROS) {
            throw new InvalidArgumentException('Instant outside the supported epoch.');
        }
        $result = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', intdiv($microseconds, self::MICROS_PER_SECOND), $microseconds % self::MICROS_PER_SECOND));
        if ($result === false) {
            throw new \LogicException('Cannot construct a validated epoch instant.');
        }
        return $result->setTimezone(new DateTimeZone('UTC'));
    }

    public static function exact(DateTimeImmutable $instant): int
    {
        $copy = DateTimeImmutable::createFromInterface($instant);
        if ($copy->format('u') !== '000000') {
            throw new InvalidArgumentException('Occurrence must have whole-second precision.');
        }
        return self::second($copy);
    }

    public static function at(int $second): DateTimeImmutable
    {
        if ($second < self::MIN || $second > self::MAX) {
            throw new InvalidArgumentException('Timestamp outside the supported domain.');
        }
        return (new DateTimeImmutable('@' . $second))->setTimezone(new DateTimeZone('UTC'));
    }

    public static function next(ScheduleInterface $schedule, int $after): ?int
    {
        $result = $schedule->nextRunAfter(self::at($after));
        $second = self::result($result);
        if ($second !== null && $second <= $after) {
            throw new ScheduleContractException('Schedule returned a non-increasing next occurrence.');
        }
        return $second;
    }

    public static function previous(ScheduleInterface $schedule, int $at): ?int
    {
        $result = $schedule->previousRunAtOrBefore(self::at($at));
        $second = self::result($result);
        if ($second !== null && $second > $at) {
            throw new ScheduleContractException('Schedule returned a future previous occurrence.');
        }
        return $second;
    }

    public static function atOrAfter(ScheduleInterface $schedule, int $at): ?int
    {
        // All occurrences lie on whole seconds. A strict next query from the
        // preceding second is sufficient, except at the domain's first second.
        if ($at > self::MIN) {
            return self::next($schedule, $at - 1);
        }
        return self::previous($schedule, $at) === $at ? $at : self::next($schedule, $at);
    }

    private static function result(?DateTimeImmutable $instant): ?int
    {
        if ($instant === null) {
            return null;
        }
        try {
            return self::exact($instant);
        } catch (InvalidArgumentException $exception) {
            throw new ScheduleContractException('Schedule returned an invalid occurrence.', previous: $exception);
        }
    }
}
