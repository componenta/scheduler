<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{DeliveryLimits, FixedPublicationRetryPolicy, MemoryStore, OnceSchedule, OutboxPublisher, PublishResult, ScheduledTask, Scheduler};
use Componenta\Scheduler\Exception\PublicationRecoveryException;
use Componenta\Scheduler\Internal\Time;
use InvalidArgumentException;
use RuntimeException;

/** @return array<string, \Closure(): void> */
function deliveryLimitCases(): array
{
    return [
        'delivery policy distinguishes lease and delay limits and always enforces the epoch range' => static function (): void {
            $defaults = new DeliveryLimits();
            same(DeliveryLimits::DEFAULT_MAX_SECONDS, 604800);
            same($defaults->maxLeaseSeconds, DeliveryLimits::DEFAULT_MAX_SECONDS);
            same($defaults->maxDelaySeconds, DeliveryLimits::DEFAULT_MAX_SECONDS);
            same($defaults->acceptsLease(604800), true);
            same($defaults->acceptsLease(604801), false);
            foreach ([0, -1, Time::MAX + 1] as $bad) {
                throws(InvalidArgumentException::class, static fn () => new DeliveryLimits(maxLeaseSeconds: $bad));
            }
            foreach ([-1, Time::MAX + 1] as $bad) {
                throws(InvalidArgumentException::class, static fn () => new DeliveryLimits(maxDelaySeconds: $bad));
            }
            $strict = new DeliveryLimits(1, 0);
            same($strict->acceptsLease(1), true);
            same($strict->acceptsLease(0), false);
            same($strict->acceptsLease(2), false);
            same($strict->acceptsDelay(0), true);
            same($strict->acceptsDelay(1), false);
            $unlimited = DeliveryLimits::unlimited();
            same([$unlimited->maxLeaseSeconds, $unlimited->maxDelaySeconds], [null, null]);
            foreach ([Time::MAX + 1, PHP_INT_MAX] as $bad) {
                same($unlimited->acceptsLease($bad), false);
                same($unlimited->acceptsDelay($bad), false);
            }
            same($unlimited->acceptsLease(Time::MAX), true);
            same($unlimited->acceptsDelay(Time::MAX), true);
        },
        'long lease renewal and release retain exact identity and fractional deadlines' => static function (): void {
            $clock = new TestClock(at('1970-01-01T00:00:10.123456Z'));
            $limits = new DeliveryLimits(900000, 700000);
            $store = new MemoryStore($clock, deliveryLimits: $limits);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('long', new OnceSchedule(at(10))), at(0));
            same($scheduler->tick()->staged, 1);
            throws(InvalidArgumentException::class, static fn () => $store->claim(900001));
            $first = $store->claim(604801);
            same(Time::microseconds($first->leaseUntil), 604811123456);
            $renewed = $store->renew($first, 900000);
            same(Time::microseconds($renewed->leaseUntil), 900010123456);
            same([$renewed->token, $renewed->attempt], [$first->token, 1]);
            throws(InvalidArgumentException::class, static fn () => $store->release($renewed, 700001));
            same($store->release($first, 700000), true);
            $clock->time = Time::atMicroseconds(700010123455);
            same($store->claim(1), null);
            $clock->time = Time::atMicroseconds(700010123456);
            $second = $store->claim(1);
            same([$second->occurrence->id, $second->attempt], [$first->occurrence->id, 2]);
            same($store->acknowledge($first), false);
            same($store->acknowledge($second), true);
        },
        'unlimited delivery duration cannot overflow the supported epoch or mutate live claims' => static function (): void {
            $clock = new TestClock(at(0));
            $store = new MemoryStore($clock, deliveryLimits: DeliveryLimits::unlimited());
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('edge', new OnceSchedule(at(0))), at(0));
            $scheduler->tick();
            throws(InvalidArgumentException::class, static fn () => $store->claim(PHP_INT_MAX));
            $delivery = $store->claim(Time::MAX);
            same(ts($delivery->leaseUntil), Time::MAX);
            same($delivery->attempt, 1);
            $clock->time = at(1);
            throws(InvalidArgumentException::class, static fn () => $store->renew($delivery, Time::MAX));
            throws(InvalidArgumentException::class, static fn () => $store->release($delivery, Time::MAX));
            same($store->pendingCount, 1);
            same($store->claim(1), null);
            same($store->acknowledge($delivery), true);
        },
        'publisher and retry policy accept configured long delays and preserve downstream errors' => static function (): void {
            $clock = new TestClock(at(10));
            $limits = new DeliveryLimits(700000, 700000);
            $store = new MemoryStore($clock, deliveryLimits: $limits);
            $scheduler = new Scheduler($store, $clock);
            $scheduler->register(task('retry', new OnceSchedule(at(10))), at(0));
            $scheduler->tick();
            $collector = new Collector();
            $error = new RuntimeException('uncertain acceptance');
            $collector->error = $error;
            $policy = new FixedPublicationRetryPolicy(604801, $limits);
            throws(InvalidArgumentException::class, static fn () => new OutboxPublisher($store, $collector, 604801));
            $publisher = new OutboxPublisher($store, $collector, 604801, $policy, $limits);
            same(throws(RuntimeException::class, $publisher->publishOne(...)), $error);
            $clock->time = at(604810);
            same($publisher->publishOne(), PublishResult::Idle);
            $clock->time = at(604811);
            $collector->error = null;
            same($publisher->publishOne(), PublishResult::Published);
            same(count($collector->items), 2);
            same($collector->items[0]->id, $collector->items[1]->id);
        },
        'payload policy allows explicit larger binary data and zero only permits empty data' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $schedule = new OnceSchedule(at(10));
            $large = str_repeat("\x00\xff", 524289);
            throws(InvalidArgumentException::class, static fn () => new ScheduledTask('large', 'run', $large, $schedule));
            throws(InvalidArgumentException::class, static fn () => new ScheduledTask('large', 'run', 'x', $schedule, maxPayloadBytes: 0));
            throws(InvalidArgumentException::class, static fn () => new ScheduledTask('large', 'run', '', $schedule, maxPayloadBytes: -1));
            same((new ScheduledTask('empty', 'run', '', $schedule, maxPayloadBytes: 0))->payload, '');
            $task = new ScheduledTask('large', 'run', $large, $schedule, maxPayloadBytes: strlen($large));
            same($scheduler->register($task, at(0)), true);
            same($scheduler->tick()->staged, 1);
            $delivery = $store->claim(10);
            same($delivery->occurrence->payload, $large);
            same($store->acknowledge($delivery), true);
            same((new ScheduledTask('unlimited', 'run', $large, $schedule, maxPayloadBytes: null))->payload, $large);
        },
    ];
}
