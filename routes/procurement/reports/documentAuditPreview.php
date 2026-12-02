<?php

declare(strict_types=1);
require_once __DIR__ . '/../../../includes/connection.php';
require_once __DIR__ . '/../../../includes/procurementAuthMiddleware.php';
require_once __DIR__ . '/../../../includes/documentAuditService.php';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { throw new RuntimeException('Method not allowed.', 405); }
    $actor = procurementRequireSuperAdmin($conn);
    $criteria = documentAuditCriteria($_GET, 'procuredesk');
    jsonResponse(['status'=>'Success','data'=>documentAuditPreview($conn,$criteria,'procuredesk',(int)$actor['id'])]);
} catch (Throwable $error) {
    $status = (int)$error->getCode();
    if ($status < 400 || $status > 599) { $status = 500; }
    if ($status >= 500) { error_log('Document audit preview: ' . $error->getMessage()); }
    jsonResponse(['status'=>'Failed','message'=>$status >= 500 ? 'Unable to load document audit preview. Contact an administrator.' : $error->getMessage()],$status);
}
