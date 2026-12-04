<?php

declare(strict_types=1);

error_reporting(E_ALL);
$diagnostics = 0;
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$diagnostics): bool {
    if ((error_reporting() & $severity) === 0) { return false; }
    ++$diagnostics;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/cases.php';
require __DIR__ . '/oracles.php';
require __DIR__ . '/lifecycle.php';
require __DIR__ . '/schedules.php';
require __DIR__ . '/dst.php';
require __DIR__ . '/exclusions.php';
require __DIR__ . '/delivery.php';
require __DIR__ . '/failures.php';
require __DIR__ . '/publication.php';
require __DIR__ . '/indexes.php';
require __DIR__ . '/outbox-index.php';
require __DIR__ . '/conformance.php';
$cases = array_merge(\Componenta\Scheduler\Tests\cases(), \Componenta\Scheduler\Tests\oracleCases(), \Componenta\Scheduler\Tests\lifecycleCases(), \Componenta\Scheduler\Tests\scheduleCases(), \Componenta\Scheduler\Tests\dstCases(), \Componenta\Scheduler\Tests\exclusionCases(), \Componenta\Scheduler\Tests\deliveryCases(), \Componenta\Scheduler\Tests\failureCases(), \Componenta\Scheduler\Tests\publicationCases(), \Componenta\Scheduler\Tests\indexCases(), \Componenta\Scheduler\Tests\outboxIndexCases(), \Componenta\Scheduler\Tests\conformanceCases());
$failed = 0;
foreach ($cases as $name => $case) {
    try { $case(); echo "PASS $name\n"; } catch (Throwable $e) { ++$failed; fwrite(STDERR, "FAIL $name: {$e->getMessage()}\n"); }
}
printf("%d cases; %d failures; %d diagnostics\n", count($cases), $failed, $diagnostics);
exit($failed === 0 && $diagnostics === 0 && count($cases) > 0 ? 0 : 1);
