<?php
require_once __DIR__ . '/admin/includes/maintenance_helper.php';
enforceMaintenanceIfActive();

// Root login.php redirect helper
header("Location: admin/login.php", true, 302);
exit;
