<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\{Delivery, FailedOccurrence, FailedOutboxStoreInterface, MemoryStore, OutboxStoreInterface};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use RuntimeException;

/** An adapter with one genuine settlement defect, rather than a false observation. */
final readonly class BoundedSettlementProbe implements OutboxStoreInterface, FailedOutboxStoreInterface
{
    public function __construct(private MemoryStore $store, private string $fault) {}
    public function claim(int $leaseSeconds): ?Delivery { return $this->store->claim($leaseSeconds); }
    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery
    {
        return $this->fault === 'renew' && $delivery->attempt === 2 ? null : $this->store->renew($delivery, $leaseSeconds);
    }
    public function acknowledge(Delivery $delivery): bool
    {
        return !($this->fault === 'acknowledge' && $delivery->attempt === 2) && $this->store->acknowledge($delivery);
    }
    public function release(Delivery $delivery, int $delaySeconds = 0): bool { return $this->store->release($delivery, $delaySeconds); }
    public function failure(string $occurrenceId): ?FailedOccurrence { return $this->store->failure($occurrenceId); }
    public function failures(?string $afterId = null, int $limit = 100): array { return $this->store->failures($afterId, $limit); }
    public function redrive(FailedOccurrence $failure): bool { return $this->store->redrive($failure); }
    public function discard(FailedOccurrence $failure): bool
    {
        return $this->fault === 'discard' ? $this->store->redrive($failure) : $this->store->discard($failure);
    }
}

/** @return array<string, Closure(): void> */
function boundedSettlementCases(): array
{
    return [
        'bounded conformance detects discard that returns work to the outbox' => static function (): void {
            $fresh = static function (): StoreFixture {
                $clock = new TestClock(at(1767225500));
                $store = new MemoryStore($clock, maxDeliveryAttempts: 2);
                $broken = new BoundedSettlementProbe($store, 'discard');
                return new StoreFixture($store, $broken, static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; }, $broken);
            };
            $cases = StoreConformance::boundedCases($fresh);
            foreach ([
                'store: exhausted attempts and fenced recovery' => 'Discarded occurrence was redelivered.',
                'store: failure pages are bounded and strictly ordered' => 'Discarded page records were redelivered.',
            ] as $scenario => $diagnostic) {
                same(throws(RuntimeException::class, $cases[$scenario])->getMessage(), $diagnostic);
            }
        },
        'bounded conformance detects denial of renewal or acknowledgement of the last live acquisition' => static function (): void {
            foreach (['renew' => 'Final acquisition could not renew.', 'acknowledge' => 'Final acquisition could not acknowledge.'] as $fault => $diagnostic) {
                $fresh = static function () use ($fault): StoreFixture {
                    $clock = new TestClock(at(1767225500));
                    $store = new MemoryStore($clock, maxDeliveryAttempts: 2);
                    $broken = new BoundedSettlementProbe($store, $fault);
                    return new StoreFixture($store, $broken, static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; }, $broken);
                };
                $case = StoreConformance::boundedCases($fresh)['store: final allowed acquisition retains settlement authority'];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
            }
        },
    ];
}
