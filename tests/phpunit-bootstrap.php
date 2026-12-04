<?php

declare(strict_types=1);

// PHPUnit requires the real installed dependency; never load the standalone fixture here.
require __DIR__ . '/../vendor/autoload.php';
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
