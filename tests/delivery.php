<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, MemoryStore, OnceSchedule, Scheduler};

/** @return array<string, \Closure(): void> */
function deliveryCases(): array
{
    return [
        'renewal keeps acquisition identity and never shortens a lease' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('renew', new OnceSchedule(at(10))), at(0));
            $scheduler->tick();
            $clock->time = at('1970-01-01T00:00:10.500000Z');
            $first = $store->claim(5);
            same($first->attempt, 1);
            $clock->time = at('1970-01-01T00:00:11.250000Z');
            $unchanged = $store->renew($first, 1);
            same($unchanged->leaseUntil->format('U.u'), '15.500000');
            $extended = $store->renew($first, 10);
            same($extended->leaseUntil->format('U.u'), '21.250000');
            same($extended->attempt, 1);
            same($extended->token, $first->token);
            same($extended->occurrence, $first->occurrence);
            same($first->leaseUntil->format('U.u'), '15.500000');
            $clock->time = at(16);
            same($store->claim(5), null);
            // Old snapshots retain the same acquisition authority after renewal.
            same($store->acknowledge($first), true);
            same($store->renew($extended, 10), null);
        },
        'renewal at expiry is rejected and cannot regain an old token' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('expiry', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $first = $store->claim(5);
            $clock->time = at(15);
            same($store->renew($first, 10), null);
            $second = $store->claim(5);
            same($second->attempt, 2);
            same($second->occurrence->id, $first->occurrence->id);
            same($second->token === $first->token, false);
            $clock->time = at(12);
            same($store->renew($first, 100), null);
            same($store->release($first), false);
            same($store->renew($second, 10)->leaseUntil->getTimestamp(), 25);
            same($store->acknowledge($second), true);
        },
        'attempts count only acquisitions through delayed release and renewal' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('attempts', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $first = $store->claim(5);
            same($first->attempt, 1);
            same($store->renew($first, 5)->attempt, 1);
            same($store->release($first, 2), true);
            same($store->claim(5), null);
            $clock->time = at(12);
            $second = $store->claim(5);
            same($second->attempt, 2);
            same($store->release($second), true);
            $third = $store->claim(5);
            same($third->attempt, 3);
            same($third->occurrence->id, $first->occurrence->id);
            same($store->acknowledge($third), true);
            same($store->claim(5), null);
        },
        'invalid or overflowing renewal leaves existing claim intact' => static function (): void {
            [$clock, $store, $scheduler] = setup(253402300790);
            $scheduler->register(task('end', new OnceSchedule(at(253402300790))), at(0)); $scheduler->tick();
            $first = $store->claim(5);
            throws(\InvalidArgumentException::class, static fn () => $store->renew($first, 0));
            throws(\InvalidArgumentException::class, static fn () => $store->renew($first, 604801));
            throws(\InvalidArgumentException::class, static fn () => $store->renew($first, 10));
            throws(\InvalidArgumentException::class, static fn () => new Delivery($first->occurrence, 'token', at(253402300795), 0));
            $clock->time = at(253402300794);
            same($store->claim(1), null);
            same($store->acknowledge($first), true);
        },
        'renewal cannot cross store authorities' => static function (): void {
            [$clock, $left, $scheduler] = setup(10);
            $right = new MemoryStore($clock);
            $other = new Scheduler($right, $clock);
            $task = task('same', new OnceSchedule(at(10)));
            $scheduler->register($task, at(0)); $other->register($task, at(0));
            $scheduler->tick(); $other->tick();
            $a = $left->claim(5); $b = $right->claim(5);
            same($a->occurrence->id, $b->occurrence->id);
            same($right->renew($a, 10), null);
            same($left->renew($b, 10), null);
            same($right->acknowledge($b), true);
            same($left->acknowledge($a), true);
        },
        'delivery model agrees over 3000 randomized transitions' => static function (): void {
            mt_srand(469821);
            [$clock, $store, $scheduler] = setup(100);
            $now = $observed = 100;
            $attempt = 0;
            $until = $available = 0;
            $current = null;
            $handles = [];
            $scheduler->register(task('model-delivery', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            for ($i = 0; $i < 3000; ++$i) {
                $now = max(0, $now + mt_rand(-3, 5));
                $clock->time = at($now);
                $observed = max($observed, $now);
                $duration = mt_rand(1, 15);
                if ($handles === [] || mt_rand(0, 2) === 0) {
                    $delivery = $store->claim($duration);
                    if ($observed >= $available && $observed >= $until) {
                        ++$attempt;
                        $until = $observed + $duration;
                        same($delivery->attempt, $attempt);
                        same(ts($delivery->leaseUntil), $until);
                        $current = $delivery->token;
                        $handles[] = $delivery;
                    } else { same($delivery, null); }
                    continue;
                }
                $handle = $handles[mt_rand(0, count($handles) - 1)];
                $owns = $handle->token === $current && $observed < $until;
                if (mt_rand(0, 1) === 0) {
                    $result = $store->renew($handle, $duration);
                    if ($owns) {
                        $until = max($until, $observed + $duration);
                        same($result->token, $current);
                        same($result->attempt, $attempt);
                        same(ts($result->leaseUntil), $until);
                        $handles[] = $result;
                    } else { same($result, null); }
                } else {
                    $delay = mt_rand(0, 10);
                    same($store->release($handle, $delay), $owns);
                    if ($owns) { $current = null; $until = 0; $available = $observed + $delay; }
                }
                same($store->pendingCount, 1);
            }
        },
    ];
}
