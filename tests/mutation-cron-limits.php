<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CronSchedule, CronGapPolicy, CronFoldPolicy, MemoryStore, OnceSchedule, PlanningFailurePolicy, Scheduler, SearchLimitedSchedule, SearchLimits};
use Componenta\Scheduler\Internal\Time;
use InvalidArgumentException;
use Componenta\Scheduler\Exception\{InvalidScheduleException, SearchLimitException};
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function cronLimitCases(): array
{
    return [
        'cron maps a historical sub-minute timezone gap at its exact first valid second' => static function (): void {
            $zone = new DateTimeZone('Africa/Monrovia');
            $expression = '0,44,45 0 * * *';
            $mapped = new CronSchedule($expression, $zone, CronGapPolicy::AtTransition);
            $normal = new CronSchedule($expression, $zone);
            $change = ts(at('1972-01-07T00:44:30Z'));
            $later = ts(at('1972-01-07T00:45:00Z'));
            $earlier = ts(at('1972-01-06T01:29:30Z'));
            same(ts($mapped->nextRunAfter(at($change - 1))), $change);
            same(ts($mapped->nextRunAfter(at($change))), $later);
            same(ts($mapped->previousRunAtOrBefore(at($change - 1))), $earlier);
            same(ts($mapped->previousRunAtOrBefore(at($change))), $change);
            same(ts($mapped->previousRunAtOrBefore(at($later - 1))), $change);
            same(ts($mapped->previousRunAtOrBefore(at($later))), $later);
            same(ts($normal->nextRunAfter(at($change - 1))), $later);
            same(ts($normal->previousRunAtOrBefore(at($change))), $earlier);
        },
        'cron fixed negative offset keeps virtual local midnight inside the supported UTC domain' => static function (): void {
            $zone = new DateTimeZone('-00:00:23');
            foreach (CronGapPolicy::cases() as $gap) {
                foreach (CronFoldPolicy::cases() as $fold) {
                    $cron = CronSchedule::daily(0, 0, $zone, $gap, $fold, 1);
                    same(ts($cron->nextRunAfter(at(0))), 23);
                    same(ts($cron->nextRunAfter(at(22))), 23);
                    same($cron->previousRunAtOrBefore(at(22)), null);
                    same(ts($cron->previousRunAtOrBefore(at(23))), 23);
                    same(ts($cron->nextRunAfter(at(23))), 86423);
                    same(ts($cron->previousRunAtOrBefore(at(86422))), 23);
                }
            }
        },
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
        'cron clips horizons only when the supported epoch actually ends' => static function (): void {
            foreach (CronGapPolicy::cases() as $gap) {
                foreach (CronFoldPolicy::cases() as $fold) {
                    // A finite horizon must not be extended to the epoch merely
                    // because both durations have the same whole-day quotient.
                    $forward = new CronSchedule('0 0 1 JAN *', new DateTimeZone('+00:00:11'), $gap, $fold, 1);
                    throws(SearchLimitException::class, static fn () => $forward->nextRunAfter(at(Time::MAX - 86400 - 31)));
                    same(ts($forward->nextRunAfter(at(Time::MAX - 86400 - 11))), Time::MAX - 10);
                    $backward = new CronSchedule('0 0 1 JAN *', new DateTimeZone('UTC'), $gap, $fold, 1);
                    throws(SearchLimitException::class, static fn () => $backward->previousRunAtOrBefore(at(86430)));
                    same(ts($backward->previousRunAtOrBefore(at(86400))), 0);

                    // With less than one day left, exhaust the supported UTC
                    // domain without returning a run from outside that domain.
                    same($backward->nextRunAfter(at(Time::MAX - 86400)), null);
                    $shifted = new CronSchedule('0 0 1 JAN *', new DateTimeZone('+00:00:01'), $gap, $fold, 1);
                    same($shifted->previousRunAtOrBefore(at(86399)), null);

                    // A horizon two days long is still finite when two days
                    // and one second remain in the supported epoch.
                    $last = new CronSchedule('0 0 1 JAN *', new DateTimeZone('+00:00:01'), $gap, $fold, 2);
                    throws(SearchLimitException::class, static fn () => $last->nextRunAfter(at(Time::MAX - 172802)));
                    same(ts($last->nextRunAfter(at(Time::MAX - 172801))), Time::MAX);
                    $first = new CronSchedule('0 0 1 JAN *', new DateTimeZone('UTC'), $gap, $fold, 2);
                    throws(SearchLimitException::class, static fn () => $first->previousRunAtOrBefore(at(172801)));
                    same(ts($first->previousRunAtOrBefore(at(172800))), 0);
                }
            }
        },
        'out-of-domain clock samples do not advance schedules expire claims or quarantine work' => static function (): void {
            foreach ([null, 1] as $budget) {
                $clock = new TestClock(at(10));
                $store = new MemoryStore($clock, maxDeliveryAttempts: 1,
                    maxQuarantinesPerClaim: $budget, maxPromotionsPerClaim: $budget);
                $scheduler = new Scheduler($store, $clock, failurePolicy: PlanningFailurePolicy::PauseFailed);
                foreach (['active', 'ready'] as $name) {
                    same($scheduler->register(task($name, new OnceSchedule(at(10))), at(0)), true);
                }
                same($scheduler->tick()->staged, 2);
                $active = $store->claim(5) ?? throw new \RuntimeException('Expected an active claim.');
                same($active->occurrence->taskId, 'active');
                same($scheduler->register(task('due', new OnceSchedule(at(10))), at(0)), true);
                $before = $store->state('due');
                foreach ([PHP_INT_MIN, -1, Time::MAX + 1, PHP_INT_MAX] as $invalid) {
                    $clock->time = at($invalid);
                    foreach ([
                        static fn () => $scheduler->tick(),
                        static fn () => $store->claim(5),
                        static fn () => $store->renew($active, 5),
                        static fn () => $store->release($active),
                        static fn () => $store->acknowledge($active),
                    ] as $operation) {
                        throws(InvalidArgumentException::class, $operation);
                        same($store->state('due'), $before);
                        same([$store->pendingCount, $store->failedCount], [2, 0]);
                    }
                }
                $clock->time = at(11);
                // Rejecting a far-future sample must not poison the valid
                // store-time high-water mark or revoke the original lease.
                same($store->acknowledge($active), true);
                same($scheduler->tick()->staged, 1);
                foreach (['ready', 'due'] as $name) {
                    $delivery = $store->claim(5) ?? throw new \RuntimeException('Expected preserved eligible work.');
                    same($delivery->occurrence->taskId, $name);
                    same($delivery->attempt, 1);
                    same(ts($delivery->leaseUntil), 16);
                    same($store->acknowledge($delivery), true);
                }
                same($store->claim(5), null);
                same([$store->pendingCount, $store->failedCount], [0, 0]);
            }
        },
    ];
}
