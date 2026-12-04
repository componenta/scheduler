<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Benchmarks;

use Componenta\Scheduler\{Delivery, MemoryStore, OnceSchedule, ScheduledTask, ScheduleState, Scheduler};
use DateTimeImmutable;
use PhpBench\Attributes as Bench;
use Psr\Clock\ClockInterface;
use RuntimeException;

#[Bench\ParamProviders('provideSizes')]
#[Bench\Iterations(5)]
final class MemoryStoreBench
{
    private MemoryStore $store;
    private DateTimeImmutable $at;
    private DateTimeImmutable $before;
    private string $sparseId;

    /** @return array<string, array{count: int}> */
    public function provideSizes(): array
    {
        return ['1k' => ['count' => 1000], '10k' => ['count' => 10000]];
    }

    /** @param array{count: int} $params */
    public function setUpDue(array $params): void
    {
        $this->prepare($params['count'], 'due');
    }

    /** @param array{count: int} $params */
    public function setUpBusy(array $params): void
    {
        $this->prepare($params['count'], 'busy');
    }

    /** @param array{count: int} $params */
    public function setUpSparse(array $params): void
    {
        $this->prepare($params['count'], 'sparse');
    }

    /** @param array{count: int} $params */
    public function setUpDrain(array $params): void
    {
        $this->prepare($params['count'], 'drain');
    }

    /** @param array{count: int} $params */
    public function setUpExpiry(array $params): void
    {
        $this->prepare($params['count'], 'expiry');
    }

    private function prepare(int $count, string $profile): void
    {
        $this->at = new DateTimeImmutable('@1000');
        $this->before = new DateTimeImmutable('@999');
        $clock = new class implements ClockInterface {
            public int $second = 1000;
            public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->second); }
        };
        $this->store = new MemoryStore($clock, outboxCapacity: $count, scheduleCapacity: $count);
        for ($i = $count - 1; $i >= 0; --$i) {
            $task = new ScheduledTask((string) $i, 'bench', '', new OnceSchedule($this->at));
            if (!$this->store->register(new ScheduleState($task, 0, $this->at))) {
                throw new RuntimeException('Unexpected registration conflict.');
            }
        }
        if ($profile === 'due') {
            return;
        }
        $scheduler = new Scheduler($this->store, $clock);
        $staged = 0;
        while ($staged < $count) {
            $report = $scheduler->tick(1000, 1);
            if ($report->staged === 0) {
                throw new RuntimeException('Staging did not advance.');
            }
            $staged += $report->staged;
        }
        if ($this->store->pendingCount !== $count) {
            throw new RuntimeException('Wrong pending count.');
        }
        if ($profile === 'drain') {
            return;
        }
        $last = null;
        for ($i = 0; $i < $count; ++$i) {
            $last = $this->requireClaim();
        }
        if ($profile === 'sparse') {
            if ($last === null || !$this->store->release($last)) {
                throw new RuntimeException('Could not release sparse fixture.');
            }
            $this->sparseId = $last->occurrence->id;
        }
        if ($profile === 'expiry') {
            $clock->second = 1060;
        }
    }

    #[Bench\BeforeMethods('setUpDue')]
    #[Bench\Revs(1000)]
    public function benchEmptyDue(array $params): void
    {
        if ($this->store->due($this->before, 100) !== []) {
            throw new RuntimeException('Unexpected due schedule.');
        }
    }

    #[Bench\BeforeMethods('setUpDue')]
    #[Bench\Revs(1000)]
    public function benchFirstDue(array $params): void
    {
        $due = $this->store->due($this->at, 1);
        if (count($due) !== 1 || $due[0]->task->id !== '0') {
            throw new RuntimeException('Wrong first due schedule.');
        }
    }

    #[Bench\BeforeMethods('setUpDue')]
    #[Bench\Revs(100)]
    public function benchTenDue(array $params): void
    {
        if (count($this->store->due($this->at, 10)) !== 10) {
            throw new RuntimeException('Wrong due page.');
        }
    }

    #[Bench\BeforeMethods('setUpDue')]
    #[Bench\Revs(10)]
    public function benchLargeDue(array $params): void
    {
        if (count($this->store->due($this->at, 1000)) !== 1000) {
            throw new RuntimeException('Wrong large due page.');
        }
    }

    #[Bench\BeforeMethods('setUpBusy')]
    #[Bench\Revs(1000)]
    public function benchBusyPoll(array $params): void
    {
        if ($this->store->claim(60) !== null) {
            throw new RuntimeException('Busy item was reclaimed.');
        }
    }

    #[Bench\BeforeMethods('setUpSparse')]
    #[Bench\Revs(1000)]
    public function benchSparseClaimRelease(array $params): void
    {
        $d = $this->requireClaim();
        if ($d->occurrence->id !== $this->sparseId || !$this->store->release($d)) {
            throw new RuntimeException('Wrong sparse acquisition.');
        }
    }

    // Destructive subjects must have one revolution per fresh fixture. Do not
    // override their revs to >1 or enable warmup without rebuilding the fixture.
    #[Bench\BeforeMethods('setUpDrain')]
    #[Bench\Revs(1)]
    public function benchDrain(array $params): void
    {
        $this->drain($params['count']);
    }

    #[Bench\BeforeMethods('setUpExpiry')]
    #[Bench\Revs(1)]
    public function benchExpiredDrain(array $params): void
    {
        $this->drain($params['count']);
    }

    private function requireClaim(): Delivery
    {
        return $this->store->claim(60) ?? throw new RuntimeException('Expected an available occurrence.');
    }

    private function drain(int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            if (!$this->store->acknowledge($this->requireClaim())) {
                throw new RuntimeException('Drain acknowledgement failed.');
            }
        }
        if ($this->store->pendingCount !== 0) {
            throw new RuntimeException('Incomplete drain.');
        }
    }
}
