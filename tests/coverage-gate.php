<?php

declare(strict_types=1);

// Runs the actual coverage gate against small independent reports. The gate's
// own failures must be distinguishable from a valid report below its target.
$path = tempnam(sys_get_temp_dir(), 'scheduler-clover-');
if ($path === false) {
    throw new RuntimeException('Cannot create a temporary Clover fixture.');
}
$gate = __DIR__ . '/../scripts/check-coverage.php';
$report = static fn (string $statements, string $covered): string =>
    '<coverage><project><metrics statements="' . $statements . '" coveredstatements="' . $covered . '"/></project></coverage>';
$cases = [
    ['exact threshold', $report('100', '95'), '95', 0],
    ['below threshold but rounds to 95.00%', $report('100000', '94999'), '95', 1],
    ['all lines', $report('12', '12'), '100', 0],
    ['zero coverage with positive denominator', $report('12', '0'), '95', 1],
    ['empty denominator', $report('0', '0'), '95', 2],
    ['negative count', $report('10', '-1'), '95', 2],
    ['count exceeds denominator', $report('10', '11'), '95', 2],
    ['non-integer count', $report('10', '9.5'), '95', 2],
    ['missing metrics', '<coverage><project/></coverage>', '95', 2],
    ['ambiguous project metrics', '<coverage><project><metrics statements="10" coveredstatements="10"/><metrics statements="10" coveredstatements="10"/></project></coverage>', '95', 2],
    ['malformed XML', '<coverage><project>', '95', 2],
    ['DTD rejected', '<!DOCTYPE coverage [<!ENTITY x "10">]><coverage><project><metrics statements="&x;" coveredstatements="10"/></project></coverage>', '95', 2],
    ['invalid threshold', $report('10', '10'), '101', 2],
];
try {
    foreach ($cases as [$name, $xml, $minimum, $expected]) {
        if (file_put_contents($path, $xml) === false) {
            throw new RuntimeException('Cannot write the fixture.');
        }
        $process = proc_open([PHP_BINARY, $gate, $path, $minimum], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run coverage gate.');
        }
        $out = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $actual = proc_close($process);
        if ($actual !== $expected) {
            throw new RuntimeException("$name: expected exit $expected, got $actual\n$out\n$error");
        }
        echo "PASS $name\n";
    }
} finally {
    unlink($path);
}
printf("%d coverage gate cases; 0 failures\n", count($cases));
