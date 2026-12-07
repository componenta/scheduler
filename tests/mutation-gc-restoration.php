<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{CommitResult, Delivery, MemoryStore, OnceSchedule, OutboxPollStatus, Planner, ScheduleState, Scheduler};
use DateTimeImmutable;
use Fiber;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function gcRestorationCases(): array
{
    return [
        'conditional pause and every lease settlement preserve the caller GC setting' => static function (): void {
            $previous = gc_enabled();
            try {
                foreach ([true, false] as $enabled) {
                    $enabled ? gc_enable() : gc_disable();
                    $clock = new TestClock(at(10));
                    $store = new MemoryStore($clock);
                    $scheduler = new Scheduler($store, $clock);
                    $observe = static function (callable $operation) use ($enabled): mixed {
                        try { return $operation(); }
                        finally { same(gc_enabled(), $enabled); }
                    };
                    $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
                    $initial = $store->state('a') ?? throw new RuntimeException('Missing snapshot.');
                    same($observe(static fn () => $store->pauseIfCurrent($initial)), true);
                    same($observe(static fn () => $store->pauseIfCurrent($initial)), false);
                    same($store->setPaused('a', false), true);
                    $current = $store->state('a') ?? throw new RuntimeException('Missing snapshot.');
                    same($observe(static fn () => $store->commit((new Planner())->plan($current, at(10), 1))), CommitResult::Committed);
                    $a = $store->claim(5) ?? throw new RuntimeException('Missing acquisition.');
                    $renewed = $observe(static fn () => $store->renew($a, 10));
                    same($renewed?->leaseUntil->getTimestamp(), 20);
                    same($observe(static fn () => $store->release($a, 2)), true);
                    same($observe(static fn () => $store->renew($a, 5)), null);
                    same($observe(static fn () => $store->release($a)), false);
                    same($observe(static fn () => $store->acknowledge($a)), false);
                    $clock->time = at(12);
                    $b = $store->claim(5) ?? throw new RuntimeException('Missing redelivery.');
                    same($observe(static fn () => $store->acknowledge($b)), true);
                    same($observe(static fn () => $store->acknowledge($b)), false);
                    same($store->pendingCount, 0);
                    $clock->time = at(253402300798);
                    $scheduler->register(task('last', new OnceSchedule($clock->time)), at(0));
                    same($scheduler->tick()->staged, 1);
                    $last = $store->claim(1) ?? throw new RuntimeException('Missing last acquisition.');
                    throws(InvalidArgumentException::class, static fn () => $observe(static fn () => $store->renew($last, 2)));
                    throws(InvalidArgumentException::class, static fn () => $observe(static fn () => $store->release($last, 2)));
                    same($observe(static fn () => $store->acknowledge($last)), true);
                    same($store->pendingCount, 0);
                }
            } finally {
                $previous ? gc_enable() : gc_disable();
            }
        },
        'a suspended clock cannot reopen an earlier lease observation after another acquisition' => static function (): void {
            $previous = gc_enabled();
            try {
                foreach ([true, false] as $enabled) {
                    $enabled ? gc_enable() : gc_disable();
                    $clock = new class implements ClockInterface {
                        public DateTimeImmutable $time;
                        public bool $suspend = false;
                        public function now(): DateTimeImmutable
                        {
                            $sample = $this->time;
                            if ($this->suspend) {
                                $this->suspend = false;
                                Fiber::suspend();
                            }
                            return $sample;
                        }
                    };
                    $clock->time = at(10);
                    $store = new MemoryStore($clock);
                    $scheduler = new Scheduler($store, $clock);
                    $scheduler->register(task('a', new OnceSchedule(at(10))), at(0));
                    same($scheduler->tick()->staged, 1);
                    $clock->suspend = true;
                    $outer = new Fiber(static fn () => $store->poll(5));
                    $outer->start();
                    same($outer->isSuspended(), true);
                    same(gc_enabled(), $enabled);
                    $clock->time = at(20);
                    $acquired = $store->poll(5);
                    same($acquired instanceof Delivery, true);
                    $outer->resume();
                    same($outer->getReturn(), OutboxPollStatus::Idle);
                    same(gc_enabled(), $enabled);
                    $diagnostics = $store->diagnostics;
                    same([$diagnostics->leaseClockSample?->getTimestamp(), $diagnostics->leaseClockHighWatermark?->getTimestamp(), $diagnostics->leaseClockLagMicroseconds], [10, 20, 10000000]);
                    same($store->acknowledge($acquired), true);
                    same($store->pendingCount, 0);
                }
            } finally {
                $previous ? gc_enable() : gc_disable();
            }
        },
    ];
}
