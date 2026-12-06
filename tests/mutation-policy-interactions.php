<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, MemoryStore, OnceSchedule, PlanningFailurePolicy, Scheduler, SearchLimitedSchedule, SearchLimits};
use Componenta\Scheduler\Exception\SearchLimitException;

/** @return array<string, \Closure(): void> */
function policyInteractionCases(): array
{
    return [
        'composition budget failures are isolated only by the selected planning policy' => static function (): void {
            // Registration at epoch only visits four nodes. Once the second
            // branch becomes due, a fifth request exceeds the shared budget.
            $schedule = new SearchLimitedSchedule(new CompositeSchedule(new OnceSchedule(at(0)), new BoundedSchedule(new OnceSchedule(at(1)), from: at(1))), new SearchLimits(4, null));
            foreach (PlanningFailurePolicy::cases() as $policy) {
                $clock = new TestClock(at(1));
                $store = new MemoryStore($clock);
                $scheduler = new Scheduler($store, $clock, failurePolicy: $policy);
                same($scheduler->register(task('a', $schedule, \Componenta\Scheduler\MissedRunPolicy::Latest), at(0)), true);
                same($scheduler->register(task('b', new OnceSchedule(at(1))), at(0)), true);
                $before = $store->state('a');
                if ($policy === PlanningFailurePolicy::FailFast) {
                    throws(SearchLimitException::class, $scheduler->tick(...));
                    same($store->state('a'), $before);
                    same($store->pendingCount, 0);
                    continue;
                }
                $report = $scheduler->tick();
                same([$report->examined, $report->advanced, $report->staged, $report->planningFailed], [2, 1, 1, 1]);
                $failure = $report->planningFailures[0];
                same([$failure->taskId, $failure->revision, $failure->cause instanceof SearchLimitException], ['a', 0, true]);
                if ($policy === PlanningFailurePolicy::PauseFailed) {
                    same($failure->pauseApplied, true);
                    $state = $store->state('a');
                    same([$state?->paused, $state?->revision, ts($state?->nextRun)], [true, 1, 0]);
                } else {
                    same($failure->pauseApplied, null);
                    same($store->state('a'), $before);
                }
                $delivery = $store->claim(1);
                same($delivery?->occurrence->taskId, 'b');
                same($store->acknowledge($delivery), true);
                same($store->claim(1), null);
            }
        },
    ];
}
