<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/documentAuditExportService.php';
$count=0;
function exportCheck(bool $ok, string $label): void {
    global $count;
    if (!$ok) { throw new RuntimeException('FAIL: '.$label); }
    ++$count; echo "PASS: {$label}\n";
}
function exportReject(callable $fn, int $code): bool {
    try { $fn(); } catch (RuntimeException $e) { return $e->getCode()===$code; }
    return false;
}
$criteria=documentAuditCriteria(['start_date'=>'2026-01-01','end_date'=>'2026-06-30','scope'=>'both'],'acctlab');
[$public,$p]=documentAuditDiscoveryQuery($criteria,'+01:00');
[$private,$q]=documentAuditDiscoveryQuery($criteria,'+01:00',true);
exportCheck($p===$q && substr_count($private,'?')===count($q),'Internal export uses identical bound filters');
exportCheck(!str_contains($public,'storage_key') && !str_contains($public,'etag'),'Preview never selects private fields');
exportCheck(substr_count($private,'d.storage_key')===7 && substr_count($private,'d.etag')===7,'All internal source branches include storage metadata');
$row=['application'=>'procuredesk','module'=>'local_final_purchase','owner_id'=>5,'document_id'=>11,'version_number'=>1,'document_type'=>'INVOICE','po_number'=>'LEM/PO/2026/01235','reference'=>'P-001','purchase_number'=>'P-001','original_filename'=>'invoice.pdf','file_size'=>3,'mime_type'=>'application/pdf','etag'=>'abc','storage_key'=>'procurement/2026/local_final_purchase/5/group/v1/object.pdf','supplier'=>'=1+1'];
$path=documentAuditExportPath($row);
exportCheck($path==='ProcureDesk/local_final_purchase/Record-5_LEM_PO_2026_01235/D11_v1_INVOICE_invoice.pdf','Readable PO-organized folder and original extension');
exportCheck(documentAuditExportPath(array_replace($row,['document_id'=>12]))!==$path,'Duplicate filenames do not collide');
exportCheck(documentAuditExportPath(array_replace($row,['version_number'=>2]))!==$path,'Version distinction');
exportCheck(str_starts_with(documentAuditExportPath(array_replace($row,['application'=>'acctlab'])),'AcctLab/'),'App isolation in ZIP');
$hostile=documentAuditExportPath(array_replace($row,['po_number'=>'../../evil','original_filename'=>'..\\..\\CON.pdf','module'=>'../../evil']));
exportCheck(!in_array('..',explode('/',$hostile),true) && !str_contains($hostile,'\\') && !str_starts_with($hostile,'/'),'Hostile archive paths sanitized');
exportCheck(strlen(documentAuditExportPath(array_replace($row,['original_filename'=>str_repeat('a',250).'.pdf'])))<256,'Long filename bounded');
exportCheck(documentAuditExportValidKey($row),'Valid procurement storage key');
exportCheck(!documentAuditExportValidKey(array_replace($row,['application'=>'acctlab'])),'Reject cross-app storage key');
exportCheck(!documentAuditExportValidKey(array_replace($row,['storage_key'=>'procurement/../private.pdf'])),'Reject path traversal in key');
exportCheck(!documentAuditExportValidKey(array_replace($row,['storage_key'=>'https://example.com/file'])),'Reject caller-style URLs');
exportCheck(documentAuditExportMetadataStatus($row,3,['content-type'=>'application/pdf','etag'=>'"abc"'])==='EXPORTED','Size MIME and ETag match');
exportCheck(documentAuditExportMetadataStatus($row,2,[])==='SIZE_MISMATCH','Truncation detected');
exportCheck(documentAuditExportMetadataStatus($row,3,['content-type'=>'text/html'])==='TYPE_MISMATCH','Unexpected object type detected');
exportCheck(documentAuditExportMetadataStatus($row,3,['content-type'=>'application/pdf','etag'=>'different'])==='ETAG_MISMATCH','Changed object detected');
exportCheck(documentAuditExportMetadataStatus(array_replace($row,['etag'=>null]),3,['content-type'=>'application/pdf'])==='EXPORTED','Legacy null ETag supported');
exportCheck(documentAuditExportCheckLimits([$row,$row])===6,'Byte total');
exportCheck(exportReject(fn()=>documentAuditExportCheckLimits(array_fill(0,101,$row)),413),'Reject oversized document count');
exportCheck(exportReject(fn()=>documentAuditExportCheckLimits([array_replace($row,['file_size'=>104857601])]),413),'Reject oversized byte count');
exportCheck(documentAuditExportCheckLimits([])===0,'Empty result supported');
exportCheck(documentAuditExportCsvCell('=SUM(1,2)')==="'=SUM(1,2)" && documentAuditExportCsvCell('  +1')==="'  +1" && documentAuditExportCsvCell("\tX")==="'\tX",'Spreadsheet injection mitigation');
$csv=documentAuditExportCsv([$row+['download_status'=>'MISSING','zip_path'=>'']]);
exportCheck(str_contains($csv,'MISSING') && str_contains($csv,'invoice.pdf') && !str_contains($csv,'storage_key') && !str_contains($csv,$row['storage_key']),'CSV reports status without exposing keys');
$dir=documentAuditExportDirectory();
exportCheck((fileperms($dir)&0777)===0700,'Private temporary directory permissions');
file_put_contents($dir.'/dummy','test'); documentAuditExportCleanup($dir);
exportCheck(!file_exists($dir),'Temporary files cleaned');
$old=getenv('DOCUMENT_AUDIT_TEMP_DIR'); putenv('DOCUMENT_AUDIT_TEMP_DIR='.dirname(__DIR__));
exportCheck(exportReject(fn()=>documentAuditExportDirectory(),503),'Reject staging within API web root');
$old===false ? putenv('DOCUMENT_AUDIT_TEMP_DIR') : putenv('DOCUMENT_AUDIT_TEMP_DIR='.$old);
$root=dirname(__DIR__);$routes=file_get_contents($root.'/index.php');
exportCheck(str_contains($routes,"'/reports/document-audit/export'") && str_contains($routes,"'/procurement/reports/document-audit/export'"),'Both export routes registered');
exportCheck(str_contains(file_get_contents($root.'/routes/reports/documentAuditExport.php'),'requireSuperAdmin()') && str_contains(file_get_contents($root.'/routes/procurement/reports/documentAuditExport.php'),'procurementRequireSuperAdmin($conn)'),'Separate application authorization');
if (class_exists('ZipArchive')) {
    $dir=documentAuditExportDirectory();
    try {
        $result=documentAuditExportBuild([$row,array_replace($row,['document_id'=>12]),array_replace($row,['document_id'=>13])],$criteria,$dir,static function($row,$file,$deadline){
            if ($row['document_id']===12) { file_put_contents($file,'error'); return 'MISSING'; }
            file_put_contents($file,'PDF'); return 'EXPORTED';
        },microtime(true)+10);
        $zip=new ZipArchive(); exportCheck($zip->open($result['path'])===true,'Actual ZIP opens');
        exportCheck($result['outcome']==='PARTIAL' && $result['exported_documents']===2 && $result['unavailable_documents']===1,'Partial counts');
        exportCheck($zip->getFromName($path)==='PDF' && $zip->getFromName(documentAuditExportPath(array_replace($row,['document_id'=>13])))==='PDF','Original bytes preserved for both successful entries');
        exportCheck($zip->numFiles===8 && str_contains($zip->getFromName('Unavailable Documents.csv'),'MISSING'),'Failed object excluded, report included');
        exportCheck(str_starts_with($zip->getFromName('Export Summary.pdf'), '%PDF-1.4'), 'PDF summary included in outer ZIP');
        foreach (['Document Register.xlsx','Unavailable Documents.xlsx'] as $name) {
            $workbookBytes=$zip->getFromName($name);
            exportCheck(is_string($workbookBytes) && str_starts_with($workbookBytes,'PK'),'Excel report included: '.$name);
            $fixture=$dir.'/verify-'.$name;
            file_put_contents($fixture,$workbookBytes);
            $inner=new ZipArchive();
            exportCheck($inner->open($fixture)===true && $inner->getFromName('xl/worksheets/sheet1.xml')!==false,'Nested workbook readable: '.$name);
            $inner->close();
        }
        $zip->close();
    } finally { documentAuditExportCleanup($dir); }
} else { echo "SKIP: actual ZIP integration (PHP ext-zip unavailable).\n"; }
if (!function_exists('curl_init')) { echo "SKIP: live R2 retrieval (PHP ext-curl unavailable; no live credentials used).\n"; }
echo "{$count} checks passed. No live DB or R2 access performed.\n";
