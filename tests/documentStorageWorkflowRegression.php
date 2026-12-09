<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/accountDocumentStorageService.php';
$n = 0;
function check(bool $ok, string $label): void { global $n; if (!$ok) throw new RuntimeException('FAIL: '.$label); ++$n; echo "PASS: $label\n"; }
function rejects(callable $fn): bool { try { $fn(); } catch (Throwable) { return true; } return false; }
foreach (['R2_ACCOUNT_ID'=>'1234567890abcdef','R2_ACCESS_KEY_ID'=>'TESTACCESS','R2_SECRET_ACCESS_KEY'=>'TESTSECRET','R2_BUCKET'=>'test-bucket','R2_ENDPOINT'=>'https://1234567890abcdef.r2.cloudflarestorage.com'] as $k=>$v) { $_ENV[$k]=$v; }
$key='acctlab/2026/supplier_fund_request/1/aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa/v1/bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb.pdf';
$r2=documentWorkflowIntent(['provider'=>'r2','upload_ttl'=>600],$key,'application/pdf');
check($r2['storage_provider']==='r2' && $r2['upload_method']==='signed_put','R2 keeps signed PUT contract');
check(str_contains($r2['url'],'X-Amz-Signature=') && $r2['required_headers']['Content-Type']==='application/pdf','R2 signature and MIME header retained');
$sp=documentWorkflowIntent(['provider'=>'sharepoint','upload_ttl'=>1800],$key,'application/pdf');
check($sp['storage_provider']==='sharepoint' && $sp['upload_method']==='api_multipart' && $sp['url']===null && $sp['required_headers']===[],'SharePoint intent discloses no transfer URL');
check(rejects(fn()=>documentWorkflowIntent(['provider'=>'other','upload_ttl'=>600],$key,'application/pdf')),'Invalid provider rejected');
$row=['id'=>'1','storage_provider'=>'sharepoint','storage_key'=>$key,'storage_drive_id'=>'drive','storage_item_id'=>'item','status'=>'ACTIVE','file_extension'=>'pdf'];
foreach (['accountDocumentSerialize','procurementDocumentSerialize'] as $serialize) { $safe=$serialize($row); check(!isset($safe['storage_key'],$safe['storage_drive_id'],$safe['storage_item_id']) && !array_key_exists('storage_drive_id',$safe) && !array_key_exists('storage_item_id',$safe) && $safe['storage_provider']==='sharepoint' && $safe['can_preview'],'Serialization keeps provider, hides remote identifiers: '.$serialize); }
$base=dirname(__DIR__); $read=fn($p)=>file_get_contents($base.'/'.$p);
$workflow=$read('includes/documentStorageWorkflowService.php');
check(str_contains($workflow,'WHERE id=? FOR UPDATE') && str_contains($workflow,'uploaded_by_user_id') && str_contains($workflow,'is_uploaded_file($path)'),'SharePoint upload is locked, owned and requires real HTTP upload');
check(str_contains($workflow,'storage_drive_id=?, storage_item_id=?, etag=?') && str_contains($workflow,'$commitAttempted = true'),'Persist remote identity before finalization');
check(str_contains($workflow,'if ($meta !== null && !$commitAttempted)') && str_contains($workflow,'$engine->cleanup'),'Cleanup avoids ambiguous commit deletion');
check(str_contains($workflow,'downloadToStream($document, $stream)') && strpos($workflow,'downloadToStream($document, $stream)') < strpos($workflow,'fpassthru($stream)'),'Verify file before output');
foreach (['account','procurement'] as $app) {
 $s=$read('includes/'.$app.'DocumentStorageService.php');
 check(str_contains($s,'storage_key, storage_provider, status') && str_contains($s,'$provider,') && str_contains($s,'documentWorkflowIntent($config'),'Persist provider at intent: '.$app);
 check(str_contains($s,'documentWorkflowReceiveSharePoint(') && str_contains($s,"status = 'SUPERSEDED'") && str_contains($s,"status = 'ACTIVE'"),'Use original replacement lifecycle: '.$app);
 check(str_contains($s,'documentWorkflowSendContent($document, $mode)') && str_contains($s,"'content_via_api'=>true"),'Authenticated proxy descriptor: '.$app);
 check(str_contains($s,'documentWorkflowCleanup($row)') && str_contains($s,'SELECT id, storage_key, storage_provider, storage_drive_id, storage_item_id, etag, status'),'Expired cleanup uses stored provider: '.$app);
 // Validate SQL placeholder count against bind type string for actual insert.
 preg_match('/INSERT INTO (?:account_documents|procurement_purchase_documents).*?VALUES \((.*?)\)"/s',$s,$sql);
 preg_match('/\$stmt->bind_param\(\s*\x27([is]+)\x27,\s*\$'.($app==='account'?'entityType':'requestId').'\s*,/s',$s,$types);
 check(isset($sql[1],$types[1]) && substr_count($sql[1],'?')===strlen($types[1]),'Insert binding count: '.$app);
}
foreach (['request/account-documents','procurement/documents'] as $route) {
 $s=$read('routes/'.$route.'/completeUpload.php'); check(str_contains($s,"multipart/form-data") && str_contains($s,"\$_FILES['file']") && str_contains($s,$route==='procurement/documents'?'procurementRequireCsrfToken()':'requireAdmin()'),'Multipart completion retains authentication: '.$route);
}
foreach (['request/account-documents','request/procurement-documents','procurement/documents'] as $route) {
 $s=$read('routes/'.$route.'/accessUrl.php'); check(str_contains($s,"\$_GET['content']") && str_contains($s,$route==='procurement/documents'?"'documents.view'":'requireAdmin()'),'Content access retains authorization: '.$route);
}
check(str_contains($read('includes/accountProcurementDocumentService.php'),'procurementDocumentPrepareAccessUrl($document, $mode, $content)'),'Linked procurement documents reuse provider-aware access');
echo "$n workflow checks passed (real local signing, metadata and source contracts; no live uploads or SQL).\n";
