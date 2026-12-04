<?php

declare(strict_types=1);

// Development-only gate over PHPUnit's Clover statement metrics. Do not round
// the comparison or silently treat an empty/malformed report as full coverage.
if ($argc !== 3 || !preg_match('/\A(?:[0-9]|[1-9][0-9]|100)\z/', $argv[2])) {
    fwrite(STDERR, "Usage: php scripts/check-coverage.php <clover.xml> <minimum-percent 0..100>\n");
    exit(2);
}
$minimum = (int) $argv[2];
if (!class_exists(DOMDocument::class) || !is_file($argv[1]) || !is_readable($argv[1])) {
    fwrite(STDERR, "Coverage report or DOM extension is unavailable.\n");
    exit(2);
}

libxml_use_internal_errors(true);
$document = new DOMDocument();
if (!$document->load($argv[1], LIBXML_NONET) || $document->doctype !== null) {
    fwrite(STDERR, "Malformed or unsupported Clover report.\n");
    exit(2);
}
$xpath = new DOMXPath($document);
$metrics = $xpath->query('/coverage/project/metrics');
if ($metrics === false || $metrics->length !== 1 || !($metrics->item(0) instanceof DOMElement)) {
    fwrite(STDERR, "Clover project metrics are missing or ambiguous.\n");
    exit(2);
}
$metric = $metrics->item(0);
$statements = filter_var($metric->getAttribute('statements'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 100)]]);
$covered = filter_var($metric->getAttribute('coveredstatements'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($statements === false || $covered === false || $covered > $statements) {
    fwrite(STDERR, "Invalid Clover statement counts.\n");
    exit(2);
}

printf("Executable-line coverage: %d/%d (%.4f%%); minimum %d%%\n", $covered, $statements, 100 * $covered / $statements, $minimum);
$files = $xpath->query('/coverage/project//file');
if ($files !== false) {
    foreach ($files as $file) {
        if (!$file instanceof DOMElement) {
            continue;
        }
        $uncovered = $xpath->query('./line[@type="stmt" and @count="0"]', $file);
        if ($uncovered === false || $uncovered->length === 0) {
            continue;
        }
        $lines = [];
        foreach ($uncovered as $line) {
            if ($line instanceof DOMElement) {
                $lines[] = $line->getAttribute('num');
            }
        }
        printf("Uncovered %s: %s\n", $file->getAttribute('name'), implode(', ', $lines));
    }
}
if ($covered * 100 < $statements * $minimum) {
    fwrite(STDERR, "Coverage is below the required threshold.\n");
    exit(1);
}
