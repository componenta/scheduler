<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CommitResult, CompositeSchedule, CronSchedule, IntervalSchedule, MemoryStore, MissedRunPolicy, Occurrence, OnceSchedule, OutboxPublisher, PublishResult, ScheduleInterface, ScheduleState, ScheduledTask, Scheduler, TaskDispatcherInterface, NonOverlappingDispatcher};
use Componenta\Scheduler\Exception\{InvalidScheduleException, OverlapException, ScheduleContractException};
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

function at(int|string $value): DateTimeImmutable
{
    return is_int($value) ? new DateTimeImmutable('@' . $value) : new DateTimeImmutable($value, new DateTimeZone('UTC'));
}

function same(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new \RuntimeException('Expected ' . var_export($expected, true) . '; got ' . var_export($actual, true));
    }
}

function ts(?DateTimeImmutable $date): ?int { return $date?->getTimestamp(); }

/** @param class-string<\Throwable> $type */
function throws(string $type, callable $call): \Throwable
{
    try { $call(); } catch (\Throwable $e) {
        if (!$e instanceof $type) { throw new \RuntimeException('Wrong exception: ' . $e::class, previous: $e); }
        return $e;
    }
    throw new \RuntimeException('Expected exception ' . $type);
}

final class TestClock implements ClockInterface
{
    public function __construct(public DateTimeImmutable $time) {}
    public function now(): DateTimeImmutable { return $this->time; }
}

final class Collector implements TaskDispatcherInterface
{
    /** @var list<Occurrence> */
    public array $items = [];
    public ?\Throwable $error = null;
    public function dispatch(Occurrence $occurrence): void {
        $this->items[] = $occurrence;
        if ($this->error !== null) { throw $this->error; }
    }
}

function task(string $id, ScheduleInterface $schedule, MissedRunPolicy $policy = MissedRunPolicy::CatchUp, ?int $grace = null): ScheduledTask
{
    return new ScheduledTask($id, 'reports.generate', 'payload', $schedule, $policy, $grace);
}

/** @return array{TestClock, MemoryStore, Scheduler} */
function setup(int $now = 100, int $capacity = 100): array
{
    $clock = new TestClock(at($now));
    $store = new MemoryStore($clock, outboxCapacity: $capacity);
    return [$clock, $store, new Scheduler($store, $clock)];
}

/** @return array<string, \Closure(): void> */
function cases(): array
{
    return [
        'once has strict next and inclusive previous' => static function (): void {
            $s = new OnceSchedule(at(10));
            same(ts($s->nextRunAfter(at(9))), 10);
            same($s->nextRunAfter(at(10)), null);
            same($s->previousRunAtOrBefore(at(9)), null);
            same(ts($s->previousRunAtOrBefore(at(10))), 10);
        },
        'interval is anchored and handles fractional query boundaries' => static function (): void {
            $s = new IntervalSchedule(at(10), 3);
            same(ts($s->nextRunAfter(at(1))), 10);
            same(ts($s->nextRunAfter(at('1970-01-01 00:00:10.999999Z'))), 13);
            same(ts($s->previousRunAtOrBefore(at(18))), 16);
            same($s->previousRunAtOrBefore(at(9)), null);
            same((new IntervalSchedule(at(253402300799), PHP_INT_MAX))->nextRunAfter(at(253402300799)), null);
            same((new IntervalSchedule(at(1), PHP_INT_MAX))->nextRunAfter(at(1)), null);
        },
        'composite merges and deduplicates' => static function (): void {
            $s = new CompositeSchedule(new IntervalSchedule(at(10), 10), new OnceSchedule(at(20)), new OnceSchedule(at(15)));
            same(ts($s->nextRunAfter(at(10))), 15);
            same(ts($s->nextRunAfter(at(15))), 20);
            same(ts($s->nextRunAfter(at(20))), 30);
            same(ts($s->previousRunAtOrBefore(at(25))), 20);
        },
        'cron calendar, leap years, OR days and named fields' => static function (): void {
            $s = new CronSchedule('0 12 29 FEB *');
            same(ts($s->nextRunAfter(at('2096-02-29 12:00Z'))), ts(at('2104-02-29 12:00Z')));
            same(ts($s->previousRunAtOrBefore(at('2104-02-28 12:00Z'))), ts(at('2096-02-29 12:00Z')));
            $s = new CronSchedule('30 4 1,15 * FRI');
            same(ts($s->nextRunAfter(at('2026-12-01 04:30Z'))), ts(at('2026-12-04 04:30Z')));
            $s = new CronSchedule('0 0 * * 7');
            same(ts($s->nextRunAfter(at('2026-12-04 12:00Z'))), ts(at('2026-12-06 00:00Z')));
        },
        'cron DST gap skips and fold yields two distinct instants' => static function (): void {
            $s = new CronSchedule('30 2 * * *', new DateTimeZone('Europe/Stockholm'));
            same(ts($s->nextRunAfter(at('2026-03-28 01:30Z'))), ts(at('2026-03-30 00:30Z')));
            $first = $s->nextRunAfter(at('2026-10-25 00:00Z'));
            same(ts($first), ts(at('2026-10-25 00:30Z')));
            same(ts($s->nextRunAfter($first)), ts(at('2026-10-25 01:30Z')));
            same(ts($s->previousRunAtOrBefore(at('2026-10-25 01:00Z'))), ts($first));
        },
        'invalid configuration and impossible dates rejected' => static function (): void {
            foreach (['* * * *', '60 * * * *', '*/0 * * * *', '1-0 * * * *', '0 0 31 FEB *', '0 0 * * MON-SUN', '0 0 * * * command', '0 0 * * 2#3'] as $expression) {
                throws(InvalidScheduleException::class, static fn () => new CronSchedule($expression));
            }
            throws(\InvalidArgumentException::class, static fn () => new IntervalSchedule(at(0), 0));
            throws(\InvalidArgumentException::class, static fn () => new OnceSchedule(at(-1)));
            throws(\InvalidArgumentException::class, static fn () => new OnceSchedule(at('2026-01-01T00:00:00.1Z')));
            throws(\InvalidArgumentException::class, static fn () => task('x', new OnceSchedule(at(0)), MissedRunPolicy::Skip));
        },
        'catch-up is bounded, registration inclusive, repeated tick never restages' => static function (): void {
            [, $store, $scheduler] = setup(100);
            same($scheduler->register(task('a', new IntervalSchedule(at(10), 10)), at(20)), true);
            same($scheduler->register(task('a', new OnceSchedule(at(20))), at(20)), false);
            same($scheduler->tick(5, 3)->staged, 3);
            same(ts($store->state('a')?->nextRun), 50);
            same($scheduler->tick(5, 3)->staged, 3);
            same($scheduler->tick(5, 3)->staged, 3);
            same($scheduler->tick()->staged, 0);
            same($store->pendingCount, 9);
        },
        'latest coalesces large backlog directly' => static function (): void {
            [, $store, $scheduler] = setup(1000000000);
            $scheduler->register(task('a', new IntervalSchedule(at(0), 1), MissedRunPolicy::Latest), at(0));
            same($scheduler->tick(1, 1)->staged, 1);
            same(ts($store->state('a')?->nextRun), 1000000001);
            same(ts($store->claim(10)?->occurrence->scheduledAt), 1000000000);
        },
        'skip grace is inclusive and skips stale backlog without enumeration' => static function (): void {
            [, $store, $scheduler] = setup(100);
            $scheduler->register(task('a', new IntervalSchedule(at(0), 10), MissedRunPolicy::Skip, 20), at(0));
            same($scheduler->tick(1, 10)->staged, 3);
            $times = [];
            while (($d = $store->claim(10)) !== null) { $times[] = ts($d->occurrence->scheduledAt); same($store->acknowledge($d), true); }
            same($times, [80, 90, 100]);
        },
        'skip expired one-shot without staging' => static function (): void {
            [, $store, $scheduler] = setup(100);
            $scheduler->register(task('a', new OnceSchedule(at(10)), MissedRunPolicy::Skip, 5), at(0));
            $report = $scheduler->tick();
            same($report->staged, 0); same($report->advanced, 1);
            same($store->state('a')?->nextRun, null);
        },
        'pause preserves cursor, invalidates CAS, resume applies policy' => static function (): void {
            [, $store, $scheduler] = setup(100);
            $scheduler->register(task('a', new IntervalSchedule(at(0), 10), MissedRunPolicy::Latest), at(0));
            $state = $store->state('a');
            $plan = (new \Componenta\Scheduler\Planner())->plan($state, at(100), 5);
            same($store->setPaused('a', true), true);
            same($store->commit($plan), CommitResult::Conflict);
            same($scheduler->tick()->staged, 0);
            same($store->setPaused('a', false), true);
            same($scheduler->tick()->staged, 1);
            same(ts($store->state('a')?->nextRun), 110);
        },
        'competing planners cannot stage the same occurrence twice' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $state = $store->state('a');
            $p = new \Componenta\Scheduler\Planner();
            $a = $p->plan($state, at(10), 1);
            $b = $p->plan($state, at(10), 1);
            same($store->commit($a), CommitResult::Committed);
            same($store->commit($b), CommitResult::Conflict);
            same($store->pendingCount, 1);
        },
        'a foreign store snapshot cannot advance another authority' => static function (): void {
            [$clock, $left, $scheduler] = setup(10);
            $right = new MemoryStore($clock);
            $task = task('same', new OnceSchedule(at(10)));
            $initial = new ScheduleState($task, 0, at(10));
            same($left->register($initial), true);
            same($right->register($initial), true);
            $planner = new \Componenta\Scheduler\Planner();
            $plan = $planner->plan($left->state('same'), at(10), 1);
            same($right->commit($plan), CommitResult::Conflict);
            same($right->pendingCount, 0);
            same($right->state('same')?->revision, 0);
            same($left->commit($plan), CommitResult::Committed);
            same((new Scheduler($right, $clock))->tick()->staged, 1);
        },
        'unordered due batch is rejected before any commit' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(9))), at(0));
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0));
            $bad = new class($store) implements \Componenta\Scheduler\ScheduleStoreInterface {
                public function __construct(private MemoryStore $store) {}
                public function register(ScheduleState $initial): bool { return $this->store->register($initial); }
                public function state(string $taskId): ?ScheduleState { return $this->store->state($taskId); }
                public function status(string $taskId): \Componenta\Scheduler\RegistrationStatus { return $this->store->status($taskId); }
                public function retire(string $taskId): \Componenta\Scheduler\RetirementResult { return $this->store->retire($taskId); }
                public function replace(string $taskId, ScheduleState $initial): \Componenta\Scheduler\ReplacementResult { return $this->store->replace($taskId, $initial); }
                public function setPaused(string $taskId, bool $paused): bool { return $this->store->setPaused($taskId, $paused); }
                public function due(DateTimeImmutable $at, int $limit): array { return array_reverse($this->store->due($at, $limit)); }
                public function commit(\Componenta\Scheduler\SchedulePlan $plan): CommitResult { return $this->store->commit($plan); }
            };
            throws(ScheduleContractException::class, static fn () => (new Scheduler($bad, $clock))->tick());
            same($store->pendingCount, 0);
            same($store->state('a')?->revision, 0);
            same($store->state('b')?->revision, 0);
            same($scheduler->tick()->staged, 2);
        },
        'capacity rejection leaves cursor and pending data unchanged' => static function (): void {
            [, $store, $scheduler] = setup(30, 2);
            $scheduler->register(task('a', new IntervalSchedule(at(10), 10)), at(10));
            same($scheduler->tick(1, 3)->capacityBlocked, 1);
            same($store->pendingCount, 0); same(ts($store->state('a')?->nextRun), 10);
            same($scheduler->tick(1, 2)->staged, 2);
            same($scheduler->tick(1, 1)->capacityBlocked, 1);
            $d = $store->claim(10); same($store->acknowledge($d), true);
            same($scheduler->tick(1, 1)->staged, 1);
        },
        'lease expiration, fencing and stable occurrence identity' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
            $scheduler->tick();
            $a = $store->claim(5);
            same($store->claim(5), null);
            $clock->time = at(15);
            same($store->acknowledge($a), false);
            $b = $store->claim(5);
            same($a->occurrence->id, $b->occurrence->id);
            same($a->token === $b->token, false);
            same($store->acknowledge($a), false);
            same($store->acknowledge($b), true);
            same($store->pendingCount, 0);
        },
        'observed lease expiry cannot be reversed by a clock rollback' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $d = $store->claim(5);
            $clock->time = at(15); same($store->acknowledge($d), false);
            $clock->time = at(11); same($store->acknowledge($d), false);
            same($store->claim(5)?->occurrence->id, $d->occurrence->id);
        },
        'lease duration is not shortened by fractional wall seconds' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('fractional', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $clock->time = at('1970-01-01T00:00:10.999999Z');
            $d = $store->claim(5);
            same($d->leaseUntil->format('U.u'), '15.999999');
            $clock->time = at('1970-01-01T00:00:15.999998Z');
            same($store->claim(5), null);
            same($store->acknowledge($d), true);
        },
        'delayed release keeps identity and respects the exact deadline' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('release', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $d = $store->claim(5);
            $clock->time = at('1970-01-01T00:00:11.500000Z');
            same($store->release($d, 2), true);
            same($store->acknowledge($d), false);
            $clock->time = at('1970-01-01T00:00:13.499999Z'); same($store->claim(5), null);
            $clock->time = at('1970-01-01T00:00:13.500000Z');
            $e = $store->claim(5); same($e->occurrence->id, $d->occurrence->id);
            same($e->token === $d->token, false);
        },
        'retry of an expired claim does not starve other eligible items' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            foreach (['a', 'b'] as $id) { $scheduler->register(task($id, new OnceSchedule(at(10))), at(0)); }
            $scheduler->tick();
            $a = $store->claim(5); same($a->occurrence->taskId, 'a');
            $clock->time = at(15);
            $b = $store->claim(5); same($b->occurrence->taskId, 'b');
            $a2 = $store->claim(5); same($a2->occurrence->id, $a->occurrence->id);
        },
        'rare calendar combinations can cross decades' => static function (): void {
            $s = new CronSchedule('0 0 29 FEB */7');
            same(ts($s->nextRunAfter(at('2004-02-29 00:00Z'))), ts(at('2032-02-29 00:00Z')));
            same(ts($s->previousRunAtOrBefore(at('2032-02-28 23:59Z'))), ts(at('2004-02-29 00:00Z')));
        },
        'wildcard list order cannot change day matching' => static function (): void {
            $a = new CronSchedule('0 0 */2,2 * MON');
            $b = new CronSchedule('0 0 2,*/2 * MON');
            $at = at('2026-12-01 01:00Z');
            same(ts($a->nextRunAfter($at)), ts($b->nextRunAfter($at)));
        },
        'cron supports fractional-hour offsets, dateline gaps and historical seconds' => static function (): void {
            $s = new CronSchedule('45 1 * * *', new DateTimeZone('Australia/Lord_Howe'));
            $a = $s->nextRunAfter(at('2026-04-04 12:00Z'));
            same(ts($a), ts(at('2026-04-04 14:45Z')));
            same(ts($s->nextRunAfter($a)), ts(at('2026-04-04 15:15Z')));
            $s = new CronSchedule('0 12 * * *', new DateTimeZone('Pacific/Apia'));
            same(ts($s->nextRunAfter(at('2011-12-29 22:00Z'))), ts(at('2011-12-30 22:00Z')));
            $s = new CronSchedule('0 0 * * *', new DateTimeZone('Africa/Monrovia'));
            same(ts($s->nextRunAfter(at('1970-01-01 00:00Z'))), ts(at('1970-01-01 00:44:30Z')));
            same(ts($s->previousRunAtOrBefore(at('1970-01-01 00:44:31Z'))), ts(at('1970-01-01 00:44:30Z')));
        },
        'failed dispatch remains recoverable with the original id' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $target = new Collector(); $error = new \RuntimeException('uncertain'); $target->error = $error;
            $pub = new OutboxPublisher($store, $target, 5);
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $error);
            same($pub->publishOne(), PublishResult::Idle);
            $clock->time = at(15); $target->error = null;
            same($pub->publishOne(), PublishResult::Published);
            same(count($target->items), 2); same($target->items[0]->id, $target->items[1]->id);
            same($pub->publishOne(), PublishResult::Idle);
        },
        'publisher reports lost lease after a successful downstream acceptance' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $target = new class($clock) implements TaskDispatcherInterface {
                public function __construct(private TestClock $clock) {}
                public function dispatch(Occurrence $occurrence): void { $this->clock->time = at(15); }
            };
            same((new OutboxPublisher($store, $target, 5))->publishOne(), PublishResult::LeaseLost);
            same($store->pendingCount, 1);
        },
        'local overlap gate releases after failure' => static function (): void {
            $inner = new class implements TaskDispatcherInterface {
                public ?NonOverlappingDispatcher $outer = null;
                public int $calls = 0;
                public function dispatch(Occurrence $occurrence): void {
                    ++$this->calls;
                    if ($this->calls === 1) { $this->outer->dispatch($occurrence); }
                }
            };
            $gate = new NonOverlappingDispatcher($inner); $inner->outer = $gate;
            $o = new Occurrence(task('a', new OnceSchedule(at(10))), at(10));
            throws(OverlapException::class, static fn () => $gate->dispatch($o));
            $gate->dispatch($o); same($inner->calls, 2);
        },
        'invalid custom schedule cannot advance or stage' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $bad = new class implements ScheduleInterface {
                public function nextRunAfter(DateTimeImmutable $after): ?DateTimeImmutable { return $after->getTimestamp() < 10 ? at(10) : $after; }
                public function previousRunAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable { return $at; }
            };
            $scheduler->register(task('bad', $bad), at(10));
            throws(ScheduleContractException::class, static fn () => $scheduler->tick());
            same($store->pendingCount, 0); same(ts($store->state('bad')?->nextRun), 10);
        },
    ];
}
