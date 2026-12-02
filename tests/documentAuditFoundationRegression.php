<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/documentAuditService.php';

$checks = 0;
function checkAudit(bool $condition, string $label): void {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $label); }
    ++$checks;
    echo "PASS: {$label}\n";
}
function rejectAudit(array $query): bool {
    try { documentAuditCriteria($query, 'acctlab'); } catch (RuntimeException $e) { return $e->getCode() === 422; }
    return false;
}
$base = ['start_date'=>'2026-01-01','end_date'=>'2026-06-30'];
$both = documentAuditCriteria($base + ['scope'=>'both'], 'acctlab');
checkAudit(count($both['modules']) === 11 && $both['include_history'], 'Combined scope includes nine supported types and two unresolved-owner groups');
checkAudit(documentAuditBounds($both,'UTC') === ['2025-12-31 23:00:00','2026-06-30 23:00:00'], 'UTC account upload bounds include both local calendar days');
checkAudit(documentAuditBounds($both,'+01:00') === ['2026-01-01 00:00:00','2026-07-01 00:00:00'], 'Procurement local upload bounds use exclusive following midnight');
checkAudit(documentAuditBounds($both,'+00:00') === documentAuditBounds($both,'UTC'), 'Historic timezone override');
checkAudit(rejectAudit(['start_date'=>'2026-02-30','end_date'=>'2026-03-01']), 'Reject nonexistent date');
checkAudit(rejectAudit(['start_date'=>'2026-07-01','end_date'=>'2026-06-30']), 'Reject reversed range');
checkAudit(rejectAudit($base + ['scope'=>'all']), 'Reject unknown scope');
checkAudit(rejectAudit($base + ['date_basis'=>'paid']), 'Reject unsupported date basis');
checkAudit(rejectAudit($base + ['include_history'=>'yes']), 'Reject malformed history flag');
checkAudit(rejectAudit($base + ['modules'=>'local_final_purchase']), 'Reject modules from another application');
checkAudit(rejectAudit($base + ['page_size'=>'201']), 'Bound page size');
checkAudit(rejectAudit($base + ['supplier'=>['bad']]), 'Reject array filter');
[$sql,$params] = documentAuditDiscoveryQuery($both,'+01:00');
checkAudit(substr_count($sql,' UNION ALL ') === 6 && substr_count($sql,'?') === count($params), 'Combined query includes seven nonoverlapping branches with bound placeholders');
checkAudit(!str_contains($sql,'storage_key') && !str_contains($sql,'etag'), 'No R2 keys or object metadata secrets returned');
checkAudit(str_contains($sql,"d.status IN ('ACTIVE','SUPERSEDED')") && !str_contains($sql,'PENDING_UPLOAD'), 'Only completed current and superseded documents');
checkAudit(str_contains($sql,'LEFT JOIN procurement_requests') && str_contains($sql,"'MISSING'"), 'Upload-date discovery retains orphaned documents');
$single = documentAuditCriteria($base + ['scope'=>'acctlab','modules'=>'payment_batch','include_history'=>'0','date_basis'=>'transaction'], 'acctlab');
[$one,$oneParams] = documentAuditDiscoveryQuery($single,'+01:00');
checkAudit(str_contains($one,'LEFT JOIN account_payment_batches') && !str_contains($one,'UNION ALL') && !str_contains($one,'procurement_requests'), 'Single module does not query other sources');
checkAudit(str_contains($one,'(o.created_at) >= ?') && !str_contains($one,'d.uploaded_at >= ?'), 'Transaction filter uses owner date, not upload date');
checkAudit(str_contains($one,"d.status = 'ACTIVE'") && !str_contains($one,'SUPERSEDED'), 'Current-version-only selection');
$evil = "x' OR 1=1 --";
[$filtered,$bindings] = documentAuditDiscoveryQuery(documentAuditCriteria($base + ['scope'=>'procuredesk','supplier'=>$evil,'project_code'=>'P001'], 'procuredesk'),'+01:00');
checkAudit(!str_contains($filtered,$evil) && in_array($evil,$bindings,true), 'User input remains bound data');
checkAudit(str_contains($filtered,'o.supplier_name = ?') && str_contains($filtered,'o.project_code = ?'), 'Supplier and project filters');
$root = dirname(__DIR__);
$routes = file_get_contents($root.'/index.php');
checkAudit(str_contains($routes,"'/reports/document-audit/preview'") && str_contains($routes,"'/procurement/reports/document-audit/preview'"), 'Both authenticated endpoints registered');
checkAudit(str_contains(file_get_contents($root.'/routes/reports/documentAuditPreview.php'),'requireSuperAdmin()') && str_contains(file_get_contents($root.'/routes/procurement/reports/documentAuditPreview.php'),'procurementRequireSuperAdmin($conn)'), 'Separate app-specific authentication');
$migration = file_get_contents($root.'/database/20261202_document_audit_foundation.sql');
checkAudit(!str_contains($migration,'ALTER TABLE') && str_contains($migration,'document_audit_preview_log'), 'Additive migration preserves original document and transaction tables');
echo "{$checks} checks passed (pure PHP and static checks; database integration not executed).\n";
