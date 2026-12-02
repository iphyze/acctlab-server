<?php

declare(strict_types=1);
require_once __DIR__ . '/../../../includes/connection.php';
require_once __DIR__ . '/../../../includes/procurementAuthMiddleware.php';
require_once __DIR__ . '/../../../includes/documentAuditJobService.php';
$actor = procurementRequireSuperAdmin($conn);
documentAuditJobRequest($conn, 'procuredesk', (int)$actor['id'], true);
