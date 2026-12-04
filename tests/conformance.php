<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, MemoryStore, OutboxStoreInterface};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;

/** @return array<string, \Closure(): void> */
function conformanceCases(): array
{
    $factory = static function (?int $attempts = null, int $capacity = 100): StoreFixture {
        $clock = new TestClock(at(1767225600));
        $store = new MemoryStore($clock, outboxCapacity: $capacity, retiredCapacity: $capacity, maxDeliveryAttempts: $attempts);
        return new StoreFixture($store, $store, static function (DateTimeImmutable $time) use ($clock): void {
            $clock->time = $time;
        }, $store);
    };
    return array_merge(
        StoreConformance::coreCases($factory),
        StoreConformance::boundedCases(static fn (): StoreFixture => $factory(2)),
        StoreConformance::capacityCases(static fn (): StoreFixture => $factory(null, 1)),
        ['conformance detects an adapter that acknowledges stale tokens' => static function () use ($factory): void {
            $fresh = static function () use ($factory): StoreFixture {
                $fixture = $factory();
                $broken = new class($fixture->outbox) implements OutboxStoreInterface {
                    public function __construct(private OutboxStoreInterface $inner) {}
                    public function claim(int $leaseSeconds): ?Delivery { return $this->inner->claim($leaseSeconds); }
                    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery { return $this->inner->renew($delivery, $leaseSeconds); }
                    public function acknowledge(Delivery $delivery): bool { return true; }
                    public function release(Delivery $delivery, int $delaySeconds = 0): bool { return $this->inner->release($delivery, $delaySeconds); }
                };
                return new StoreFixture($fixture->schedules, $broken, $fixture->setTime(...));
            };
            $case = StoreConformance::coreCases($fresh)['store: lease expiry and fencing'];
            $error = throws(\RuntimeException::class, $case);
            same($error->getMessage(), 'Expired acknowledgement must fail.');
        }],
    );
}
