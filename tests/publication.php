<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Componenta\Scheduler\{Delivery, FixedPublicationRetryPolicy, MemoryStore, Occurrence, OnceSchedule, OutboxPublisher, OutboxStoreInterface, PublicationRetryPolicyInterface, PublishResult, TaskDispatcherInterface};
use Componenta\Scheduler\Exception\{PublicationRecoveryException, ScheduleContractException};
use Throwable;

/** A narrow fault injection adapter; the reference store owns actual state. */
final class PublicationFaultStore implements OutboxStoreInterface
{
    public ?Throwable $claimError = null;
    public ?Throwable $acknowledgeError = null;
    public ?Throwable $releaseError = null;
    public int $releaseCalls = 0;

    public function __construct(private readonly MemoryStore $inner) {}

    public function claim(int $leaseSeconds): ?Delivery
    {
        if ($this->claimError !== null) { throw $this->claimError; }
        return $this->inner->claim($leaseSeconds);
    }

    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery
    {
        return $this->inner->renew($delivery, $leaseSeconds);
    }

    public function acknowledge(Delivery $delivery): bool
    {
        if ($this->acknowledgeError !== null) { throw $this->acknowledgeError; }
        return $this->inner->acknowledge($delivery);
    }

    public function release(Delivery $delivery, int $delaySeconds = 0): bool
    {
        ++$this->releaseCalls;
        if ($this->releaseError !== null) { throw $this->releaseError; }
        return $this->inner->release($delivery, $delaySeconds);
    }
}

/** @return array<string, \Closure(): void> */
function publicationCases(): array
{
    return [
        'explicit retry delay preserves original throwable and occurrence' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('delay', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $target = new Collector(); $error = new \RuntimeException('uncertain'); $target->error = $error;
            $pub = new OutboxPublisher($store, $target, 60, new FixedPublicationRetryPolicy(2));
            $clock->time = at('1970-01-01T00:00:10.500000Z');
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $error);
            $clock->time = at('1970-01-01T00:00:12.499999Z');
            same($pub->publishOne(), PublishResult::Idle);
            $clock->time = at('1970-01-01T00:00:12.500000Z'); $target->error = null;
            same($pub->publishOne(), PublishResult::Published);
            same($target->items[0]->id, $target->items[1]->id);
            same($store->pendingCount, 0);
        },
        'retry policy observes attempt but has no settlement token and may keep lease' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('policy', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $target = new Collector(); $error = new \RuntimeException('dispatch error'); $target->error = $error;
            $policy = new class implements PublicationRetryPolicyInterface {
                public array $seen = [];
                public function delayAfterFailure(Occurrence $occurrence, int $attempt, Throwable $failure): ?int
                {
                    $this->seen[] = [$occurrence, $attempt, $failure];
                    return $attempt === 1 ? 0 : null;
                }
            };
            $pub = new OutboxPublisher($store, $target, 5, $policy);
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $error);
            same(count($target->items), 1); // no inline retry even with zero delay
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $error);
            same($policy->seen, [[$target->items[0], 1, $error], [$target->items[1], 2, $error]]);
            same($pub->publishOne(), PublishResult::Idle);
            $clock->time = at(15); $target->error = null;
            same($pub->publishOne(), PublishResult::Published);
            same(count($policy->seen), 2);
        },
        'failed policy or invalid delay preserves both causes and the live claim' => static function (): void {
            foreach ([true, false] as $policyThrows) {
                [, $store, $scheduler] = setup(10);
                $scheduler->register(task('error', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
                $fault = new PublicationFaultStore($store);
                $target = new Collector(); $error = new \RuntimeException('dispatch'); $target->error = $error;
                $secondary = new \RuntimeException('policy');
                $policy = new class($policyThrows, $secondary) implements PublicationRetryPolicyInterface {
                    public function __construct(private bool $throws, private Throwable $secondary) {}
                    public function delayAfterFailure(Occurrence $occurrence, int $attempt, Throwable $failure): ?int
                    {
                        if ($this->throws) { throw $this->secondary; }
                        return 604801;
                    }
                };
                $pub = new OutboxPublisher($fault, $target, 5, $policy);
                $e = throws(PublicationRecoveryException::class, static fn () => $pub->publishOne());
                same($e->dispatchFailure, $error); same($e->getPrevious(), $error);
                if ($policyThrows) { same($e->recoveryFailure, $secondary); }
                else { same($e->recoveryFailure instanceof ScheduleContractException, true); }
                same($fault->releaseCalls, 0);
                same($pub->publishOne(), PublishResult::Idle); same($store->pendingCount, 1);
            }
            throws(\InvalidArgumentException::class, static fn () => new FixedPublicationRetryPolicy(-1));
            throws(\InvalidArgumentException::class, static fn () => new FixedPublicationRetryPolicy(604801));
        },
        'failed settlement preserves both causes without alternate settlement' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('settle', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $fault = new PublicationFaultStore($store);
            $target = new Collector(); $error = new \RuntimeException('dispatch'); $target->error = $error;
            $secondary = new \RuntimeException('release unknown'); $fault->releaseError = $secondary;
            $pub = new OutboxPublisher($fault, $target, 5, new FixedPublicationRetryPolicy(0));
            $e = throws(PublicationRecoveryException::class, static fn () => $pub->publishOne());
            same($e->dispatchFailure, $error); same($e->recoveryFailure, $secondary);
            same($fault->releaseCalls, 1); same($store->pendingCount, 1);
            same($pub->publishOne(), PublishResult::Idle);
        },
        'claim and acknowledgement failures are never classified as dispatch failures' => static function (): void {
            [, $store, $scheduler] = setup(10);
            $scheduler->register(task('infra', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $fault = new PublicationFaultStore($store); $target = new Collector();
            $policy = new class implements PublicationRetryPolicyInterface {
                public int $calls = 0;
                public function delayAfterFailure(Occurrence $occurrence, int $attempt, Throwable $failure): ?int { ++$this->calls; return 0; }
            };
            $pub = new OutboxPublisher($fault, $target, 5, $policy);
            $fault->claimError = $claimError = new \RuntimeException('claim unknown');
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $claimError);
            same($policy->calls, 0); same($target->items, []);
            $fault->claimError = null; $fault->acknowledgeError = $ackError = new \RuntimeException('ack unknown');
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $ackError);
            same($policy->calls, 0); same($fault->releaseCalls, 0);
            same(count($target->items), 1); same($store->pendingCount, 1);
        },
        'stale failed dispatch cannot release a newer acquisition' => static function (): void {
            [$clock, $store, $scheduler] = setup(10);
            $scheduler->register(task('race', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $error = new \RuntimeException('dispatch after lost lease');
            $target = new class($error) implements TaskDispatcherInterface {
                public function __construct(private Throwable $error) {}
                public function dispatch(Occurrence $occurrence): void { \Fiber::suspend(); throw $this->error; }
            };
            $pub = new OutboxPublisher($store, $target, 5, new FixedPublicationRetryPolicy(0));
            $fiber = new \Fiber(static fn () => $pub->publishOne()); $fiber->start();
            same($fiber->isSuspended(), true);
            $clock->time = at(15); $new = $store->claim(5);
            same($new->attempt, 2);
            same(throws(\RuntimeException::class, static fn () => $fiber->resume()), $error);
            same($store->claim(5), null); same($store->acknowledge($new), true);
        },
        'retry delay and bounded attempts compose without losing work' => static function (): void {
            [$clock, $store, $scheduler] = failureSetup(attemptLimit: 2);
            $scheduler->register(task('bounded-policy', new OnceSchedule(at(10))), at(0)); $scheduler->tick();
            $target = new Collector(); $target->error = $error = new \RuntimeException('dispatch');
            $pub = new OutboxPublisher($store, $target, 60, new FixedPublicationRetryPolicy(3));
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $error);
            $clock->time = at(13);
            same(throws(\RuntimeException::class, static fn () => $pub->publishOne()), $error);
            $clock->time = at(15); same($pub->publishOne(), PublishResult::Idle); same($store->failedCount, 0);
            $clock->time = at(16); same($pub->publishOne(), PublishResult::Idle); same($store->failedCount, 1);
            same(count($target->items), 2);
            $failure = $store->failure($target->items[0]->id);
            same($failure->attempts, 2); same($store->redrive($failure), true);
            $target->error = null;
            same($pub->publishOne(), PublishResult::Published);
            same($target->items[2]->id, $target->items[0]->id);
        },
    ];
}
