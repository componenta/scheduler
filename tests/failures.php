<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{MemoryStore, OnceSchedule, Scheduler};

/** @return array{TestClock, MemoryStore, Scheduler} */
function failureSetup(int $now = 10, int $attemptLimit = 2, int $capacity = 100): array
{
    $clock = new TestClock(at($now));
    $store = new MemoryStore($clock, outboxCapacity: $capacity, maxDeliveryAttempts: $attemptLimit);
    return [$clock, $store, new Scheduler($store, $clock)];
}

/** @return array<string, \Closure(): void> */
function failureCases(): array
{
    return [
        'last lease expiration quarantines without claiming or deleting occurrence' => static function (): void {
            [$clock, $store, $scheduler] = failureSetup();
            $scheduler->register(task('failed', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $first = $store->claim(5);
            same($store->release($first, 2), true);
            $clock->time = at(12);
            $last = $store->claim(5);
            same($last->attempt, 2);
            $clock->time = at('1970-01-01T00:00:16.999999Z');
            same($store->claim(5), null); same($store->failedCount, 0);
            $clock->time = at('1970-01-01T00:00:17.125000Z');
            same($store->claim(5), null);
            $failure = $store->failure($first->occurrence->id);
            same($failure->occurrence, $first->occurrence);
            same($failure->attempts, 2);
            same($failure->failedAt->format('U.u'), '17.125000');
            same($store->pendingCount, 0); same($store->failedCount, 1);
            same($store->acknowledge($last), false);
            same($store->release($last), false);
            same($store->renew($last, 5), null);
            same($store->claim(5), null);
            same($store->failure($first->occurrence->id), $failure);
        },
        'successful final acquisition is acknowledged without quarantine' => static function (): void {
            [, $store, $scheduler] = failureSetup(attemptLimit: 1);
            $scheduler->register(task('success', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $last = $store->claim(5);
            same($last->attempt, 1);
            same($store->renew($last, 10)->attempt, 1);
            same($store->acknowledge($last), true);
            same($store->claim(5), null); same($store->failedCount, 0);
            same($store->pendingCount, 0);
        },
        'failure maintenance skips exhausted work and respects shared capacity' => static function (): void {
            [, $store, $scheduler] = failureSetup(attemptLimit: 1, capacity: 2);
            $scheduler->register(task('a', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $a = $store->claim(5); same($store->release($a), true);
            $scheduler->register(task('b', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $b = $store->claim(5);
            same($b->occurrence->taskId, 'b'); same($store->failedCount, 1);
            same($store->pendingCount, 1);
            $scheduler->register(task('c', new OnceSchedule(at(10))), at(0));
            same($scheduler->tick()->capacityBlocked, 1);
            $failure = $store->failure($a->occurrence->id);
            same($store->redrive($failure), true);
            same($store->redrive($failure), false);
            same($store->discard($failure), false);
            same($store->pendingCount, 2); same($store->failedCount, 0);
            $again = $store->claim(5);
            same($again->occurrence->id, $a->occurrence->id); same($again->attempt, 1);
            same($again->token === $a->token, false);
            same($store->acknowledge($a), false);
            same($store->release($again), true);
            same($store->claim(5), null);
            $second = $store->failure($a->occurrence->id);
            same($second->failureId === $failure->failureId, false);
            same($store->discard($failure), false);
            same($store->redrive($failure), false);
            same($store->discard($second), true);
            same($store->discard($second), false);
            same($scheduler->tick()->staged, 1);
            same($store->acknowledge($b), true);
            same($store->claim(5)->occurrence->taskId, 'c');
        },
        'exhausted release observes delay and monotonic high-water mark' => static function (): void {
            [$clock, $store, $scheduler] = failureSetup(attemptLimit: 1);
            $scheduler->register(task('deferred-failure', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $first = $store->claim(5);
            $clock->time = at('1970-01-01T00:00:11.500000Z');
            same($store->release($first, 2), true);
            $clock->time = at('1970-01-01T00:00:13.499999Z');
            same($store->claim(5), null); same($store->failedCount, 0);
            $clock->time = at('1970-01-01T00:00:13.500000Z');
            same($store->claim(5), null); same($store->failedCount, 1);
            $failure = $store->failure($first->occurrence->id);
            $clock->time = at(1);
            same($store->redrive($failure), true);
            same($store->claim(5)->leaseUntil->format('U.u'), '18.500000');
        },
        'failed records are paginated by binary occurrence id and fenced across stores' => static function (): void {
            [$clock, $store, $scheduler] = failureSetup(attemptLimit: 1);
            $other = new MemoryStore($clock, maxDeliveryAttempts: 1);
            $otherScheduler = new Scheduler($other, $clock);
            foreach (['x', 'y', 'z'] as $name) {
                $task = task($name, new OnceSchedule(at(10)));
                $scheduler->register($task, at(0)); $otherScheduler->register($task, at(0));
            }
            $scheduler->tick(); $otherScheduler->tick();
            foreach ([$store, $other] as $authority) {
                for ($i = 0; $i < 3; ++$i) { $d = $authority->claim(5); same($authority->release($d), true); }
                same($authority->claim(5), null);
                same($authority->failedCount, 3);
            }
            $page = $store->failures(limit: 2);
            same(count($page), 2);
            same(strcmp($page[0]->occurrence->id, $page[1]->occurrence->id) < 0, true);
            $next = $store->failures(afterId: $page[1]->occurrence->id, limit: 2);
            same(count($next), 1);
            same(strcmp($page[1]->occurrence->id, $next[0]->occurrence->id) < 0, true);
            same($store->failures(afterId: $next[0]->occurrence->id), []);
            same($other->redrive($page[0]), false);
            same($other->discard($page[0]), false);
            same($other->failedCount, 3);
            throws(\InvalidArgumentException::class, static fn () => $store->failures(limit: 0));
            throws(\InvalidArgumentException::class, static fn () => $store->failures(limit: 1001));
            throws(\InvalidArgumentException::class, static fn () => new MemoryStore($clock, maxDeliveryAttempts: 0));
        },
        'claim prepares exhaustion and acquisition before mutating either' => static function (): void {
            [$clock, $store, $scheduler] = failureSetup(253402300790, 1);
            $scheduler->register(task('a', new OnceSchedule(at(253402300790))), at(0)); $scheduler->tick();
            $a = $store->claim(1); same($store->release($a), true);
            $scheduler->register(task('b', new OnceSchedule(at(253402300790))), at(0)); $scheduler->tick();
            throws(\InvalidArgumentException::class, static fn () => $store->claim(10));
            same($store->failedCount, 0); same($store->pendingCount, 2);
            same($store->claim(1)->occurrence->taskId, 'b');
            same($store->failedCount, 1); same($store->pendingCount, 1);
            same($store->failure($a->occurrence->id)->attempts, 1);
        },
        'bounded delivery model agrees over 2500 randomized transitions' => static function (): void {
            mt_srand(148932);
            [$clock, $store, $scheduler] = failureSetup(100, 3);
            $scheduler->register(task('model-failure', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $now = $observed = 100;
            $attempts = $until = $available = 0;
            $active = null; $failure = null; $id = null;
            $handles = []; $failures = [];
            for ($i = 0; $i < 2500; ++$i) {
                $now = max(0, $now + mt_rand(-2, 5));
                $clock->time = at($now);
                $operation = mt_rand(0, 3);
                if ($operation === 0 || $handles === []) {
                    $observed = max($observed, $now);
                    $duration = mt_rand(1, 6);
                    $d = $store->claim($duration);
                    if ($failure !== null || $observed < $until || $observed < $available) {
                        same($d, null);
                    } elseif ($attempts === 3) {
                        same($d, null);
                        $failure = $store->failure($id);
                        same($failure->attempts, 3);
                        same(ts($failure->failedAt), $observed);
                        $failures[] = $failure;
                        $active = null;
                    } else {
                        ++$attempts;
                        $until = $observed + $duration;
                        same($d->attempt, $attempts);
                        $id ??= $d->occurrence->id;
                        same($d->occurrence->id, $id);
                        $active = $d->token; $handles[] = $d;
                    }
                } elseif ($operation === 1 || $operation === 2) {
                    $observed = max($observed, $now);
                    $d = $handles[mt_rand(0, count($handles) - 1)];
                    $owns = $failure === null && $d->token === $active && $observed < $until;
                    if ($operation === 1) {
                        $delay = mt_rand(0, 5);
                        same($store->release($d, $delay), $owns);
                        if ($owns) { $active = null; $until = 0; $available = $observed + $delay; }
                    } else {
                        $duration = mt_rand(1, 5);
                        $r = $store->renew($d, $duration);
                        if ($owns) { $until = max($until, $observed + $duration); same(ts($r->leaseUntil), $until); same($r->attempt, $attempts); }
                        else { same($r, null); }
                    }
                } elseif ($failures !== []) {
                    $f = $failures[mt_rand(0, count($failures) - 1)];
                    $matches = $f === $failure;
                    same($store->redrive($f), $matches);
                    if ($matches) { $failure = null; $attempts = $until = $available = 0; $active = null; }
                }
                same($store->pendingCount, $failure === null ? 1 : 0);
                same($store->failedCount, $failure === null ? 0 : 1);
            }
            if (count($failures) < 2) { throw new \RuntimeException('Model did not exercise repeated exhaustion.'); }
        },
    ];
}
