<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/documentStorageAdminService.php';
$n=0;
function check(bool $ok,string $message):void {global $n;if(!$ok)throw new RuntimeException($message);++$n;echo "PASS: $message\n";}
function input(mixed $max,mixed $extensions):array{return ['action'=>'upload-policy','max_file_size_mb'=>$max,'allowed_extensions'=>$extensions];}
foreach([1,10,25.5,100] as $size)check(storageAdminUploadPolicyInput(input($size,['pdf','xlsx']))===['max_file_size_mb'=>$size,'allowed_extensions'=>['pdf','xlsx']],"Valid size $size");
foreach([0,-1,100.01,'10',null,[],true,INF,NAN] as $size){try{storageAdminUploadPolicyInput(input($size,['pdf']));$rejected=false;}catch(RuntimeException $e){$rejected=$e->getCode()===422;}check($rejected,'Reject invalid size '.var_export($size,true));}
foreach([[],null,'pdf',['exe'],[['pdf']],['pdf',12],['a'=>'pdf']] as $extensions){try{storageAdminUploadPolicyInput(input(10,$extensions));$rejected=false;}catch(RuntimeException $e){$rejected=$e->getCode()===422;}check($rejected,'Reject invalid formats '.json_encode($extensions));}
check(storageAdminUploadPolicyInput(input(10,['pdf','pdf','png']))['allowed_extensions']===['pdf','png'],'Deduplicate allowed formats');
try{storageAdminUploadPolicyInput(input(10,['pdf'])+['client_secret'=>'bad']);$rejected=false;}catch(RuntimeException $e){$rejected=$e->getCode()===422;}check($rejected,'Reject extra fields');
$admin=file_get_contents(__DIR__.'/../includes/documentStorageAdminService.php');$account=file_get_contents(__DIR__.'/../includes/accountDocumentStorageService.php');$proc=file_get_contents(__DIR__.'/../includes/procurementDocumentStorageService.php');$route=file_get_contents(__DIR__.'/../routes/procurement/documents/settings.php');
check(str_contains($admin,'procurementDocumentSaveSettings($conn,$policy,[\'id\'=>$actor])')&&str_contains($route,'procurementDocumentSaveSettings($conn, $payload, $actor)'),'Both settings screens save via the same policy function');
check(str_contains($account,'$settings = procurementDocumentSettings($conn);')&&str_contains($proc,'INSERT INTO procurement_document_settings'),'One shared policy, no duplicate settings table');
check(str_contains($account,'$fileSize > (int) $settings[\'max_file_size_bytes\']')&&str_contains($proc,'$fileSize > (int) $settings[\'max_file_size_bytes\']'),'Both upload flows enforce the size limit');
check(str_contains($account,'$settings[\'allowed_extensions\'], true')&&str_contains($proc,'$settings[\'allowed_extensions\'], true'),'Both upload flows enforce the formats');
check(strpos($admin,'storageAdminAuthorize($conn,$source,$actor);',strpos($admin,'function storageAdminRequest'))<strpos($admin,"==='upload-policy'"),'Authorization precedes policy mutation');
check(strpos($admin,'requireTrustedRequestOrigin(); else procurementRequireCsrfToken();')<strpos($admin,"==='upload-policy'"),'Origin/CSRF guard before policy mutation');
echo "$n checks passed. Input tests and static wiring; no database connection.\n";
