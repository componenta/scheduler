<?php

declare(strict_types=1);

// Usage: php benchmarks/QuarantineBatch.php COUNT unlimited|BATCH [released|expired] [PROMOTIONS|unlimited]
$count = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$batch = ($argv[2] ?? '') === 'unlimited' ? null : filter_var($argv[2] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$mode = $argv[3] ?? 'released';
$promotionArg = $argv[4] ?? 'unlimited';
$promotions = $promotionArg === 'unlimited' ? null : filter_var($promotionArg, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($count === false || $batch === false || $promotions === false || !in_array($mode, ['released', 'expired'], true)) {
    fwrite(STDERR, "Usage: php benchmarks/QuarantineBatch.php COUNT unlimited|BATCH [released|expired] [PROMOTIONS|unlimited]\n");
    exit(2);
}
require dirname(__DIR__) . '/tests/bootstrap.php';

use Componenta\Scheduler\{IntervalSchedule, MemoryStore, MissedRunPolicy, Planner, PlanningLimits, ScheduledTask, Scheduler};
use Psr\Clock\ClockInterface;

$clock = new class($count - 1) implements ClockInterface {
    public function __construct(public int $second) {}
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->second); }
};
$limits = PlanningLimits::unlimited();
$store = new MemoryStore($clock, outboxCapacity: null, maxDeliveryAttempts: 1, planningLimits: $limits, maxQuarantinesPerClaim: $batch, maxPromotionsPerClaim: $promotions);
$scheduler = new Scheduler($store, $clock, new Planner($limits));
$epoch = new DateTimeImmutable('@0');
if (!$scheduler->register(new ScheduledTask('backlog', 'benchmark', '', new IntervalSchedule($epoch, 1), MissedRunPolicy::CatchUp), $epoch) ||
    $scheduler->tick(1, $count)->staged !== $count) {
    throw new RuntimeException('Incomplete staging.');
}
$expected = [];
for ($i = 0; $i < $count; ++$i) {
    $delivery = $store->claim(60);
    if ($delivery === null || ($mode === 'released' && !$store->release($delivery))) {
        throw new RuntimeException('Incomplete acquisition/release.');
    }
    $expected[$delivery->occurrence->id] = true;
}
unset($delivery);
if ($mode === 'expired') { $clock->second += 60; }
$polls = $total = $worst = $peakExtra = $maxPrepared = $promotionOnly = 0;
// The ordered waiting index must allow useful maintenance on every nonempty poll.
$expectedPromotionOnly = 0;
while ($store->pendingCount > 0) {
    $before = $store->failedCount;
    $heapBefore = memory_get_usage(false);
    memory_reset_peak_usage();
    $start = hrtime(true);
    $result = $store->claim(60);
    $elapsed = hrtime(true) - $start;
    $extra = memory_get_peak_usage(false) - $heapBefore;
    $prepared = $store->failedCount - $before;
    if ($prepared === 0 && ++$promotionOnly > $expectedPromotionOnly) {
        throw new RuntimeException('Unexpected maintenance-only poll.');
    }
    if ($result !== null || ($batch !== null && $prepared > $batch) ||
        $store->pendingCount + $store->failedCount !== $count) {
        throw new RuntimeException('Incorrect maintenance progress or capacity accounting.');
    }
    ++$polls;
    $total += $elapsed;
    $worst = max($worst, $elapsed);
    $peakExtra = max($peakExtra, $extra);
    $maxPrepared = max($maxPrepared, $prepared);
}
foreach ($expected as $id => $_) {
    if ($store->failure($id)?->occurrence->id !== $id) { throw new RuntimeException('Missing failure.'); }
}
if ($store->failedCount !== $count || $promotionOnly !== $expectedPromotionOnly) {
    throw new RuntimeException('Incorrect final count or promotion progress.');
}
printf("%s\n", json_encode([
    'php' => PHP_VERSION, 'count' => $count, 'batch' => $batch, 'mode' => $mode,
    'promotion_batch' => $promotions, 'promotion_only_polls' => $promotionOnly,
    'polls' => $polls, 'total_ns' => $total, 'max_poll_ns' => $worst,
    'max_poll_additional_peak_bytes' => $peakExtra, 'max_quarantined_per_poll' => $maxPrepared,
], JSON_THROW_ON_ERROR));
