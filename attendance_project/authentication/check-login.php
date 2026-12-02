<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

echo "<h3>CampusPulse Login Diagnostic</h3>";

$app = __DIR__ . '/../config/app.php';
$session = __DIR__ . '/../includes/session.php';
$functions = __DIR__ . '/../includes/functions.php';

echo "1. Checking app.php: ";
echo is_file($app) ? "FOUND<br>" : "MISSING<br>";

echo "2. Checking session.php: ";
echo is_file($session) ? "FOUND<br>" : "MISSING<br>";

echo "3. Checking functions.php: ";
echo is_file($functions) ? "FOUND<br>" : "MISSING<br>";

if (!is_file($app) || !is_file($functions)) {
    exit("A required file is missing. Check your folder structure.");
}

require_once $app;

echo "4. Checking SESSION_NAME: ";
echo defined('SESSION_NAME') ? "DEFINED<br>" : "MISSING<br>";

echo "5. Checking BASE_URL: ";
echo defined('BASE_URL') ? "DEFINED<br>" : "MISSING<br>";

require_once $functions;

echo "<h3>SUCCESS: Authentication dependencies loaded!</h3>";