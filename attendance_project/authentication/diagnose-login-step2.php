
<?php

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

header('Content-Type: text/plain; charset=UTF-8');

echo "=== CAMPUSPULSE LOGIN DIAGNOSTIC ===\n";
echo "PHP started successfully.\n";
flush();

$files = [
    'functions.php' => __DIR__ . '/../includes/functions.php',
    'csrf.php' => __DIR__ . '/../includes/csrf.php',
    'database.php' => __DIR__ . '/../config/database.php',
    'auth.php' => __DIR__ . '/../includes/auth.php',
];

foreach ($files as $name => $path) {
    echo "\nChecking: {$name}\n";
    flush();

    if (!is_file($path)) {
        echo "ERROR: File not found: {$path}\n";
        exit;
    }

    try {
        require_once $path;
        echo "SUCCESS: {$name} loaded.\n";
        flush();

    } catch (Throwable $e) {
        echo "FAILED: {$name}\n";
        echo "Error: " . $e->getMessage() . "\n";
        echo "File: " . $e->getFile() . "\n";
        echo "Line: " . $e->getLine() . "\n";
        exit;
    }
}

echo "\n=== ALL FOUR DEPENDENCIES LOADED ===\n";
