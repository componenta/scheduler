<?php

declare(strict_types=1);

namespace Componenta\Scheduler\Benchmarks;

use Componenta\Scheduler\{BoundedSchedule, CompositeSchedule, CronSchedule, ExcludedSchedule, ExclusionWindow, IntervalSchedule, MissedRunPolicy, Planner, ScheduleState, ScheduledTask};
use DateTimeImmutable;
use DateTimeZone;
use PhpBench\Attributes as Bench;
use RuntimeException;

#[Bench\BeforeMethods('setUp')]
#[Bench\Iterations(5)]
#[Bench\Revs(1000)]
final class ScheduleBench
{
    private IntervalSchedule $interval;
    private CompositeSchedule $flatUnion;
    private CompositeSchedule $sharedUnion;
    private CompositeSchedule $mixedUnion;
    private CronSchedule $dense;
    private CronSchedule $sparse;
    private CronSchedule $fold;
    private ExcludedSchedule $excluded;
    private Planner $planner;
    private ScheduleState $catchUp;
    private ScheduleState $latest;
    private DateTimeImmutable $epoch;
    private DateTimeImmutable $query;
    private DateTimeImmutable $foldQuery;

    public function setUp(): void
    {
        $this->epoch = new DateTimeImmutable('@0');
        $this->query = new DateTimeImmutable('2026-10-25T01:00:00Z');
        $this->foldQuery = $this->query;
        $this->interval = new IntervalSchedule($this->epoch, 1);
        $this->flatUnion = new CompositeSchedule($this->interval, new IntervalSchedule($this->epoch, 2));
        $shared = new CompositeSchedule($this->interval, $this->interval);
        for ($i = 1; $i < 18; ++$i) {
            $shared = new CompositeSchedule($shared, $shared);
        }
        $this->sharedUnion = $shared;
        $mixed = new CompositeSchedule(new BoundedSchedule($this->interval), new ExcludedSchedule($this->interval));
        for ($i = 1; $i < 12; ++$i) {
            $mixed = new CompositeSchedule(new BoundedSchedule($mixed), new ExcludedSchedule($mixed));
        }
        $this->mixedUnion = $mixed;
        $this->dense = new CronSchedule('* * * * *', new DateTimeZone('UTC'));
        $this->sparse = new CronSchedule('0 12 29 FEB *');
        $this->fold = CronSchedule::daily(2, 30, new DateTimeZone('Europe/Stockholm'));
        $this->excluded = new ExcludedSchedule($this->interval, new ExclusionWindow($this->query, $this->query->setTimestamp($this->query->getTimestamp() + 1_000_000_000)));
        $this->planner = new Planner();
        $this->catchUp = new ScheduleState(new ScheduledTask('catch-up', 'bench', '', $this->interval, MissedRunPolicy::CatchUp), 0, $this->epoch);
        $this->latest = new ScheduleState(new ScheduledTask('latest', 'bench', '', $this->interval, MissedRunPolicy::Latest), 0, $this->epoch);
    }

    public function benchIntervalPair(): void
    {
        if ($this->interval->nextRunAfter($this->query) === null || $this->interval->previousRunAtOrBefore($this->query) === null) {
            throw new RuntimeException('Unexpected exhausted interval.');
        }
    }

    public function benchFlatUnionPair(): void
    {
        if ($this->flatUnion->nextRunAfter($this->query)?->getTimestamp() !== $this->query->getTimestamp() + 1 ||
            $this->flatUnion->previousRunAtOrBefore($this->query) != $this->query) {
            throw new RuntimeException('Incorrect flat union result.');
        }
    }

    public function benchSharedUnionPair(): void
    {
        if ($this->sharedUnion->nextRunAfter($this->query)?->getTimestamp() !== $this->query->getTimestamp() + 1 ||
            $this->sharedUnion->previousRunAtOrBefore($this->query) != $this->query) {
            throw new RuntimeException('Incorrect shared union result.');
        }
    }

    public function benchMixedUnionPair(): void
    {
        if ($this->mixedUnion->nextRunAfter($this->query)?->getTimestamp() !== $this->query->getTimestamp() + 1 ||
            $this->mixedUnion->previousRunAtOrBefore($this->query) != $this->query) {
            throw new RuntimeException('Incorrect mixed union result.');
        }
    }

    public function benchDenseCronPair(): void
    {
        if ($this->dense->nextRunAfter($this->query) === null || $this->dense->previousRunAtOrBefore($this->query) === null) {
            throw new RuntimeException('Unexpected exhausted dense cron.');
        }
    }

    #[Bench\Revs(50)]
    public function benchSparseCronPair(): void
    {
        if ($this->sparse->nextRunAfter($this->query)?->format('Y-m-d') !== '2028-02-29' || $this->sparse->previousRunAtOrBefore($this->query)?->format('Y-m-d') !== '2024-02-29') {
            throw new RuntimeException('Incorrect sparse calendar result.');
        }
    }

    public function benchFoldPair(): void
    {
        if ($this->fold->nextRunAfter($this->foldQuery)?->format('H:i') !== '01:30' || $this->fold->previousRunAtOrBefore($this->foldQuery)?->format('H:i') !== '00:30') {
            throw new RuntimeException('Incorrect repeated-time result.');
        }
    }

    public function benchExcludedJump(): void
    {
        if ($this->excluded->nextRunAfter($this->query)?->getTimestamp() !== $this->query->getTimestamp() + 1_000_000_001) {
            throw new RuntimeException('Incorrect exclusion jump.');
        }
    }

    #[Bench\Revs(50)]
    public function benchCatchUpBatch(): void
    {
        if (count($this->planner->plan($this->catchUp, $this->query, 100)->runTimes) !== 100) {
            throw new RuntimeException('Incorrect catch-up batch.');
        }
    }

    public function benchLatestBacklog(): void
    {
        $plan = $this->planner->plan($this->latest, $this->query, 100);
        if (count($plan->runTimes) !== 1 || $plan->runTimes[0] != $this->query) {
            throw new RuntimeException('Incorrect coalesced backlog.');
        }
    }
}
