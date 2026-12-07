<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, DeliveryLimits, ExcludedSchedule, ExclusionWindow, OnceSchedule, PlanningLimits, SearchLimitedSchedule, SearchLimits, CronSchedule, CronFoldPolicy, CronGapPolicy};
use Componenta\Scheduler\Exception\SearchLimitException;
use Componenta\Scheduler\Internal\Time;
use DateTimeZone;

/** @return array<string, \Closure(): void> */
function policyBoundaryCases(): array
{
    return [
        'configurable limits accept their smallest and largest supported finite values' => static function (): void {
            $planning = new PlanningLimits(1, 1);
            same($planning->acceptsScheduleLimit(1), true);
            same($planning->acceptsScheduleLimit(2), false);
            same($planning->acceptsRunLimit(1), true);
            same($planning->acceptsRunLimit(2), false);
            $delivery = new DeliveryLimits(Time::MAX, Time::MAX);
            same($delivery->acceptsLease(Time::MAX), true);
            same($delivery->acceptsDelay(Time::MAX), true);
            same($delivery->acceptsLease(Time::MAX + 1), false);
            same($delivery->acceptsDelay(Time::MAX + 1), false);
            $search = new SearchLimits(1, 1);
            same([$search->maxRequests, $search->maxDepth], [1, 1]);
            $empty = ExcludedSchedule::fromIterable(new OnceSchedule(at(0)), [ExclusionWindow::instant(at(0))], 1);
            same($empty->previousRunAtOrBefore(at(0)), null);
        },
        'unary composition cannot hide nested policy limits behind an independent lookup' => static function (): void {
            $leaf = new OnceSchedule(at(10));
            // Every enclosing node counts, including the outer unary wrapper.
            // Treating an inner built-in as an opaque fast-path leaf would
            // start a new budget and incorrectly permit these queries.
            foreach ([
                static fn ($inner) => new CompositeSchedule($inner),
                static fn ($inner) => new BoundedSchedule($inner),
                static fn ($inner) => new ExcludedSchedule($inner),
                static fn ($inner) => new SearchLimitedSchedule($inner, SearchLimits::unlimited()),
            ] as $wrap) {
                foreach ([BoundedSchedule::class, ExcludedSchedule::class] as $outer) {
                    $strict = new $outer($wrap(new SearchLimitedSchedule($leaf, new SearchLimits(3, null))));
                    $allowed = new $outer($wrap(new SearchLimitedSchedule($leaf, new SearchLimits(4, null))));
                    throws(SearchLimitException::class, static fn () => $strict->nextRunAfter(at(9)));
                    throws(SearchLimitException::class, static fn () => $strict->previousRunAtOrBefore(at(10)));
                    same(ts($allowed->nextRunAfter(at(9))), 10);
                    same(ts($allowed->previousRunAtOrBefore(at(10))), 10);
                }
            }
        },
        'fixed second offsets crossing the epoch preserve pre-epoch local days' => static function (): void {
            // PHP permits fixed offsets with seconds and offsets exceeding
            // a day. Cron must still floor negative local timestamps, not
            // truncate them toward zero. Independent dense minute oracle.
            foreach (['-24:00', '-24:00:02', '-24:01:00', '-48:00', '-23:59:59', '+24:00:01'] as $name) {
                $zone = new DateTimeZone($name);
                $offset = $zone->getOffset(at(0));
                $expected = [];
                for ($second = 0; $second <= 360; ++$second) {
                    if (($second + $offset) % 60 === 0) { $expected[] = $second; }
                }
                foreach ([CronFoldPolicy::Both, CronFoldPolicy::Skip] as $fold) {
                    $cron = new CronSchedule('* * * * *', $zone, CronGapPolicy::Skip, $fold);
                    for ($query = 0; $query <= 240; ++$query) {
                        $next = $previous = null;
                        foreach ($expected as $second) {
                            if ($second <= $query) { $previous = $second; }
                            else { $next = $second; break; }
                        }
                        same(ts($cron->nextRunAfter(at($query))), $next);
                        same(ts($cron->previousRunAtOrBefore(at($query))), $previous);
                    }
                }
            }
        },
    ];
}
