<?php

declare(strict_types=1);
require_once __DIR__ . '/../../../includes/connection.php';
require_once __DIR__ . '/../../../includes/procurementAuthMiddleware.php';
require_once __DIR__ . '/../../../includes/documentAuditExportService.php';
$actor = procurementRequireSuperAdmin($conn);
documentAuditExportRequest($conn, 'procuredesk', (int)$actor['id']);
