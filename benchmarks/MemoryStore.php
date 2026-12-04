<?php

declare(strict_types=1);

// Standalone reproducible benchmark; run each profile in a fresh process.
// Usage: php benchmarks/MemoryStore.php PROFILE COUNT [SOURCE_ROOT]
$profile = $argv[1] ?? '';
$count = filter_var($argv[2] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
$root = $argv[3] ?? dirname(__DIR__);
if ($count === false || !in_array($profile, ['due-empty', 'due-sparse', 'due-first', 'due-batch', 'register', 'busy-poll', 'sparse-claim', 'drain', 'expire-drain'], true)) {
    fwrite(STDERR, "Usage: php benchmarks/MemoryStore.php PROFILE COUNT [SOURCE_ROOT]\n");
    exit(2);
}
require $root . '/tests/bootstrap.php';

use Componenta\Scheduler\{MemoryStore, OnceSchedule, ScheduledTask, ScheduleState, Scheduler};
use Psr\Clock\ClockInterface;

$clock = new class implements ClockInterface {
    public int $second = 1000;
    public function now(): DateTimeImmutable { return new DateTimeImmutable('@' . $this->second); }
};
$store = new MemoryStore($clock, outboxCapacity: $count, scheduleCapacity: $count);
$at = new DateTimeImmutable('@1000');
$future = new DateTimeImmutable('@2000');
$past = new DateTimeImmutable('@999');
$baseline = memory_get_usage(false);
$insert = static function () use ($store, $profile, $count, $at, $future, $past): void {
    for ($i = $count - 1; $i >= 0; --$i) {
        $time = match ($profile) {
            'due-empty' => $future,
            'due-sparse' => $i % 1000 === 0 ? $past : $future,
            default => $at,
        };
        $task = new ScheduledTask((string) $i, 'benchmark', '', new OnceSchedule($time));
        if (!$store->register(new ScheduleState($task, 0, $time))) {
            throw new RuntimeException('Unexpected registration conflict.');
        }
    }
};
$iterations = match ($profile) {
    'due-empty', 'due-sparse', 'due-first', 'busy-poll', 'sparse-claim' => 300,
    'due-batch' => 30,
    default => 1,
};
if ($profile !== 'register') { $insert(); }
if (in_array($profile, ['busy-poll', 'sparse-claim', 'drain', 'expire-drain'], true)) {
    $scheduler = new Scheduler($store, $clock);
    do { $report = $scheduler->tick(1000, 1); } while ($report->examined !== 0);
    if ($store->pendingCount !== $count) { throw new RuntimeException('Incomplete staging.'); }
    if (in_array($profile, ['busy-poll', 'sparse-claim', 'expire-drain'], true)) {
        $last = null;
        for ($i = 0; $i < $count; ++$i) {
            $last = $store->claim(60);
            if ($last === null) { throw new RuntimeException('Incomplete claiming.'); }
        }
        if ($profile === 'sparse-claim' && ($last === null || !$store->release($last))) { throw new RuntimeException('Cannot release last item.'); }
        if ($profile === 'expire-drain') { $clock->second = 1060; }
    }
}
$heapBefore = memory_get_usage(false) - $baseline;
$start = hrtime(true);
for ($i = 0; $i < $iterations; ++$i) {
    switch ($profile) {
        case 'register': $insert(); break;
        case 'due-empty':
        case 'due-sparse':
        case 'due-first':
        case 'due-batch':
            $limit = match ($profile) { 'due-first' => 1, 'due-batch' => 1000, default => 100 };
            $due = $store->due($at, $limit);
            $expected = match ($profile) { 'due-empty' => 0, 'due-sparse' => min($limit, intdiv($count - 1, 1000) + 1), default => min($limit, $count) };
            if (count($due) !== $expected) { throw new RuntimeException('Wrong due count.'); }
            break;
        case 'busy-poll':
            if ($store->claim(60) !== null) { throw new RuntimeException('Busy item was reclaimed.'); }
            break;
        case 'sparse-claim':
            $delivery = $store->claim(60);
            if ($delivery === null || $last === null || $delivery->occurrence !== $last->occurrence || !$store->release($delivery)) {
                throw new RuntimeException('Incorrect sparse acquisition.');
            }
            break;
        case 'expire-drain':
        case 'drain':
            for ($n = 0; $n < $count; ++$n) {
                $delivery = $store->claim(60);
                if ($delivery === null || !$store->acknowledge($delivery)) { throw new RuntimeException('Wrong drain result.'); }
            }
            if ($store->pendingCount !== 0) { throw new RuntimeException('Incomplete drain.'); }
            break;
    }
}
$elapsed = hrtime(true) - $start;
$heapAfter = memory_get_usage(false) - $baseline;
printf("%s\n", json_encode([
    'php' => PHP_VERSION, 'profile' => $profile, 'count' => $count, 'iterations' => $iterations,
    'ns_per_iteration' => (int) round($elapsed / $iterations), 'heap_before_bytes' => $heapBefore,
    'heap_after_bytes' => $heapAfter, 'peak_bytes' => memory_get_peak_usage(false),
], JSON_THROW_ON_ERROR));
