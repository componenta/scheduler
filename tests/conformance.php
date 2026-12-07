<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, MemoryStore, OutboxStoreInterface};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;

/**
 * A deliberately broken adapter: two alternating tokens per occurrence.
 * It translates the exposed token to the underlying current acquisition,
 * so an older snapshot with a recycled token really can settle newer work.
 */
final class CyclingTokenProbe implements OutboxStoreInterface
{
    /** @var array<string, int> */
    private array $counts = [];
    /** @var array<string, array{string, Delivery}> */
    private array $current = [];

    public function __construct(private OutboxStoreInterface $inner) {}

    public function claim(int $leaseSeconds): ?Delivery
    {
        $delivery = $this->inner->claim($leaseSeconds);
        if ($delivery === null) { return null; }
        $id = $delivery->occurrence->id;
        $count = $this->counts[$id] = ($this->counts[$id] ?? 0) + 1;
        $token = $id . ':' . ($count % 2);
        $this->current[$id] = [$token, $delivery];
        return new Delivery($delivery->occurrence, $token, $delivery->leaseUntil, $delivery->attempt);
    }

    private function translate(Delivery $delivery): ?Delivery
    {
        $current = $this->current[$delivery->occurrence->id] ?? null;
        return $current !== null && $current[0] === $delivery->token ? $current[1] : null;
    }

    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery
    {
        $current = $this->translate($delivery);
        $renewed = $current === null ? null : $this->inner->renew($current, $leaseSeconds);
        if ($renewed === null) { return null; }
        $this->current[$delivery->occurrence->id] = [$delivery->token, $renewed];
        return new Delivery($renewed->occurrence, $delivery->token, $renewed->leaseUntil, $renewed->attempt);
    }

    public function acknowledge(Delivery $delivery): bool
    {
        $current = $this->translate($delivery);
        if ($current === null || !$this->inner->acknowledge($current)) { return false; }
        unset($this->current[$delivery->occurrence->id]);
        return true;
    }

    public function release(Delivery $delivery, int $delaySeconds = 0): bool
    {
        $current = $this->translate($delivery);
        if ($current === null || !$this->inner->release($current, $delaySeconds)) { return false; }
        unset($this->current[$delivery->occurrence->id]);
        return true;
    }
}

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
        ['conformance detects an adapter that recycles nonadjacent acquisition tokens' => static function () use ($factory): void {
            foreach ([null, 2] as $attempts) {
                $fresh = static function () use ($factory, $attempts): StoreFixture {
                    $fixture = $factory($attempts);
                    return new StoreFixture($fixture->schedules, new CyclingTokenProbe($fixture->outbox), $fixture->setTime(...), $fixture->failures);
                };
                if ($attempts === null) {
                    $case = StoreConformance::coreCases($fresh)['store: third acquisition fences every previous token'];
                    same(throws(\RuntimeException::class, $case)->getMessage(), 'Acquisition reused a previous token.');
                } else {
                    $case = StoreConformance::boundedCases($fresh)['store: exhausted attempts and fenced recovery'];
                    same(throws(\RuntimeException::class, $case)->getMessage(), 'Redrive reused a prior acquisition token.');
                }
            }
        }, 'conformance detects an adapter that acknowledges stale tokens' => static function () use ($factory): void {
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
        }, 'conformance detects acknowledgement that leaves an occurrence recoverable' => static function () use ($factory): void {
            foreach ([false, true] as $defer) {
                $fresh = static function () use ($factory, $defer): StoreFixture {
                    $fixture = $factory();
                    $broken = new class($fixture->outbox, $defer) implements OutboxStoreInterface {
                        public function __construct(private OutboxStoreInterface $inner, private bool $defer) {}
                        public function claim(int $leaseSeconds): ?Delivery { return $this->inner->claim($leaseSeconds); }
                        public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery { return $this->inner->renew($delivery, $leaseSeconds); }
                        public function acknowledge(Delivery $delivery): bool
                        {
                            // Correctly reject expired/stale claims, but falsely
                            // report settlement for a live acquisition. In the
                            // second variant ownership is revoked by release,
                            // while the occurrence remains due at the deadline.
                            return $this->defer ? $this->inner->release($delivery, 5) : $this->inner->renew($delivery, 1) !== null;
                        }
                        public function release(Delivery $delivery, int $delaySeconds = 0): bool { return $this->inner->release($delivery, $delaySeconds); }
                    };
                    return new StoreFixture($fixture->schedules, $broken, $fixture->setTime(...));
                };
                $case = StoreConformance::coreCases($fresh)['store: lease expiry and fencing'];
                same(throws(\RuntimeException::class, $case)->getMessage(), $defer ? 'Acknowledged occurrence was redelivered.' : 'Acknowledged acquisition could renew.');
            }
        }],
    );
}
