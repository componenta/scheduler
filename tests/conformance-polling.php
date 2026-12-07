<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\{Delivery, FailedOccurrence, FailedOutboxStoreInterface, MemoryStore, Occurrence, OnceSchedule, OutboxPollStatus, PollingOutboxStoreInterface, ScheduledTask};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use RuntimeException;

/** Fault adapter at the public acquisition boundary, preserving the real storage authority. */
final class PollingConformanceProbe implements PollingOutboxStoreInterface, FailedOutboxStoreInterface
{
    /** @var array<string, int> */
    private array $calls = [];
    private ?Delivery $first = null;
    private ?FailedOccurrence $pageHead = null;
    public bool $applied = false;

    public function __construct(private MemoryStore $store, private string $method, private int $ordinal, private Closure $fault) {}

    private function call(string $method, mixed ...$arguments): mixed
    {
        $ordinal = $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
        if ($method === $this->method && $ordinal === $this->ordinal) {
            $this->applied = true;
            $result = ($this->fault)($this->store, $arguments[0] ?? null, $this->first, $this->pageHead);
        } else {
            $result = $this->store->{$method}(...$arguments);
        }
        if ($result instanceof Delivery && $this->first === null) { $this->first = $result; }
        if ($method === 'failures' && isset($result[0])) { $this->pageHead = $result[0]; }
        return $result;
    }

    public function poll(int $leaseSeconds): Delivery|OutboxPollStatus { return $this->call(__FUNCTION__, $leaseSeconds); }
    public function claim(int $leaseSeconds): ?Delivery { return $this->call(__FUNCTION__, $leaseSeconds); }
    public function renew(Delivery $delivery, int $leaseSeconds): ?Delivery { return $this->call(__FUNCTION__, $delivery, $leaseSeconds); }
    public function acknowledge(Delivery $delivery): bool { return $this->call(__FUNCTION__, $delivery); }
    public function release(Delivery $delivery, int $delaySeconds = 0): bool { return $this->call(__FUNCTION__, $delivery, $delaySeconds); }
    public function failure(string $occurrenceId): ?FailedOccurrence { return $this->call(__FUNCTION__, $occurrenceId); }
    public function failures(?string $afterId = null, int $limit = 100): array { return $this->call(__FUNCTION__, $afterId, $limit); }
    public function redrive(FailedOccurrence $failure): bool { return $this->call(__FUNCTION__, $failure); }
    public function discard(FailedOccurrence $failure): bool { return $this->call(__FUNCTION__, $failure); }
}

/** @return array<string, \Closure(): void> */
function pollingConformanceCases(): array
{
    $live = 'store: detailed and legacy acquisition share lease and delay authority';
    $maintenance = 'store: detailed maintenance reports each bounded quarantine and legacy claim remains nullable';
    $fresh = static function (?int $budget = null, ?Closure $wrap = null): StoreFixture {
        $clock = new TestClock(at(1767225500));
        $store = new MemoryStore($clock, outboxCapacity: 2, scheduleCapacity: 2, maxDeliveryAttempts: 2, maxQuarantinesPerClaim: 1, maxPromotionsPerClaim: $budget);
        $port = $wrap === null ? $store : $wrap($store);
        return new StoreFixture($store, $port, static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; }, $port);
    };
    return array_merge(StoreConformance::pollingCases($fresh), [
        'detailed polling profile accepts bounded readiness promotion' => static function () use ($fresh): void {
            foreach ([1, 7] as $budget) {
                foreach (StoreConformance::pollingCases(static fn (): StoreFixture => $fresh($budget)) as $case) { $case(); }
            }
        },
        'detailed polling profile detects false status, hidden work and invalid acquisition responses' => static function () use ($fresh, $live, $maintenance): void {
            $idle = static fn (): OutboxPollStatus => OutboxPollStatus::Idle;
            $progress = static fn (): OutboxPollStatus => OutboxPollStatus::MaintenancePerformed;
            $first = static fn (MemoryStore $s, int $seconds, ?Delivery $delivery): Delivery => $delivery ?? throw new RuntimeException('Negative control had no acquisition.');
            $actual = static function (MemoryStore $store, int $seconds): Delivery {
                $delivery = $store->poll($seconds);
                return $delivery instanceof Delivery ? $delivery : throw new RuntimeException('Negative control had no detailed acquisition.');
            };
            $corrupt = static fn (Occurrence $run): Occurrence => new Occurrence(new ScheduledTask($run->taskId, $run->handler, 'corrupted', new OnceSchedule($run->scheduledAt)), $run->scheduledAt);
            $ghost = static fn (MemoryStore $s, mixed $arg, Delivery $d): FailedOccurrence => new FailedOccurrence($d->occurrence, 'ghost', 2, $d->leaseUntil);
            $firstPage = static function (MemoryStore $s): FailedOccurrence {
                $page = $s->failures();
                return $page[0] ?? throw new RuntimeException('Negative control had no failure.');
            };
            $lastClaim = static function (MemoryStore $s, int $seconds): Delivery {
                return $s->claim($seconds) ?? throw new RuntimeException('Negative control had no legacy acquisition.');
            };
            foreach ([
                [$live, 'poll', 1, $progress, 'Empty detailed poll was not idle.'],
                [$live, 'poll', 2, $idle, 'Invalid argument was accepted.'],
                [$live, 'poll', 3, $idle, 'Invalid argument was accepted.'],
                [$live, 'poll', 4, static function (MemoryStore $s, int $seconds): OutboxPollStatus { $s->poll($seconds); return OutboxPollStatus::Idle; }, 'Expected an available detailed acquisition.'],
                [$live, 'poll', 4, static function (MemoryStore $s, int $seconds) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil, $d->attempt + 1); }, 'Incorrect detailed acquisition.'],
                [$live, 'poll', 4, static function (MemoryStore $s, int $seconds) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt); }, 'Incorrect detailed acquisition.'],
                [$live, 'poll', 4, static function (MemoryStore $s, int $seconds) use ($actual, $corrupt): Delivery { $d = $actual($s, $seconds); return new Delivery($corrupt($d->occurrence), $d->token, $d->leaseUntil, $d->attempt); }, 'Incorrect detailed acquisition.'],
                [$live, 'claim', 1, $first, 'Legacy claim bypassed a detailed lease.'],
                [$live, 'poll', 5, $progress, 'Live detailed lease did not yield idle.'],
                [$live, 'poll', 6, $first, 'Detailed poll bypassed release delay.'],
                [$live, 'release', 1, static fn () => false, 'Detailed acquisition could not release.'],
                [$live, 'claim', 2, static function (MemoryStore $s, int $seconds) use ($lastClaim): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil, 1); }, 'Legacy reacquisition changed detailed lease identity.'],
                [$live, 'claim', 2, static function (MemoryStore $s, int $seconds, Delivery $first) use ($lastClaim): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($d->occurrence, $first->token, $d->leaseUntil, $d->attempt); }, 'Legacy reacquisition changed detailed lease identity.'],
                [$live, 'claim', 2, static function (MemoryStore $s, int $seconds) use ($lastClaim): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt); }, 'Legacy reacquisition changed detailed lease identity.'],
                [$live, 'claim', 2, static function (MemoryStore $s, int $seconds) use ($lastClaim, $corrupt): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($corrupt($d->occurrence), $d->token, $d->leaseUntil, $d->attempt); }, 'Legacy reacquisition changed detailed lease identity.'],
                [$live, 'poll', 7, $first, 'Final live lease was acquired or quarantined early.'],
                [$live, 'failure', 1, $ghost, 'Final live lease was acquired or quarantined early.'],
                [$live, 'acknowledge', 2, static fn () => false, 'Final legacy acquisition could not acknowledge.'],
                [$live, 'failure', 2, $ghost, 'Acknowledged detailed work reappeared.'],
                [$live, 'poll', 8, $progress, 'Acknowledged detailed work reappeared.'],
                [$maintenance, 'poll', 4, static function (MemoryStore $s, int $seconds, Delivery $first) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $first->token, $d->leaseUntil, $d->attempt); }, 'Detailed acquisition reused a token.'],
                [$maintenance, 'poll', 2, $first, 'Detailed acquisition lost or duplicated work.'],
                [$maintenance, 'poll', 4, static function (MemoryStore $s, int $seconds) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil, 1); }, 'Detailed acquisition lost or duplicated work.'],
                [$maintenance, 'poll', 4, static function (MemoryStore $s, int $seconds) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt); }, 'Detailed acquisition lost or duplicated work.'],
                [$maintenance, 'poll', 4, static function (MemoryStore $s, int $seconds) use ($actual, $corrupt): Delivery { $d = $actual($s, $seconds); return new Delivery($corrupt($d->occurrence), $d->token, $d->leaseUntil, $d->attempt); }, 'Detailed acquisition lost or duplicated work.'],
                [$maintenance, 'poll', 3, $progress, 'Detailed poll settled a live acquisition.'],
                [$maintenance, 'failures', 1, static fn (MemoryStore $s, mixed $arg, Delivery $d): array => [$ghost($s, $arg, $d)], 'Detailed poll settled a live acquisition.'],
                [$maintenance, 'poll', 7, static function (MemoryStore $s, int $seconds): OutboxPollStatus { $s->poll($seconds); return OutboxPollStatus::Idle; }, 'Exhausted detailed poll did not report maintenance.'],
                [$maintenance, 'poll', 7, $progress, 'Detailed poll exceeded or missed its quarantine budget.'],
                [$maintenance, 'poll', 7, static function (MemoryStore $s, int $seconds): OutboxPollStatus { $s->poll($seconds); $s->poll($seconds); return OutboxPollStatus::MaintenancePerformed; }, 'Detailed poll exceeded or missed its quarantine budget.'],

                [$maintenance, 'failures', 3, static function (MemoryStore $s) use ($firstPage): array { $f = $firstPage($s); return [new FailedOccurrence($f->occurrence, $f->failureId, 1, $f->failedAt)]; }, 'Detailed quarantine changed occurrence metadata.'],
                [$maintenance, 'failures', 3, static function (MemoryStore $s) use ($firstPage): array { $f = $firstPage($s); return [new FailedOccurrence($f->occurrence, $f->failureId, $f->attempts, $f->failedAt->modify('+1 second'))]; }, 'Detailed quarantine changed occurrence metadata.'],
                [$maintenance, 'failures', 3, static function (MemoryStore $s) use ($firstPage, $corrupt): array { $f = $firstPage($s); return [new FailedOccurrence($corrupt($f->occurrence), $f->failureId, $f->attempts, $f->failedAt)]; }, 'Detailed quarantine changed occurrence metadata.'],
                [$maintenance, 'failures', 4, static function (MemoryStore $s) use ($firstPage): array { $f = $firstPage($s); return [$f, $f]; }, 'Detailed quarantine duplicated a record.'],
                [$maintenance, 'poll', 9, $progress, 'Completed maintenance did not become idle.'],
                [$maintenance, 'redrive', 1, static fn () => false, 'Detailed quarantine could not redrive.'],
                [$maintenance, 'claim', 1, static function (MemoryStore $s, int $seconds) use ($lastClaim): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil, 2); }, 'Legacy claim did not recover detailed quarantine.'],
                [$maintenance, 'claim', 1, static function (MemoryStore $s, int $seconds, Delivery $first) use ($lastClaim): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($d->occurrence, $first->token, $d->leaseUntil, $d->attempt); }, 'Legacy claim did not recover detailed quarantine.'],
                [$maintenance, 'claim', 1, static function (MemoryStore $s, int $seconds) use ($lastClaim): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt); }, 'Legacy claim did not recover detailed quarantine.'],
                [$maintenance, 'claim', 1, static function (MemoryStore $s, int $seconds) use ($lastClaim, $corrupt): Delivery { $d = $lastClaim($s, $seconds); return new Delivery($corrupt($d->occurrence), $d->token, $d->leaseUntil, $d->attempt); }, 'Legacy claim did not recover detailed quarantine.'],
                [$maintenance, 'release', 1, static fn () => false, 'Redriven legacy acquisition could not release.'],
                [$maintenance, 'poll', 10, static function (MemoryStore $s, int $seconds) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil, 1); }, 'Redriven detailed acquisition changed identity.'],
                [$maintenance, 'poll', 10, static function (MemoryStore $s, int $seconds, Delivery $first) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $first->token, $d->leaseUntil, $d->attempt); }, 'Redriven detailed acquisition changed identity.'],
                [$maintenance, 'poll', 10, static function (MemoryStore $s, int $seconds) use ($actual): Delivery { $d = $actual($s, $seconds); return new Delivery($d->occurrence, $d->token, $d->leaseUntil->modify('+1 second'), $d->attempt); }, 'Redriven detailed acquisition changed identity.'],
                [$maintenance, 'poll', 10, static function (MemoryStore $s, int $seconds) use ($actual, $corrupt): Delivery { $d = $actual($s, $seconds); return new Delivery($corrupt($d->occurrence), $d->token, $d->leaseUntil, $d->attempt); }, 'Redriven detailed acquisition changed identity.'],
                [$maintenance, 'release', 2, static fn () => false, 'Redriven final acquisition could not release.'],
                [$maintenance, 'claim', 2, static fn () => null, 'Legacy claim did not perform maintenance.'],
                [$maintenance, 'claim', 2, $first, 'Legacy claim returned an exhausted occurrence.'],
                [$maintenance, 'failure', 1, static fn (MemoryStore $s, string $id, Delivery $first, FailedOccurrence $old): FailedOccurrence => $old, 'Legacy maintenance changed failure identity.'],
                [$maintenance, 'failure', 1, static function (MemoryStore $s, string $id): FailedOccurrence { $f = $s->failure($id) ?? throw new RuntimeException('Negative control had no failure.'); return new FailedOccurrence($f->occurrence, $f->failureId, 1, $f->failedAt); }, 'Legacy maintenance changed failure identity.'],
                [$maintenance, 'failure', 1, static function (MemoryStore $s, string $id): FailedOccurrence { $f = $s->failure($id) ?? throw new RuntimeException('Negative control had no failure.'); return new FailedOccurrence($f->occurrence, $f->failureId, $f->attempts, $f->failedAt->modify('+1 second')); }, 'Legacy maintenance changed failure identity.'],
                [$maintenance, 'failure', 1, static function (MemoryStore $s, string $id) use ($corrupt): FailedOccurrence { $f = $s->failure($id) ?? throw new RuntimeException('Negative control had no failure.'); return new FailedOccurrence($corrupt($f->occurrence), $f->failureId, $f->attempts, $f->failedAt); }, 'Legacy maintenance changed failure identity.'],
                [$maintenance, 'poll', 11, $progress, 'Legacy maintenance left eligible work.'],
            ] as [$scenario, $method, $ordinal, $fault, $diagnostic]) {
                $probe = null;
                $fixture = $fresh(null, static function (MemoryStore $store) use ($method, $ordinal, $fault, &$probe): PollingConformanceProbe {
                    return $probe = new PollingConformanceProbe($store, $method, $ordinal, $fault);
                });
                $case = StoreConformance::pollingCases(static fn (): StoreFixture => $fixture)[$scenario];
                same(throws(RuntimeException::class, $case)->getMessage(), $diagnostic);
                same($probe?->applied, true);
            }
        },
    ]);
}
