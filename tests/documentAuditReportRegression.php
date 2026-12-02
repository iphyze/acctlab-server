<?php

declare(strict_types=1);
require_once __DIR__.'/../includes/documentAuditExportService.php';
$count=0;
function reportCheck(bool $ok,string $label): void {
    global $count;
    if (!$ok) { throw new RuntimeException('FAIL: '.$label); }
    ++$count; echo "PASS: $label\n";
}
$criteria=documentAuditCriteria(['scope'=>'both','start_date'=>'2026-01-01','end_date'=>'2026-06-30','supplier'=>'A&B (Nigeria) \\ Services','project_code'=>'0123'],'acctlab');
$criteria['archive_part']=2; $criteria['archive_parts']=5; $criteria['export_job_id']=str_repeat('a',32);
$row=['application'=>'procuredesk','module'=>'local_final_purchase','document_id'=>'9007199254740999','owner_id'=>'42','owner_state'=>'PRESENT','reference'=>'00125','po_number'=>'LEM/PO/2026/00125','purchase_number'=>'00017','supplier'=>'=HYPERLINK("https://example.test","É") & <supplier>','project_code'=>'0012','transaction_date'=>'2026-06-30','uploaded_at'=>'2026-07-01T00:00:00+01:00','uploaded_by_email'=>'auditor@example.test','uploaded_by_user_id'=>21,'document_type'=>'INVOICE','original_filename'=>'invoice _x0041_ & (1).pdf','mime_type'=>'application/pdf','version_number'=>2,'status'=>'SUPERSEDED','file_size'=>123456,'download_status'=>'EXPORTED','zip_path'=>'ProcureDesk/00125/invoice.pdf','storage_key'=>'procurement/secret-key','etag'=>'secret-etag','document_group_uuid'=>'secret-group'];
$missing=array_replace($row,['application'=>'acctlab','module'=>'supplier_fund_request','document_id'=>'7','owner_state'=>'MISSING','download_status'=>'MISSING','zip_path'=>'','original_filename'=>'missing.pdf']);
$rows=[$row,$missing];
$summary=['criteria'=>$criteria,'timezone'=>'Africa/Lagos','generated_at_utc'=>'2026-12-02T12:00:00+00:00','matched_documents'=>2,'exported_documents'=>1,'unavailable_documents'=>1,'outcome'=>'PARTIAL'];
$entries=documentAuditReportWorkbookEntries($rows,'Document Register'); $sheet=$entries['xl/worksheets/sheet1.xml'];
reportCheck(count($entries)===6 && isset($entries['[Content_Types].xml'],$entries['_rels/.rels'],$entries['xl/workbook.xml'],$entries['xl/styles.xml']),'OOXML package parts present');
reportCheck(str_contains($sheet,'<dimension ref="A1:W3"/>') && str_contains($sheet,'<autoFilter ref="A1:W3"/>'),'Correct populated range and filter');
reportCheck(str_contains($sheet,'xSplit="2" ySplit="1"') && str_contains($sheet,'topLeftCell="C2"'),'Frozen header and application/module');
reportCheck(str_contains($sheet,'r="C2" s="2" t="inlineStr"') && str_contains($sheet,'9007199254740999'),'Large identifier preserved as exact text');
reportCheck(str_contains($sheet,'>00017</t>') && str_contains($sheet,'>0012</t>'),'Leading zeros preserved');
reportCheck(str_contains($sheet,'=HYPERLINK') && !str_contains($sheet,'<f>') && str_contains($sheet,'&lt;supplier&gt;'),'Formula-like inputs are inert escaped text');
reportCheck(str_contains($sheet,'É') && str_contains($sheet,'&amp;'),'Unicode and XML special characters retained');
reportCheck(str_contains($sheet,'_x005F_x0041_'),'Literal OOXML escape sequence protected');
reportCheck(str_contains($sheet,'r="T2" s="6" t="n"><v>123456</v>'),'File size is numeric');
reportCheck(str_contains($sheet,'2026-07-01T00:00:00+01:00') && str_contains($sheet,'2026-06-30'),'Original dates and timezone retained');
reportCheck(str_contains($sheet,'r="U2" s="4"') && str_contains($sheet,'r="U3" s="5"') && str_contains($sheet,'r="E3" s="5"'),'Success, unavailable and missing owner visibly distinguished');
reportCheck(str_contains($sheet,'Storage object was not found.') && str_contains($sheet,'Original document included'),'Download details included');
reportCheck(!str_contains($sheet,'secret-key') && !str_contains($sheet,'secret-etag') && !str_contains($sheet,'secret-group'),'Private metadata excluded by explicit allowlist');
$unavailable=documentAuditReportWorkbookEntries([$missing],'Unavailable Documents');
reportCheck(str_contains($unavailable['xl/worksheets/sheet1.xml'],'missing.pdf') && !str_contains($unavailable['xl/worksheets/sheet1.xml'],'9007199254740999'),'Unavailable workbook contains only selected failed rows');
$empty=documentAuditReportWorkbookEntries([],'Unavailable Documents');
reportCheck(str_contains($empty['xl/worksheets/sheet1.xml'],'<autoFilter ref="A1:W1"/>') && !str_contains($empty['xl/worksheets/sheet1.xml'],'<row r="2"'),'Empty report has headings only');
reportCheck(documentAuditReportColumnName(1)==='A' && documentAuditReportColumnName(26)==='Z' && documentAuditReportColumnName(27)==='AA','Column name conversion');
$pdf=documentAuditReportPdf($summary,$rows);
reportCheck(str_starts_with($pdf,'%PDF-1.4') && str_ends_with($pdf,"%%EOF\n"),'PDF header and end marker');
reportCheck(str_contains($pdf,'Archive part 2 of 5') && str_contains($pdf,'ARCHIVE TOTALS \\(this part only\\)'),'PDF identifies part and scope');
reportCheck(str_contains($pdf,'Matched: 2   Exported: 1   Unavailable: 1') && str_contains($pdf,'Non-present owners: 1'),'PDF counts agree with manifest');
reportCheck(str_contains($pdf,'MISSING: 1') && str_contains($pdf,'Storage object was not found.'),'PDF reason breakdown');
reportCheck(str_contains($pdf,'A&B \\(Nigeria\\) \\\\ Services') && !str_contains($pdf,'secret-key'),'PDF text escaped; no private metadata');
reportCheck(preg_match('/startxref\n(\d+)\n%%EOF/',$pdf,$m)===1 && substr($pdf,(int)$m[1],4)==='xref','PDF cross-reference offset correct');
$all=[]; foreach (DOCUMENT_AUDIT_MODULES as $app=>$modules) { foreach ($modules as $module) { $all[]=array_replace($missing,['application'=>$app,'module'=>$module]); } }
$multi=documentAuditReportPdf(array_replace($summary,['criteria'=>array_replace($criteria,['supplier'=>str_repeat('X',255),'project_code'=>str_repeat('Y',255)]),'matched_documents'=>count($all),'exported_documents'=>0,'unavailable_documents'=>count($all)]),$all);
reportCheck(str_contains($multi,'/Count 2') && str_contains($multi,'Page 2 of 2'),'Long summary paginated');
$service=file_get_contents(__DIR__.'/../includes/documentAuditExportService.php');
foreach (['Document Register.csv','Unavailable Documents.csv','Export Summary.json','Document Register.xlsx','Unavailable Documents.xlsx','Export Summary.pdf'] as $name) { reportCheck(str_contains($service,$name),'Shared archive includes '.$name); }
// Optional local fixture output, outside web root, for independent reader tests.
if (isset($argv[1])) {
    $dir=$argv[1]; if (!is_dir($dir)) { throw new RuntimeException('Fixture directory must exist.'); }
    foreach (['register'=>$entries,'unavailable'=>$unavailable,'empty'=>$empty] as $name=>$package) {
        file_put_contents($dir.'/'.$name.'.json',json_encode($package,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
    file_put_contents($dir.'/summary.pdf',$pdf); file_put_contents($dir.'/multi.pdf',$multi);
}
if (class_exists('ZipArchive')) {
    $dir=documentAuditExportDirectory();
    try {
        $bytes=documentAuditReportWorkbook($dir.'/register.xlsx',$rows,'Document Register');
        $zip=new ZipArchive(); reportCheck($zip->open($dir.'/register.xlsx')===true && str_starts_with($bytes,'PK'),'Native workbook ZIP opens');
        reportCheck($zip->getFromName('xl/worksheets/sheet1.xml')===$sheet,'Native workbook content matches fixture'); $zip->close();
    } finally { documentAuditExportCleanup($dir); }
} else { echo "SKIP: Native ZIP integration (ext-zip unavailable).\n"; }
echo "$count checks passed. No live DB or R2 access.\n";
