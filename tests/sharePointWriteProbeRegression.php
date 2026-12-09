<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/sharePointStorageService.php';
$config=['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'fixture-secret','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!fake-drive','root_folder'=>'Documents'];
$count=0;
function verify(bool $ok,string $label):void {global $count;if(!$ok)throw new LogicException('FAIL: '.$label);++$count;echo "PASS: $label\n";}
function probeFixture(array $config,string $mode,array &$calls):Closure {
    $content='';$name='';
    return function($method,$url,$headers,$body,$max) use($config,$mode,&$calls,&$content,&$name) {
        $calls[]=[$method,$url,$headers,$max];
        $json=static fn($data,$status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
        if(str_contains($url,'login.microsoftonline.com'))return $json(['access_token'=>'private-fixture-token','token_type'=>'Bearer','expires_in'=>3600]);
        if(str_contains($url,'/sites/')&&!str_contains($url,'/drives?'))return $json(['id'=>$config['site_id'],'webUrl'=>$config['site_url']]);
        if(str_contains($url,'/drives?'))return $json(['value'=>[['id'=>$config['drive_id'],'name'=>'Storage','driveType'=>'documentLibrary']]]);
        if(str_contains($url,'/root:/Documents?'))return $json(['id'=>'folder-id','folder'=>[]]);
        if($method==='PUT'){
            preg_match('~:/([^/]+):/content$~',$url,$m);$name=rawurldecode($m[1]);$content=$body;
            if($mode==='upload-denied')return $json(['error'=>['message'=>'private-fixture-token']],403);
            return $json(['id'=>'new-item','name'=>$name,'eTag'=>'"tag"'],201);
        }
        if($method==='DELETE')return ['status'=>$mode==='cleanup-denied'?403:204,'body'=>''];
        if(str_contains($url,'/items/new-item?'))return $json(['id'=>'new-item','name'=>$name,'file'=>[],'size'=>$mode==='metadata-mismatch'?999:strlen($content),'@microsoft.graph.downloadUrl'=>'https://example.sharepoint.com/file?token=private-fixture-token']);
        if(str_starts_with($url,'https://example.sharepoint.com/')){
            if($mode==='download-denied')return ['status'=>403,'body'=>str_repeat('private-fixture-token',100)];
            if($mode==='download-short')return ['status'=>200,'body'=>'x'];
            if($mode==='corrupt')return ['status'=>200,'body'=>str_repeat('x',strlen($content))];
            return ['status'=>200,'body'=>$content];
        }
        throw new LogicException('Unexpected fixture call');
    };
}
$cases=[
    'upload-denied'=>['upload','HTTP 403',true],
    'metadata-mismatch'=>['metadata','metadata does not match',false],
    'download-denied'=>['download','HTTP 403',false],
    'download-short'=>['download','file size does not match',false],
    'corrupt'=>['integrity','SHA-256',false],
    'cleanup-denied'=>['cleanup','HTTP 403',true],
];
foreach($cases as $mode=>[$stage,$message,$uncertain]){
    $calls=[];$client=new SharePointStorageClient($config,probeFixture($config,$mode,$calls));
    try{$client->checkWriteRoundTrip();throw new LogicException('Expected write probe rejection');}
    catch(SharePointWriteProbeException $e){
        verify($e->stage===$stage&&str_contains($e->getMessage(),$message)&&$e->cleanupUnconfirmed===$uncertain,"$mode reports correct stage and reason");
        verify(!str_contains($e->getMessage(),'private-fixture-token')&&!str_contains($e->getMessage(),'fixture-secret')&&!str_contains($e->getMessage(),'https://'),"$mode protects credentials and URLs");
        verify((end($calls)[0]==='DELETE')===($mode!=='upload-denied'),"$mode preserves conditional cleanup");
        if($uncertain)verify(preg_match('/storage-connection-test-[0-9a-f]{32}\.txt/',$e->getMessage())===1,"$mode identifies only the exact test file");
        if($mode==='download-denied')verify(count(array_filter($calls,fn($c)=>str_starts_with($c[1],'https://example.sharepoint.com/')&&$c[3]===16384&&$c[2]===[]))===1,'Bounded error body preserves download HTTP status without sending bearer token');
    }
}
$calls=[];$client=new SharePointStorageClient($config,probeFixture($config,'ok',$calls));
$result=$client->checkWriteRoundTrip();verify($result['sha256_verified']&&$result['cleanup_verified'],'Valid write probe still succeeds');
$admin=file_get_contents(__DIR__.'/../includes/documentStorageAdminService.php');
verify(str_contains($admin,'catch(SharePointWriteProbeException $e)')&&str_contains($admin,'Active storage provider was not changed.')&&strpos($admin,'storageAdminProbe($provider);')<strpos($admin,'$conn->begin_transaction();'),'Admin returns safe diagnostic before any switch transaction');
echo "$count write probe checks passed (mocked Graph; no live tenant).\n";
