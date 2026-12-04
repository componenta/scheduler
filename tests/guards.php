<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CallbackDispatcher, CommitResult, CompositeSchedule, CronSchedule, Delivery, FailedOccurrence, FixedPublicationRetryPolicy, IntervalSchedule, MemoryStore, MissedRunPolicy, Occurrence, OnceSchedule, OutboxPublisher, Planner, RegistrationStatus, ReplacementResult, RetirementResult, ScheduleInterface, SchedulePlan, ScheduleState, ScheduleStoreInterface, ScheduledTask, Scheduler};
use Componenta\Scheduler\Exception\{CapacityException, InvalidScheduleException, ScheduleContractException};
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/** A controllable due response; all writes use the real isolated store. */
final class DueResponseFixture implements ScheduleStoreInterface
{
    /** @param array<array-key, mixed> $batch */
    public function __construct(private MemoryStore $store, public array $batch) {}
    public function register(ScheduleState $initial): bool { return $this->store->register($initial); }
    public function state(string $taskId): ?ScheduleState { return $this->store->state($taskId); }
    public function status(string $taskId): RegistrationStatus { return $this->store->status($taskId); }
    public function retire(string $taskId): RetirementResult { return $this->store->retire($taskId); }
    public function replace(string $taskId, ScheduleState $initial): ReplacementResult { return $this->store->replace($taskId, $initial); }
    public function setPaused(string $taskId, bool $paused): bool { return $this->store->setPaused($taskId, $paused); }
    public function due(DateTimeImmutable $at, int $limit): array { return $this->batch; }
    public function commit(SchedulePlan $plan): CommitResult { return $this->store->commit($plan); }
}

/** @return array<string, \Closure(): void> */
function guardCases(): array
{
    return [
        'test suite rejects duplicate names and empty registries rather than silently dropping cases' => static function (): void {
            $case = static function (): void {};
            same(array_keys(mergeCases(['a' => $case], ['b' => $case])), ['a', 'b']);
            throws(\LogicException::class, static fn () => mergeCases(['a' => $case], ['a' => $case]));
            throws(\LogicException::class, static fn () => mergeCases([]));
        },
        'task identity and binary payload enforce exact documented limits' => static function (): void {
            $s = new OnceSchedule(at(10));
            $max = str_repeat('a', 128);
            $payload = str_repeat("\x00\xff", 524288);
            $t = new ScheduledTask($max, $max, $payload, $s);
            same($t->id, $max);
            same($t->handler, $max);
            same($t->payload, $payload);
            same($t->missedRunPolicy, MissedRunPolicy::Latest);
            foreach (['', '.bad', '-bad', '_bad', 'x y', "x\n", "x\0", 'é', $max . 'a'] as $bad) {
                throws(InvalidArgumentException::class, static fn () => new ScheduledTask($bad, 'good', '', $s));
                throws(InvalidArgumentException::class, static fn () => new ScheduledTask('good', $bad, '', $s));
            }
            throws(InvalidArgumentException::class, static fn () => new ScheduledTask('good', 'good', $payload . 'x', $s));
            foreach ([MissedRunPolicy::Latest, MissedRunPolicy::CatchUp] as $policy) {
                throws(InvalidArgumentException::class, static fn () => new ScheduledTask('good', 'good', '', $s, $policy, 0));
            }
            throws(InvalidArgumentException::class, static fn () => new ScheduledTask('good', 'good', '', $s, MissedRunPolicy::Skip, -1));
            same((new ScheduledTask('good', 'good', '', $s, MissedRunPolicy::Skip, 0))->graceSeconds, 0);
        },
        'occurrence wire identity is versioned and independent of timezone and payload' => static function (): void {
            $instant = at('2026-01-01T00:00:00Z');
            $t = new ScheduledTask('report:v1', 'report.run', "\0\xff", new OnceSchedule($instant));
            $r = new Occurrence($t, $instant->setTimezone(new DateTimeZone('+05:45')));
            // Fixed independently calculated v1 identity vector, not a second invocation of Occurrence.
            same($r->id, '49ea6db41d904a1af9b20c99afeae9ac024a8bf414844f52350f474dd3b8f4ab');
            same($r->scheduledAt->format('Y-m-d H:i:s.u e'), '2026-01-01 00:00:00.000000 UTC');
            same($r->handler, 'report.run'); same($r->payload, "\0\xff"); same($r->taskId, 'report:v1');
            $other = new ScheduledTask('report:v1', 'other', '', new OnceSchedule($instant));
            same((new Occurrence($other, $instant))->id, $r->id);
            same((new Occurrence($t, at(1767225601)))->id === $r->id, false);
            $new = new ScheduledTask('report:v2', 'report.run', "\0\xff", new OnceSchedule($instant));
            same((new Occurrence($new, $instant))->id === $r->id, false);
        },
        'plan constructor rejects invalid states and noncanonical batches before storing anything' => static function (): void {
            $t = task('plan', new IntervalSchedule(at(10), 1));
            $state = new ScheduleState($t, 0, at(10));
            throws(InvalidArgumentException::class, static fn () => new ScheduleState($t, -1, at(10)));
            foreach ([new ScheduleState($t, 0, at(10), true), new ScheduleState($t, 0, null), new ScheduleState($t, 0, at(21))] as $bad) {
                throws(InvalidArgumentException::class, static fn () => new SchedulePlan($bad, at(20), null, []));
            }
            foreach ([at(9), at(10)] as $cursor) {
                throws(InvalidArgumentException::class, static fn () => new SchedulePlan($state, at(20), $cursor, []));
            }
            foreach ([[1 => at(10)], [10], [at(9)], [at(10), at(10)], [at(11), at(10)], [at(21)]] as $runs) {
                throws(InvalidArgumentException::class, static fn () => new SchedulePlan($state, at(20), null, $runs));
            }
            throws(InvalidArgumentException::class, static fn () => new SchedulePlan($state, at(1010), null, array_map(at(...), range(10, 1010))));
            $full = new SchedulePlan($state, at(1009), at(1010), array_map(at(...), range(10, 1009)));
            same(count($full->runTimes), 1000);
            throws(InvalidArgumentException::class, static fn () => new SchedulePlan($state, at(20), at(11), [at(11)]));
            throws(InvalidArgumentException::class, static fn () => new SchedulePlan($state, at(20), at(20), []));
            $plan = new SchedulePlan($state, at(20), at(21), [at(10), at(20)]);
            same($plan->expected, $state); same(array_map(ts(...), $plan->runTimes), [10, 20]);
            same(ts($plan->nextRun), 21); same(ts($plan->observedAt), 20);
            same((new SchedulePlan($state, at(20), at(21), []))->runTimes, []);
        },
        'planner validates limits and contradictory directional queries' => static function (): void {
            $p = new Planner();
            $t = task('p', new OnceSchedule(at(10)));
            $state = new ScheduleState($t, 0, at(10));
            foreach ([0, -1, 1001] as $n) { throws(InvalidArgumentException::class, static fn () => $p->plan($state, at(10), $n)); }
            foreach ([new ScheduleState($t, 0, at(10), true), new ScheduleState($t, 0, null), new ScheduleState($t, 0, at(11))] as $bad) {
                throws(InvalidArgumentException::class, static fn () => $p->plan($bad, at(10), 1));
            }
            foreach ([null, 9, 21, 10] as $previous) {
                $bad = new class($previous) implements ScheduleInterface {
                    public function __construct(private ?int $previous) {}
                    public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return at(11); }
                    public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $this->previous === null ? null : \Componenta\Scheduler\Tests\at($this->previous); }
                };
                $state = new ScheduleState(task('bad', $bad, MissedRunPolicy::Latest), 0, at(10));
                throws(ScheduleContractException::class, static fn () => $p->plan($state, at(20), 1));
            }
        },
        'scheduler refuses malformed due pages without committing the valid first entry' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $s = $store->state('a');
            $invalidTask = task('z', new OnceSchedule(at(10)));
            foreach ([
                [$s, $s],
                [$s, 'invalid'],
                [$s, new ScheduleState($invalidTask, 0, at(10), true)],
                [$s, new ScheduleState($invalidTask, 0, null)],
                [$s, new ScheduleState($invalidTask, 0, at(11))],
                [1 => $s],
            ] as $batch) {
                $fake = new DueResponseFixture($store, $batch);
                throws(ScheduleContractException::class, static fn () => (new Scheduler($fake, $clock))->tick(10));
                same($store->state('a'), $s); same($store->pendingCount, 0);
            }
            $fake = new DueResponseFixture($store, [$s, $s]);
            throws(ScheduleContractException::class, static fn () => (new Scheduler($fake, $clock))->tick(1));
            same($store->state('a'), $s); same($store->pendingCount, 0);
            same($scheduler->tick()->staged, 1);
        },
        'scheduler samples time exactly once and invalid limits do not sample it' => static function (): void {
            $clock = new class implements ClockInterface {
                public int $calls = 0;
                public function now(): DateTimeImmutable { return at(10 + $this->calls++); }
            };
            $store = new MemoryStore($clock);
            $scheduler = new Scheduler($store, $clock);
            foreach ([[0, 1], [1001, 1], [1, 0], [1, 1001]] as [$limit, $runs]) {
                throws(InvalidArgumentException::class, static fn () => $scheduler->tick($limit, $runs));
            }
            same($clock->calls, 0);
            $scheduler->register(task('a', new IntervalSchedule(at(10), 1)), at(10));
            $scheduler->register(task('b', new IntervalSchedule(at(10), 1)), at(10));
            $report = $scheduler->tick(1000, 1000);
            same($clock->calls, 1); same(ts($report->observedAt), 10);
            same($report->examined, 2); same($report->advanced, 2); same($report->staged, 2);
            same($report->conflicts, 0); same($report->capacityBlocked, 0);
            same(ts($store->state('a')?->nextRun), 11); same(ts($store->state('b')?->nextRun), 11);
        },
        'store validates capacity and lease bounds while retaining all pending state' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            foreach ([['outboxCapacity' => 0], ['scheduleCapacity' => 0], ['retiredCapacity' => 0], ['maxDeliveryAttempts' => 0]] as $opts) {
                throws(InvalidArgumentException::class, static fn () => new MemoryStore($clock, ...$opts));
            }
            $small = new MemoryStore($clock, scheduleCapacity: 1);
            $a = new ScheduleState(task('a', new OnceSchedule(at(10))), 0, at(10));
            $b = new ScheduleState(task('b', new OnceSchedule(at(10))), 0, at(10));
            same($small->register($a), true);
            throws(CapacityException::class, static fn () => $small->register($b));
            same($small->scheduleCount, 1); same($small->status('b'), RegistrationStatus::Unknown);
            foreach ([0, 1001] as $limit) {
                throws(InvalidArgumentException::class, static fn () => $store->due(at(10), $limit));
                throws(InvalidArgumentException::class, static fn () => $store->failures(limit: $limit));
            }
            $scheduler->register($a->task, at(10)); $scheduler->tick();
            foreach ([0, 604801] as $lease) {
                throws(InvalidArgumentException::class, static fn () => $store->claim($lease));
                throws(InvalidArgumentException::class, static fn () => new OutboxPublisher($store, new Collector(), $lease));
            }
            $d = $store->claim(604800);
            same(ts($d?->leaseUntil), 604810);
            foreach ([-1, 604801] as $delay) {
                throws(InvalidArgumentException::class, static fn () => $store->release($d, $delay));
                throws(InvalidArgumentException::class, static fn () => new FixedPublicationRetryPolicy($delay));
            }
            same((new FixedPublicationRetryPolicy(604800))->delaySeconds, 604800);
            same($store->acknowledge($d), true);
        },
        'delivery and failure snapshots reject invalid values and normalize exact microseconds' => static function (): void {
            $o = new Occurrence(task('a', new OnceSchedule(at(10))), at(10));
            $until = at('1970-01-01T01:00:10.123456+01:00');
            throws(InvalidArgumentException::class, static fn () => new Delivery($o, '', $until));
            throws(InvalidArgumentException::class, static fn () => new Delivery($o, 'token', $until, 0));
            throws(InvalidArgumentException::class, static fn () => new FailedOccurrence($o, '', 1, $until));
            throws(InvalidArgumentException::class, static fn () => new FailedOccurrence($o, 'failure', 0, $until));
            same((new Delivery($o, 'token', $until, 2))->leaseUntil->format('U.u e'), '10.123456 UTC');
            $f = new FailedOccurrence($o, 'failure', 2, $until);
            same($f->failedAt->format('U.u e'), '10.123456 UTC'); same($f->attempts, 2); same($f->occurrence, $o);
        },
        'cron macros and grammar limits retain calendar semantics' => static function (): void {
            $at = at('2026-12-05T00:00:00Z');
            foreach ([
                ['@hourly', '2026-12-05T01:00:00Z'], ['@daily', '2026-12-06T00:00:00Z'],
                ['@midnight', '2026-12-06T00:00:00Z'], ['@weekly', '2026-12-06T00:00:00Z'],
                ['@monthly', '2027-01-01T00:00:00Z'], ['@yearly', '2027-01-01T00:00:00Z'], ['@annually', '2027-01-01T00:00:00Z'],
                ["  0\t12  * jan-mar mon-fri \t", '2027-01-01T12:00:00Z'],
                ['5-35/15 * * * *', '2026-12-05T00:05:00Z'],
                ['*/99 * * * *', '2026-12-05T01:00:00Z'],
            ] as [$expression, $expected]) {
                $s = new CronSchedule($expression); same(ts($s->nextRunAfter($at)), ts(\Componenta\Scheduler\Tests\at($expected)));
                same(ts($s->previousRunAtOrBefore(\Componenta\Scheduler\Tests\at($expected))), ts(\Componenta\Scheduler\Tests\at($expected)));
            }
            $spring = at('2026-04-15T12:00:00Z');
            foreach (['@yearly', '@annually'] as $alias) {
                $s = new CronSchedule($alias);
                same(ts($s->nextRunAfter($spring)), ts(at('2027-01-01T00:00:00Z')));
                same(ts($s->previousRunAtOrBefore($spring)), ts(at('2026-01-01T00:00:00Z')));
            }
            $expr = '* * * * *';
            same((new CronSchedule(str_repeat(' ', 1024 - strlen($expr)) . $expr))->expression, $expr);
            foreach ([str_repeat(' ', 1025 - strlen($expr)) . $expr, '1/2 * * * *', '*-4 * * * *', '1,,3 * * * *', '0 0 * FOO *', '0 0 * * FOO', '0 0 0 * *', '0 0 * * 8', "0 0 * * *\n"] as $bad) {
                throws(InvalidScheduleException::class, static fn () => new CronSchedule($bad));
            }
        },
        'cron leap-day sequence agrees with independent Gregorian rule for a complete 400-year cycle' => static function (): void {
            $expected = [];
            for ($year = 2000; $year < 2400; ++$year) {
                // Gregorian arithmetic, independent of production calendar predicates.
                if ($year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0)) {
                    $expected[] = ts(at(sprintf('%04d-02-29T12:15:00Z', $year)));
                }
            }
            same(count($expected), 97);
            $cron = new CronSchedule('15 12 29 FEB *');
            $cursor = at('2000-01-01T00:00:00Z');
            foreach ($expected as $second) {
                $cursor = $cron->nextRunAfter($cursor);
                same(ts($cursor), $second);
            }
            same(ts($cron->nextRunAfter($cursor)), ts(at('2400-02-29T12:15:00Z')));
            $cursor = at('2399-12-31T23:59:59Z');
            foreach (array_reverse($expected) as $second) {
                $previous = $cron->previousRunAtOrBefore($cursor);
                same(ts($previous), $second);
                $cursor = at($second - 1);
            }
            same(ts($cron->previousRunAtOrBefore($cursor)), ts(at('1996-02-29T12:15:00Z')));
        },
        'callback dispatch forwards immutable occurrence and preserves original throwable' => static function (): void {
            $o = new Occurrence(task('a', new OnceSchedule(at(10))), at(10));
            $seen = [];
            $d = new CallbackDispatcher(static function (Occurrence $run) use (&$seen): void { $seen[] = $run; });
            $d->dispatch($o); same($seen, [$o]);
            $failure = new \LogicException('callback failed');
            $d = new CallbackDispatcher(static function (Occurrence $run) use ($failure): void { throw $failure; });
            same(throws(\LogicException::class, static fn () => $d->dispatch($o)), $failure);
        },
        'epoch endpoints and composite size are exact even with noncanonical timezone views' => static function (): void {
            $s = new OnceSchedule(at(253402300799));
            $members = array_fill(0, 63, $s);
            $composite = new CompositeSchedule($s, ...$members);
            same(count($composite->schedules), 64);
            same(ts($composite->nextRunAfter(at(253402300798))), 253402300799);
            same($composite->nextRunAfter(at(253402300799)), null);
            throws(InvalidArgumentException::class, static fn () => new CompositeSchedule($s, ...array_fill(0, 64, $s)));
            foreach ([at(-1), at(253402300800)] as $bad) {
                throws(InvalidArgumentException::class, static fn () => $composite->nextRunAfter($bad));
                throws(InvalidArgumentException::class, static fn () => $composite->previousRunAtOrBefore($bad));
            }
            $zero = new OnceSchedule(at(0)->setTimezone(new DateTimeZone('-11:00')));
            same(ts($zero->previousRunAtOrBefore(at(0))), 0);
            same($zero->at->format('e'), 'UTC');
        },
    ];
}
