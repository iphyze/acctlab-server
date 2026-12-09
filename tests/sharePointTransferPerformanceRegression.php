<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/documentStorageProviderService.php';
$n=0;
function check(bool $ok,string $label):void { global $n; if(!$ok)throw new RuntimeException('FAIL: '.$label); ++$n; echo "PASS: $label\n"; }
$config=['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'fixture-secret','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!test-drive','root_folder'=>'Documents/Local'];
$key='acctlab/2026/supplier_fund_request/123/aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa/v2/bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb.pdf';
function fixture(array &$calls, string $key, string $root, bool $prefixExists=true, int $putStatus=201): Closure {
    return static function($method,$url,$headers,$body,$max) use (&$calls,$key,$root,$prefixExists,$putStatus) {
        $calls[]=[$method,$url,$headers,$body];
        $json=fn($data,$status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
        if(str_contains($url,'login.microsoftonline.com')) return $json(['access_token'=>'fixture-token','token_type'=>'Bearer','expires_in'=>3600]);
        if(str_contains($url,'/root:/'.$root.'?')) return $json(['id'=>'root-'.basename($root),'folder'=>[]]);
        if(str_contains($url,':/acctlab/2026/supplier_fund_request?')) return $prefixExists?$json(['id'=>'module-id','name'=>'supplier_fund_request','folder'=>[]]):$json([],404);
        if($method==='GET'&&str_contains($url,'?$select=id,name,folder'))return $json([],404);
        if($method==='POST'&&str_ends_with($url,'/children')){ $name=json_decode($body,true)['name'];return $json(['id'=>'folder-'.count($calls),'name'=>$name,'folder'=>[]],201); }
        if($method==='PUT'&&str_contains($url,':/content?@microsoft.graph.conflictBehavior=fail'))return $json(['id'=>'new-file','name'=>basename($key),'size'=>strlen($body),'eTag'=>'"tag"','file'=>['mimeType'=>'application/pdf'],'parentReference'=>['driveId'=>'b!test-drive']],$putStatus);
        throw new LogicException('Unexpected mock call');
    };
}
$file=tempnam(sys_get_temp_dir(),'sp-fast-');file_put_contents($file,'%PDF-test');
try {
    foreach(['Documents/Local','Documents/Production'] as $root) {
        $calls=[];$client=new SharePointStorageClient(array_replace($config,['root_folder'=>$root]),fixture($calls,$key,$root));
        $result=$client->uploadFile($key,$file,9);
        check($result['storage_key']===$key&&$result['storage_item_id']==='new-file'&&$result['size']===9,'Small upload returns immutable verified metadata: '.$root);
        check(count(array_filter($calls,fn($c)=>str_contains($c[1],'/root:/'.$root.'?')))===1,'Correct environment root used: '.$root);
        check(count(array_filter($calls,fn($c)=>str_contains($c[1],'/createUploadSession')))===0,'Small upload skips session request');
        $put=array_values(array_filter($calls,fn($c)=>$c[0]==='PUT'));
        check(count($put)===1&&str_contains($put[0][1],'conflictBehavior=fail')&&$put[0][3]==='%PDF-test','One conflict-protected PUT with exact bytes');
        check(count(array_filter($calls,fn($c)=>str_contains($c[1],':/acctlab/2026/supplier_fund_request?')))===1&&count(array_filter($calls,fn($c)=>$c[0]==='POST'&&str_ends_with($c[1],'/children')))===3,'Existing module prefix avoids traversing three folders');
    }
    $calls=[];$client=new SharePointStorageClient($config,fixture($calls,$key,'Documents/Local',false));$client->uploadFile($key,$file,9);
    check(count(array_filter($calls,fn($c)=>$c[0]==='POST'&&str_ends_with($c[1],'/children')))===6,'Missing prefix falls back to safe folder creation');
    foreach([200,409] as $status){$calls=[];$client=new SharePointStorageClient($config,fixture($calls,$key,'Documents/Local',true,$status));$failed=false;try{$client->uploadFile($key,$file,9);}catch(RuntimeException){$failed=true;}check($failed&&count(array_filter($calls,fn($c)=>$c[0]==='PUT'))===1,'Unexpected creation status rejected without replay: '.$status);}
}finally{unlink($file);}
$base=dirname(__DIR__);
foreach(['account','procurement'] as $app){$s=file_get_contents($base.'/includes/'.$app.'DocumentStorageService.php');check(str_contains($s,"\$head = \$received['metadata'];")&&str_contains($s,'documentWorkflowSendContent($document, $mode)'),'Completion consumes verified metadata and content stays authorized: '.$app);}
$workflow=file_get_contents($base.'/includes/documentStorageWorkflowService.php');check(str_contains($workflow,'$verified = $engine->verify($candidate);')&&str_contains($workflow,'$verified = $engine->verify($doc);'),'New and resumed uploads still verify remote item');
echo "$n performance checks passed (simulated Graph; no live measurements).\n";
