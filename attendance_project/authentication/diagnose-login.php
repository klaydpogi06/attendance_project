
<?php
declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

header('Content-Type: text/plain; charset=UTF-8');

$root = dirname(__DIR__);

function testInclude(string $label, string $path): void
{
    echo "\nTesting {$label}...\n";

    if (!is_file($path)) {
        echo "FAILED: File not found: {$path}\n";
        exit;
    }

    $level = ob_get_level();
    ob_start();

    try {
        require_once $path;

        $output = ob_get_clean();

        echo "SUCCESS: {$label} loaded.\n";

        if (preg_match(
            '/(Warning|Notice|Deprecated|Fatal error|Parse error):/i',
            $output
        )) {
            echo "PHP MESSAGE:\n";
            echo strip_tags($output) . "\n";
        }

    } catch (Throwable $e) {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        echo "FAILED: {$label}\n";
        echo "Error type: " . get_class($e) . "\n";
        echo "Message: " . $e->getMessage() . "\n";
        echo "File: " . $e->getFile() . "\n";
        echo "Line: " . $e->getLine() . "\n";

        exit;
    }
}

// Test dependencies in the same order as login.php.

testInclude(
    'functions.php',
    $root . '/includes/functions.php'
);

testInclude(
    'csrf.php',
    $root . '/includes/csrf.php'
);

testInclude(
    'database.php',
    $root . '/config/database.php'
);

testInclude(
    'auth.php',
    $root . '/includes/auth.php'
);

echo "\nAll login dependencies loaded successfully.\n";

$pageTitle = 'Login Diagnostic';
$flash = null;

// Test the page layout files.

testInclude(
    'header.php',
    $root . '/includes/header.php'
);

testInclude(
    'footer.php',
    $root . '/includes/footer.php'
);

echo "\nALL TESTS COMPLETED SUCCESSFULLY.\n";
