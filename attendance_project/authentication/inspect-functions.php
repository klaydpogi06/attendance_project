<?php

header('Content-Type: text/plain; charset=UTF-8');

$target = __DIR__ . '/../includes/functions.php';

clearstatcache(true, $target);

echo "=== LIVE FILE INSPECTION ===\n\n";

echo "File path: " . realpath($target) . "\n";

if (!is_file($target)) {
    exit("ERROR: functions.php does not exist.");
}

$source = file_get_contents($target);

if ($source === false) {
    exit("ERROR: Cannot read functions.php.");
}

echo "File size: " . filesize($target) . " bytes\n";
echo "Last modified: " . date('Y-m-d H:i:s', filemtime($target)) . "\n";

echo "\nFirst 12 bytes (HEX):\n";
echo bin2hex(substr($source, 0, 12)) . "\n";

echo "\nFirst 8 lines of the actual server file:\n";

$lines = preg_split('/\r\n|\r|\n/', $source);

for ($i = 0; $i < min(8, count($lines)); $i++) {
    echo ($i + 1) . ": " . $lines[$i] . "\n";
}

echo "\nOccurrences of strict_types declaration: ";
echo substr_count($source, 'declare(strict_types') . "\n";

// Attempt to invalidate an existing PHP OPcache entry.
echo "\nOPcache status: ";

if (function_exists('opcache_invalidate')) {
    var_export(opcache_invalidate($target, true));
    echo "\n";
} else {
    echo "OPcache invalidation is unavailable.\n";
}

echo "\n=== INSPECTION COMPLETE ===";