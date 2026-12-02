
<?php

// Buffer output so PHP sessions can start before anything reaches the browser.
ob_start();

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

header('Content-Type: text/plain; charset=UTF-8');

$root = dirname(__DIR__);

echo "=== CAMPUSPULSE LOGIN DIAGNOSTIC STEP 3 ===\n";

try {
    echo "\n1. Loading functions.php...\n";
    require_once $root . '/includes/functions.php';
    echo "SUCCESS\n";

    echo "\n2. Loading csrf.php...\n";
    require_once $root . '/includes/csrf.php';
    echo "SUCCESS\n";

    echo "\n3. Loading database.php...\n";
    require_once $root . '/config/database.php';
    echo "SUCCESS\n";

    echo "\n4. Loading auth.php...\n";
    require_once $root . '/includes/auth.php';
    echo "SUCCESS\n";

    $pageTitle = 'Login Diagnostic';
    $flash = null;

    echo "\n5. Loading header.php...\n";
    require $root . '/includes/header.php';
    echo "\nHEADER LOADED SUCCESSFULLY\n";

    echo "\n6. Loading footer.php...\n";
    require $root . '/includes/footer.php';
    echo "\nFOOTER LOADED SUCCESSFULLY\n";

    echo "\nALL TESTS COMPLETED SUCCESSFULLY.\n";

} catch (Throwable $e) {
    echo "\nDIAGNOSTIC FAILED\n";
    echo "Error type: " . get_class($e) . "\n";
    echo "Message: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . "\n";
    echo "Line: " . $e->getLine() . "\n";
}

$output = ob_get_clean();

echo $output === false ? '' : $output;
