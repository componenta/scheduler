<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Tests;

use Closure;
use Componenta\Scheduler\{CommitResult, ConditionalPauseStoreInterface, MemoryStore, RegistrationStatus, ReplacementResult, RetirementResult, SchedulePlan, ScheduleState, ScheduleStoreInterface};
use Componenta\Scheduler\Testing\{StoreConformance, StoreFixture};
use DateTimeImmutable;
use RuntimeException;

/** Fault-injection adapter, retaining the underlying authoritative store. */
final readonly class ConditionalPauseProbe implements ConditionalPauseStoreInterface
{
    private ScheduleStoreInterface $port;

    public function __construct(private MemoryStore $store, private Closure $pause, ?ScheduleStoreInterface $port = null)
    {
        $this->port = $port ?? $store;
    }
    public function register(ScheduleState $initial): bool { return $this->port->register($initial); }
    public function state(string $taskId): ?ScheduleState { return $this->port->state($taskId); }
    public function status(string $taskId): RegistrationStatus { return $this->port->status($taskId); }
    public function retire(string $taskId): RetirementResult { return $this->port->retire($taskId); }
    public function replace(string $taskId, ScheduleState $initial): ReplacementResult { return $this->port->replace($taskId, $initial); }
    public function setPaused(string $taskId, bool $paused): bool { return $this->port->setPaused($taskId, $paused); }
    public function due(DateTimeImmutable $at, int $limit): array { return $this->port->due($at, $limit); }
    public function commit(SchedulePlan $plan): CommitResult { return $this->port->commit($plan); }
    public function pauseIfCurrent(ScheduleState $expected): bool { return ($this->pause)($this->store, $expected); }
}

/** @return array<string, Closure(): void> */
function conditionalPauseConformanceCases(): array
{
    $factory = static function (?Closure $fault = null): StoreFixture {
        $clock = new TestClock(at(1767225500));
        $store = new MemoryStore($clock);
        return new StoreFixture($fault === null ? $store : new ConditionalPauseProbe($store, $fault), $store,
            static function (DateTimeImmutable $time) use ($clock): void { $clock->time = $time; }, $store);
    };
    return array_merge(StoreConformance::conditionalPauseCases($factory), [
        'conditional pause conformance detects false reports and unconditional settlement' => static function () use ($factory): void {
            $case = 'store: conditional pause fences stale plans and preserves staged work';
            $faults = [
                [static fn (MemoryStore $s, ScheduleState $state): bool => false, 'Current snapshot was not paused.'],
                [static fn (MemoryStore $s, ScheduleState $state): bool => true, 'Conditional pause changed the cursor or definition.'],
                [static fn (MemoryStore $s, ScheduleState $state): bool => $s->setPaused($state->task->id, true), 'Stale snapshot was paused.'],
            ];
            foreach ($faults as [$fault, $diagnostic]) {
                $tests = StoreConformance::conditionalPauseCases(static fn (): StoreFixture => $factory($fault));
                same(throws(RuntimeException::class, $tests[$case])->getMessage(), $diagnostic);
            }
        },
        'conditional pause conformance detects acceptance of foreign snapshots' => static function () use ($factory): void {
            $fault = static fn (MemoryStore $s, ScheduleState $state): bool => $s->setPaused($state->task->id, true);
            $tests = StoreConformance::conditionalPauseCases(static fn (): StoreFixture => $factory($fault));
            same(throws(RuntimeException::class, $tests['store: conditional pause rejects foreign retired and exhausted snapshots'])->getMessage(), 'Foreign snapshot was accepted.');
        },
    ]);
}
