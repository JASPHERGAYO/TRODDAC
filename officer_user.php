<?php
declare(strict_types=1);

// Legacy short name: enforce officer role before forwarding to officer_users.php.
require __DIR__ . '/config/auth.php';
requireRole(['officer']);
redirect('officer_users.php');
