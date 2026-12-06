<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CronSchedule, CronGapPolicy, SearchLimitedSchedule, SearchLimits};
use Componenta\Scheduler\Exception\{InvalidScheduleException, SearchLimitException};
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function cronLimitCases(): array
{
    return [
        'cron horizon has inclusive exact boundaries in both search directions' => static function (): void {
            foreach ([0, -1] as $bad) {
                throws(InvalidScheduleException::class, static fn () => new CronSchedule('0 0 * * *', maxSearchDays: $bad));
            }
            $cron = new CronSchedule('0 0 29 FEB *', maxSearchDays: 1);
            $leap = ts(at('2024-02-29T00:00:00Z'));
            same(ts($cron->nextRunAfter(at('2024-02-27T23:59:59Z'))), $leap);
            throws(SearchLimitException::class, static fn () => $cron->nextRunAfter(at('2024-02-27T23:59:58Z')));
            same(ts($cron->previousRunAtOrBefore(at('2024-03-01T00:00:00Z'))), $leap);
            throws(SearchLimitException::class, static fn () => $cron->previousRunAtOrBefore(at('2024-03-01T00:00:01Z')));
            $unlimitedComposition = new SearchLimitedSchedule($cron, SearchLimits::unlimited());
            throws(SearchLimitException::class, static fn () => $unlimitedComposition->nextRunAfter(at('2024-02-27T23:59:58Z')));
        },
        'cron factories forward horizon and clipped epoch exhaustion is distinguished from a limited search' => static function (): void {
            same((new CronSchedule('@daily'))->maxSearchDays, 146097);
            same(CronSchedule::daily(0, 0, maxSearchDays: 2)->maxSearchDays, 2);
            $weekly = CronSchedule::weekly(0, 0, 0, maxSearchDays: 1);
            throws(SearchLimitException::class, static fn () => $weekly->nextRunAfter(at('2026-01-05T00:00:00Z')));
            $monthly = CronSchedule::monthly(31, 0, 0, maxSearchDays: 1);
            throws(SearchLimitException::class, static fn () => $monthly->nextRunAfter(at('2026-01-01T00:00:00Z')));
            $cron = new CronSchedule('0 0 2 JAN *', maxSearchDays: 1);
            same($cron->previousRunAtOrBefore(at(0)), null);
            same($cron->nextRunAfter(at('9999-12-31T00:00:00Z')), null);
            same(ts($cron->nextRunAfter(at(0))), 86400);
        },
        'unlimited cron horizon searches through the remaining epoch without integer overflow' => static function (): void {
            $zone = new DateTimeZone('Europe/Stockholm');
            $expression = '30 2 25-31 MAR */7';
            $query = at('9500-01-01T00:00:00Z');
            $default = new CronSchedule($expression, $zone);
            throws(SearchLimitException::class, static fn () => $default->nextRunAfter($query));
            $unlimited = new CronSchedule($expression, $zone, maxSearchDays: null);
            same($unlimited->nextRunAfter($query), null);
            $huge = new CronSchedule($expression, $zone, maxSearchDays: PHP_INT_MAX);
            same($huge->nextRunAfter($query), null);
            $mapped = new CronSchedule($expression, $zone, CronGapPolicy::AtTransition, maxSearchDays: 100);
            same($mapped->nextRunAfter($query) !== null, true);
            $early = new CronSchedule('0 0 2 JAN *', maxSearchDays: PHP_INT_MAX);
            same($early->previousRunAtOrBefore(at(0)), null);
        },
    ];
}
