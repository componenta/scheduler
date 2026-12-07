<?php

declare(strict_types=1);

// Compare stable failure-page scans, including a separate cold first page.
// Usage: php benchmarks/FailurePages.php COUNT [PAGE_SIZE] [TRIALS] [SOURCE_ROOT]
$count = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$pageSize = filter_var($argv[2] ?? '100', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
$trials = filter_var($argv[3] ?? '3', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
if ($count === false || $pageSize === false || $trials === false) {
    fwrite(STDERR, "Usage: php benchmarks/FailurePages.php COUNT [PAGE_SIZE] [TRIALS] [SOURCE_ROOT]\n");
    exit(2);
}
require ($argv[4] ?? dirname(__DIR__)) . '/tests/bootstrap.php';

use Componenta\Scheduler\{IntervalSchedule, MemoryStore, MissedRunPolicy, Planner, PlanningLimits, ScheduledTask, Scheduler};
use Psr\Clock\ClockInterface;

$clock = new class($count - 1) implements ClockInterface {
    public function __construct(private int $second) {}
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->second); }
};
$limits = PlanningLimits::unlimited();
$store = new MemoryStore($clock, outboxCapacity: null, maxDeliveryAttempts: 1, planningLimits: $limits);
$scheduler = new Scheduler($store, $clock, new Planner($limits));
$epoch = new DateTimeImmutable('@0');
if (!$scheduler->register(new ScheduledTask('backlog', 'benchmark', '', new IntervalSchedule($epoch, 1), MissedRunPolicy::CatchUp), $epoch) ||
    $scheduler->tick(1, $count)->staged !== $count) {
    throw new RuntimeException('Incomplete staging.');
}
for ($i = 0; $i < $count; ++$i) {
    $delivery = $store->claim(60);
    if ($delivery === null || !$store->release($delivery)) {
        throw new RuntimeException('Incomplete acquisition/release.');
    }
}
if ($store->claim(60) !== null || $store->pendingCount !== 0 || $store->failedCount !== $count) {
    throw new RuntimeException('Incomplete quarantine.');
}
$heapBefore = memory_get_usage(false);
$start = hrtime(true);
$first = $store->failures(limit: $pageSize);
$cold = hrtime(true) - $start;
if (count($first) !== min($pageSize, $count)) { throw new RuntimeException('Wrong first page count.'); }
$heapRetained = memory_get_usage(false) - $heapBefore;
$times = [];
$digest = null;
for ($trial = 0; $trial < $trials; ++$trial) {
    $after = null;
    $seen = 0;
    $hash = hash_init('sha256');
    $start = hrtime(true);
    while (($page = $store->failures($after, $pageSize)) !== []) {
        foreach ($page as $failure) {
            $id = $failure->occurrence->id;
            if ($after !== null && strcmp($id, $after) <= 0) { throw new RuntimeException('Wrong page order.'); }
            $after = $id;
            hash_update($hash, $id);
            ++$seen;
        }
        if ($seen > $count) { throw new RuntimeException('Invented failures.'); }
    }
    $times[] = hrtime(true) - $start;
    $current = hash_final($hash);
    if ($seen !== $count || ($digest !== null && $digest !== $current)) { throw new RuntimeException('Wrong scan result.'); }
    $digest = $current;
}
sort($times, SORT_NUMERIC);
printf("%s\n", json_encode([
    'php' => PHP_VERSION, 'count' => $count, 'page_size' => $pageSize, 'trials' => $trials,
    'cold_first_page_ns' => $cold, 'scan_ns' => $times,
    'median_scan_ns' => $times[intdiv(count($times), 2)], 'retained_first_page_bytes' => $heapRetained,
    'ordered_ids_sha256' => $digest,
], JSON_THROW_ON_ERROR));
