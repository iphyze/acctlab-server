<?php

declare(strict_types=1);
require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../includes/documentAuditJobService.php';
$actor = requireSuperAdmin();
documentAuditJobRequest($conn, 'acctlab', (int)$actor['id'], true);
