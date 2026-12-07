<?php

declare(strict_types=1);

use Componenta\Scheduler\{CommitResult, MemoryStore, Occurrence, OnceSchedule, Planner, RegistrationStatus, RetirementResult, ScheduleState, ScheduledTask};
use Psr\Clock\ClockInterface;

// A fresh PHP process is essential: a warmed class table cannot exercise a
// lazy autoloader. Use the same bootstrap as the standalone contract suite.
require __DIR__ . '/bootstrap.php';
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) { return false; }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$store = null;
$observations = 0;
$retirement = null;
$loader = static function (string $class) use (&$store, &$observations, &$retirement): void {
    if ($class === Occurrence::class) {
        ++$observations;
        if ($store !== null) {
            $retirement = $store->retire('a');
        }
    }
};
spl_autoload_register($loader, prepend: true);
try {
    $clock = new class implements ClockInterface {
        public function now(): DateTimeImmutable { return new DateTimeImmutable('@10'); }
    };
    $store = new MemoryStore($clock);
    $instant = $clock->now();
    if (!$store->register(new ScheduleState(new ScheduledTask('a', 'report.run', '', new OnceSchedule($instant)), 0, $instant))) {
        throw new RuntimeException('Registration failed.');
    }
    $state = $store->state('a') ?? throw new RuntimeException('Missing snapshot.');
    $result = $store->commit((new Planner())->plan($state, $instant, 1));
    if ($observations !== 1) {
        throw new RuntimeException('Cold autoload was not observed.');
    }
    // Whether the application retirement ran before or after commit, a
    // successfully retired generation must never be restored by that commit.
    if ($retirement === RetirementResult::Retired) {
        if ($store->state('a') !== null || $store->status('a') !== RegistrationStatus::Retired || $store->scheduleCount !== 0 || $store->retiredCount !== 1) {
            throw new RuntimeException('Autoload callback restored a retired generation.');
        }
        if ($store->pendingCount !== ($result === CommitResult::Committed ? 1 : 0)) {
            throw new RuntimeException('Autoload callback caused partial staging.');
        }
    } elseif ($retirement !== null || $result !== CommitResult::Committed || $store->pendingCount !== 1 || $store->scheduleCount !== 1 || $store->retiredCount !== 0) {
        throw new RuntimeException('Cold autoload changed ordinary staging.');
    }
    echo "PASS cold-store autoload atomicity\n";
} finally {
    spl_autoload_unregister($loader);
    restore_error_handler();
}
