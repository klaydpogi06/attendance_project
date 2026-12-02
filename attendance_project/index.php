<?php
/** Application entry point. */
require_once __DIR__ . '/includes/functions.php';

if (!empty($_SESSION['user_id'])) {
    require_once __DIR__ . '/includes/auth.php';
    $user = require_login();
    redirect(dashboard_url($user['role']));
}

redirect(app_url('/authentication/login.php'));
