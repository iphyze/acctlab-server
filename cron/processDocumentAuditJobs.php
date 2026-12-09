<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../includes/connection.php';
require_once __DIR__.'/../includes/documentAuditJobService.php';
umask(0077);
try {
    echo json_encode(documentAuditJobWorker($conn),JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
} catch (Throwable) {
    // No credentials, R2 keys, paths or signed URLs in cron logs.
    fwrite(STDERR,"Document audit worker failed. Check database, PHP extensions, storage-provider configuration and private storage.\n");
    exit(1);
}
