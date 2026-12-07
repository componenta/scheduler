<?php

declare(strict_types=1);

// Usage: php benchmarks/PromotionSetup.php COUNT PROMOTIONS|unlimited [SOURCE_ROOT]
$count = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$arg = $argv[2] ?? 'unlimited';
$budget = $arg === 'unlimited' ? null : filter_var($arg, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($count === false || $budget === false) {
    fwrite(STDERR, "Usage: php benchmarks/PromotionSetup.php COUNT PROMOTIONS|unlimited [SOURCE_ROOT]\n");
    exit(2);
}
require ($argv[3] ?? dirname(__DIR__)) . '/tests/bootstrap.php';

use Componenta\Scheduler\{IntervalSchedule, MemoryStore, MissedRunPolicy, Planner, PlanningLimits, ScheduledTask, Scheduler};
use Psr\Clock\ClockInterface;

$clock = new class($count - 1) implements ClockInterface {
    public function __construct(private int $second) {}
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->second); }
};
$limits = PlanningLimits::unlimited();
$store = new MemoryStore($clock, outboxCapacity: null, planningLimits: $limits, maxPromotionsPerClaim: $budget);
$scheduler = new Scheduler($store, $clock, new Planner($limits));
$epoch = new DateTimeImmutable('@0');
if (!$scheduler->register(new ScheduledTask('backlog', 'benchmark', '', new IntervalSchedule($epoch, 1), MissedRunPolicy::CatchUp), $epoch) ||
    $scheduler->tick(1, $count)->staged !== $count) {
    throw new RuntimeException('Incomplete staging.');
}
$before = memory_get_usage(false);
$start = hrtime(true);
for ($i = 0; $i < $count; ++$i) {
    $delivery = $store->claim(60);
    if ($delivery === null || $delivery->occurrence->scheduledAt->getTimestamp() !== $i) {
        throw new RuntimeException('Incorrect acquisition order.');
    }
}
$acquire = hrtime(true) - $start;
unset($delivery);
$heap = memory_get_usage(false);
$start = hrtime(true);
for ($i = 0; $i < 5000; ++$i) {
    if ($store->claim(60) !== null) { throw new RuntimeException('Premature redelivery.'); }
}
$busy = hrtime(true) - $start;
if ($store->pendingCount !== $count) { throw new RuntimeException('Incorrect pending count.'); }
printf("%s\n", json_encode([
    'php' => PHP_VERSION, 'count' => $count, 'budget' => $budget,
    'acquire_ns' => $acquire, 'waiting_heap_bytes' => $heap,
    'stage_heap_bytes' => $before, 'busy_ns' => $busy,
], JSON_THROW_ON_ERROR));
