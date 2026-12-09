<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/documentAuditJobService.php';
$count=0;
function mixedCheck(bool $ok,string $label): void { global $count; if (!$ok) throw new RuntimeException('FAIL: '.$label); ++$count; echo "PASS: $label\n"; }
$criteria=documentAuditCriteria(['scope'=>'both','start_date'=>'2026-12-01','end_date'=>'2026-12-03'],'acctlab');
[$public,$p]=documentAuditDiscoveryQuery($criteria,'+01:00'); [$private,$q]=documentAuditDiscoveryQuery($criteria,'+01:00',true);
foreach (['storage_provider','storage_drive_id','storage_item_id'] as $field) {
    mixedCheck(substr_count($private,'d.'.$field)===7,'All seven snapshot branches include '.$field);
    mixedCheck(!str_contains($public,$field),'Public preview excludes '.$field);
}
mixedCheck($p===$q && substr_count($private,'?')===count($q),'Same criteria and bound parameters');
$config=['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'private-secret','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!private-drive','root_folder'=>'Private','secret_expires'=>'2099-12-31'];
$row=['application'=>'acctlab','module'=>'supplier_fund_request','owner_id'=>1,'document_id'=>2,'version_number'=>1,'document_type'=>'INVOICE','po_number'=>'PO-1','reference'=>'REF-1','purchase_number'=>'','original_filename'=>'invoice.pdf','file_size'=>4,'mime_type'=>'application/pdf','etag'=>'"{private-item},1"','storage_key'=>'acctlab/2026/supplier_fund_request/1/group/v1/object.pdf','storage_provider'=>'sharepoint','storage_drive_id'=>$config['drive_id'],'storage_item_id'=>'private-item','owner_state'=>'PRESENT','status'=>'SUPERSEDED','document_group_uuid'=>'private-group'];
$legacy=array_replace($row,['document_id'=>3,'etag'=>'abc','storage_key'=>'acctlab/2026/legacy.pdf']); unset($legacy['storage_provider'],$legacy['storage_drive_id'],$legacy['storage_item_id']);
mixedCheck(documentAuditExportProvider($legacy)==='r2','Pre-upgrade snapshot defaults to R2');
mixedCheck(documentAuditExportProvider($row)==='sharepoint','Recorded SharePoint provider wins');
mixedCheck(documentAuditExportProvider(array_replace($row,['storage_provider'=>'r2']))==='r2','Explicit R2 retained');
foreach ([null,'','other'] as $value) mixedCheck(documentAuditExportProvider(array_replace($row,['storage_provider'=>$value]))==='unknown','Invalid provider fails closed');
$dir=documentAuditExportDirectory();
try {
    $path=$dir.'/object'; $deadline=microtime(true)+60;
    $never=static function(){throw new LogicException('Unexpected remote call');};
    foreach ([['storage_provider'=>'other'],['storage_drive_id'=>null],['storage_item_id'=>'../bad'],['etag'=>null],['storage_key'=>'procurement/2026/file.pdf']] as $override) {
        $expected=isset($override['storage_provider'])?'INVALID_STORAGE_PROVIDER':'INVALID_STORAGE_KEY';
        mixedCheck(documentAuditExportRetrieve(array_replace($row,$override),$path,$deadline,$never)===$expected && !file_exists($path),'Bad snapshot rejected before retrieval: '.array_key_first($override));
    }
    mixedCheck(documentAuditExportRetrieve(array_replace($legacy,['storage_key'=>'../bad']),$path,$deadline,$never)==='INVALID_STORAGE_KEY','Legacy R2 still uses original key validation');
    $makeEngine=static function(string $mode,array &$calls) use($row,$config): DocumentStorageProviderService {
        $lookups=0;
        $graph=static function($method,$url,$headers,$body,$limit) use($mode,$row,&$calls,&$lookups) {
            $calls[]=$url;
            $json=static fn($data,$status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
            if (str_contains($url,'login.microsoftonline.com')) return $json(['access_token'=>'private-token','token_type'=>'Bearer','expires_in'=>3600]);
            ++$lookups;
            if ($mode==='missing') return $json([],404);
            if ($mode==='denied') return $json([],403);
            if ($mode==='throttled') return $json([],429);
            return $json(['id'=>$row['storage_item_id'],'name'=>'invoice.pdf','size'=>$mode==='size'?5:4,'file'=>['mimeType'=>$mode==='mime'?'image/png':'application/pdf'],'eTag'=>$mode==='etag'||($mode==='changed'&&$lookups>1)?'"changed"':$row['etag'],'parentReference'=>['driveId'=>$row['storage_drive_id']],'@microsoft.graph.downloadUrl'=>$mode==='url'?'https://evil.test/private':'https://example.sharepoint.com/read?private-url']);
        };
        $neverR2=static function(){throw new LogicException('R2 must not be contacted for SharePoint');};
        $transfer=static function($method,$url,$headers,$target,$max) use($mode,&$calls){
            $calls[]=$url;
            if ($headers!==[]) throw new LogicException('No bearer credentials may reach download URL');
            if ($mode==='stream-denied') return 403;
            if ($mode==='disk') throw new DocumentStorageStagingException('disk unavailable',503);
            fwrite($target,$mode==='short'?'x':'test');return 200;
        };
        return new DocumentStorageProviderService(new SharePointStorageClient($config,$graph),$neverR2,$neverR2,$transfer);
    };
    $calls=[];$engine=$makeEngine('normal',$calls);$factory=static fn()=>$engine;
    mixedCheck(documentAuditExportRetrieve($row,$path,$deadline,$factory)==='EXPORTED' && file_get_contents($path)==='test','Account superseded SharePoint version retrieves original bytes');unlink($path);
    $proc=array_replace($row,['application'=>'procuredesk','module'=>'local_final_purchase','storage_key'=>str_replace('acctlab/','procurement/',$row['storage_key']),'document_id'=>4]);
    mixedCheck(documentAuditExportRetrieve($proc,$path,$deadline,$factory)==='EXPORTED' && file_get_contents($path)==='test','ProcureDesk SharePoint row uses same engine');unlink($path);
    mixedCheck(count(array_filter($calls,fn($v)=>str_contains($v,'login.microsoftonline.com')))===1,'Graph token reused for multiple documents');
    foreach (['missing'=>'MISSING','denied'=>'ACCESS_DENIED','throttled'=>'RETRIEVAL_FAILED','size'=>'SIZE_MISMATCH','mime'=>'TYPE_MISMATCH','etag'=>'ETAG_MISMATCH','changed'=>'ETAG_MISMATCH','short'=>'SIZE_MISMATCH','url'=>'RETRIEVAL_FAILED','stream-denied'=>'ACCESS_DENIED'] as $mode=>$expected) {
        $calls=[];$engine=$makeEngine($mode,$calls);
        mixedCheck(documentAuditExportRetrieve($row,$path,$deadline,static fn()=>$engine)===$expected && !file_exists($path),'Unavailable status and staging cleanup: '.$mode);
        if ($mode==='url') mixedCheck(!in_array('https://evil.test/private',$calls,true),'Untrusted URL never contacted');
    }
    $calls=[];$engine=$makeEngine('disk',$calls);$thrown=false;
    try {documentAuditExportRetrieve($row,$path,$deadline,static fn()=>$engine);}catch(DocumentStorageStagingException){$thrown=true;}
    mixedCheck($thrown&&!file_exists($path),'Local write failure retries archive rather than marking file unavailable');
    $thrown=false;try {documentAuditExportRetrieve($row,$path,microtime(true)-1,$never);}catch(RuntimeException $e){$thrown=$e->getCode()===503;}
    mixedCheck($thrown&&!file_exists($path),'Expired deadline rejects before I/O');
    $providers=[];$manifest=[documentAuditExportManifestRow($legacy,'EXPORTED',$providers),documentAuditExportManifestRow($row,'EXPORTED',$providers),documentAuditExportManifestRow($proc,'MISSING',$providers)];
    mixedCheck($providers===['r2'=>['matched_documents'=>1,'exported_documents'=>1,'unavailable_documents'=>0],'sharepoint'=>['matched_documents'=>2,'exported_documents'=>1,'unavailable_documents'=>1]],'Mixed provider totals reconcile');
    $serialized=json_encode($manifest);mixedCheck(!str_contains($serialized,'private-item')&&!str_contains($serialized,'private-drive')&&!str_contains($serialized,'private-group')&&!str_contains($serialized,'storage_key')&&!str_contains($serialized,'etag'),'Private metadata stripped from manifest');
    $csv=documentAuditExportCsv($manifest);$sheet=documentAuditReportWorkbookEntries($manifest,'Document Register')['xl/worksheets/sheet1.xml'];
    mixedCheck(str_contains($csv,'storage_provider')&&str_contains($csv,'sharepoint')&&str_contains($csv,'r2'),'CSV identifies both providers');
    mixedCheck(str_contains($sheet,'Storage provider')&&str_contains($sheet,'>sharepoint</t>')&&str_contains($sheet,'>r2</t>')&&str_contains($sheet,'A1:X4'),'Excel identifies both providers');
    mixedCheck(!str_contains($csv,'private-drive')&&!str_contains($sheet,'private-item'),'Reports contain no raw storage identifiers');
    $summary=['criteria'=>$criteria,'timezone'=>'Africa/Lagos','generated_at_utc'=>gmdate(DATE_ATOM),'matched_documents'=>3,'exported_documents'=>2,'unavailable_documents'=>1,'outcome'=>'PARTIAL','storage_providers'=>$providers];
    $pdf=documentAuditReportPdf($summary,$manifest);
    mixedCheck(str_contains($pdf,'Cloudflare R2: 1 matched / 1 exported / 0 unavailable')&&str_contains($pdf,'SharePoint: 2 matched / 1 exported / 1 unavailable'),'PDF reconciles provider counts');
    mixedCheck(documentAuditJobPartition([$legacy,$row,$proc])['parts'][0]['rows'][1]['storage_item_id']===$row['storage_item_id'],'Queue partition retains recorded provider IDs');
    foreach (['documentAuditExportService.php','documentAuditJobService.php'] as $service) {
        $source=file_get_contents(__DIR__.'/../includes/'.$service);
        mixedCheck(!str_contains($source,'procurementDocumentR2Config();')&&!str_contains($source,'activeProvider('),'No global R2 or current-provider dependency: '.$service);
        mixedCheck(str_contains($source,'documentAuditExportRetriever($deadline)'),'Shared deadline-bound retrieval wired: '.$service);
    }
    if (class_exists('ZipArchive')) {
        $calls=[];$engine=$makeEngine('normal',$calls);
        $result=documentAuditExportBuild([$legacy,$row,$proc],$criteria,$dir,static function($doc,$file,$deadline)use($engine){
            if ($doc['application']==='procuredesk') return 'MISSING';
            if (documentAuditExportProvider($doc)==='r2') {file_put_contents($file,'old!');return 'EXPORTED';} // offline fixture for unchanged R2 transport
            return documentAuditExportRetrieve($doc,$file,$deadline,static fn()=>$engine);
        },microtime(true)+30);
        $zip=new ZipArchive();mixedCheck($zip->open($result['path'])===true,'Mixed archive opens');
        mixedCheck($zip->getFromName(documentAuditExportPath($legacy))==='old!'&&$zip->getFromName(documentAuditExportPath($row))==='test','Mixed archive preserves original bytes');
        mixedCheck($zip->getFromName(documentAuditExportPath($proc))===false&&$result['storage_providers']===$providers,'Unavailable file omitted and provider counts recorded');$zip->close();
    } else echo "SKIP: Native mixed ZIP (ext-zip unavailable).\n";
} finally {documentAuditExportCleanup($dir);}
echo "$count checks passed (mocked SharePoint, legacy R2 routing and reports; no live DB/storage).\n";
