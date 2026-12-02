<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');
redirect(app_url('/admin/college_year_levels.php'));
