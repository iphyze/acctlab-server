<?php
declare(strict_types=1);
require_once __DIR__.'/../../../includes/connection.php';
require_once __DIR__.'/../../../includes/procurementAuthMiddleware.php';
require_once __DIR__.'/../../../includes/documentStorageAdminService.php';
$actor=procurementRequireSuperAdmin($conn);
storageAdminRequest($conn,'procuredesk',(int)$actor['id']);
