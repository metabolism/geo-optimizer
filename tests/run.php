<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$testFiles = glob(__DIR__ . '/*Test.php') ?: [];
sort($testFiles);

foreach ($testFiles as $file) {
    echo basename($file) . "\n";
    require_once $file;
}

exit(TestRunner::summary());
