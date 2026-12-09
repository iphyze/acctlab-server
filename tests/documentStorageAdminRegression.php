<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/documentStorageAdminService.php';
$n=0;
function check(bool $pass,string $label):void{global $n;if(!$pass)throw new RuntimeException('FAIL: '.$label);++$n;echo "PASS: $label\n";}
function rejects(callable $fn,int $code=0):bool{try{$fn();}catch(Throwable $e){return !$code||$e->getCode()===$code;}return false;}
check(storageAdminInput(['action'=>'test','provider'=>'sharepoint'])===['test','sharepoint',null],'SharePoint test contract');
check(storageAdminInput(['action'=>'switch','provider'=>'r2','revision'=>'0'])===['switch','r2','0'],'Switch contract');
foreach ([['action'=>'delete','provider'=>'r2'],['action'=>'test','provider'=>'other'],['action'=>'switch','provider'=>'r2'],['action'=>'switch','provider'=>'r2','revision'=>1],['action'=>'switch','provider'=>'r2','revision'=>'-1'],['action'=>'switch','provider'=>'r2','revision'=>'01'],['action'=>'test','provider'=>'r2','url'=>'https://example.test'],['action'=>'switch','provider'=>'sharepoint','revision'=>'1','client_secret'=>'fake']] as $bad)check(rejects(fn()=>storageAdminInput($bad)),'Reject invalid mutation '.json_encode(array_keys($bad)));
check(rejects(fn()=>storageAdminAssertRevision(['revision'=>'3'],'2'),409),'Stale revision rejected');
storageAdminAssertRevision(['revision'=>'3'],'3');check(true,'Current revision accepted');
foreach (['ok','bad-download','bad-put','bad-delete','throw-download'] as $mode){
    $calls=[];$bytes='';$keys=[];
    $request=function($method,$key,$content)use($mode,&$calls,&$keys,&$bytes){$calls[]=$method;$keys[]=$key;if($method==='PUT'){$bytes=$content;return ['status'=>$mode==='bad-put'?412:200,'body'=>''];}if($method==='GET'){if($mode==='throw-download')throw new RuntimeException('test transport error');return ['status'=>200,'body'=>$mode==='bad-download'?'wrong':$bytes];}return ['status'=>$mode==='bad-delete'?403:204,'body'=>''];};
    if($mode==='ok'){check(storageAdminR2Probe($request)['sha256_verified'],'Verified R2 round trip');}
    else{check(rejects(fn()=>storageAdminR2Probe($request)),"$mode blocks verification");}
    check($calls===($mode==='bad-put'?['PUT']:['PUT','GET','DELETE']),"$mode cleanup behaviour");
    check(count(array_unique($keys))===1&&preg_match('~^storage-connection-tests/[0-9a-f]{48}\.txt$~',$keys[0])===1,"$mode uses isolated probe path");
}
$src=file_get_contents(__DIR__.'/../includes/documentStorageAdminService.php');
check(str_contains($src,"integrity='Super_Admin'")&&str_contains($src,"a.role='super_admin'")&&str_contains($src,"status='Active'"),'Current active administrator roles checked');
check(str_contains($src,'if ($source===\'acctlab\') requireTrustedRequestOrigin(); else procurementRequireCsrfToken();'),'AcctLab bearer-only origin guard and ProcureDesk CSRF guard');
check(str_contains($src,'FOR UPDATE')&&substr_count($src,'storageAdminAssertRevision($current,$revision)')===2,'Stale state checked before probe and under lock');
check(strpos($src,'storageAdminProbe($provider);')<strpos($src,'$conn->begin_transaction();'),'Remote probe before transaction');
check(strpos($src,'UPDATE document_storage_provider_settings SET')<strpos($src,'INSERT INTO document_storage_provider_switch_log')&&strpos($src,'INSERT INTO document_storage_provider_switch_log')<strpos($src,'$conn->commit();')&&str_contains($src,'$conn->rollback()'),'Setting and switch audit log share transaction');
check(!str_contains($src,'UPDATE account_documents')&&!str_contains($src,'UPDATE procurement_purchase_documents'),'No document metadata rewritten');
check(str_contains($src,'checkWriteRoundTrip()'),'SharePoint uses existing verified connection probe');
foreach (['settings/documentStorage.php'=>'requireSuperAdmin()','procurement/documents/storageProvider.php'=>'procurementRequireSuperAdmin($conn)'] as $p=>$auth)check(str_contains(file_get_contents(__DIR__.'/../routes/'.$p),$auth),"Route guard $p");
echo "$n checks passed. DB transaction semantics are statically checked; live DB and providers not used.\n";
