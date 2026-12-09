<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/documentStorageProviderService.php';
$config=['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'fixture-secret','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!test-drive','root_folder'=>'Documents'];
$n=0;
function expectHost(bool $ok,string $label):void {global $n;if(!$ok)throw new LogicException('FAIL: '.$label);++$n;echo "PASS: $label\n";}
function hostFixture(array $config,mixed $download,array &$calls,?array $redirect=null):Closure {
    $content='';$name='';
    return function($method,$url,$headers,$body,$max) use($config,$download,&$calls,&$content,&$name,$redirect) {
        $calls[]=[$method,$url,$headers];
        $json=static fn($data,$status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
        if(str_starts_with($url,'https://login.microsoftonline.com/'))return $json(['access_token'=>'fixture-bearer','token_type'=>'Bearer','expires_in'=>3600]);
        if(str_contains($url,'/sites/')&&!str_contains($url,'/drives?'))return $json(['id'=>$config['site_id'],'webUrl'=>$config['site_url']]);
        if(str_contains($url,'/drives?'))return $json(['value'=>[['id'=>$config['drive_id'],'name'=>'Storage','driveType'=>'documentLibrary']]]);
        if(str_contains($url,'/root:/Documents?'))return $json(['id'=>'folder-id','folder'=>[]]);
        if($method==='PUT'){
            preg_match('~:/([^/]+):/content$~',$url,$m);$name=rawurldecode($m[1]);$content=$body;
            return $json(['id'=>'new-item','name'=>$name,'eTag'=>'"tag"'],201);
        }
        if($method==='DELETE')return ['status'=>204,'body'=>''];
        if(str_contains($url,'/items/new-item?'))return $json(['id'=>'new-item','name'=>$name,'file'=>[],'size'=>strlen($content),'@microsoft.graph.downloadUrl'=>$download]);
        if(str_contains($url,'/items/file-id?'))return $json(['id'=>'file-id','name'=>'file.pdf','size'=>4,'file'=>['mimeType'=>'application/pdf'],'eTag'=>'"tag"','parentReference'=>['driveId'=>$config['drive_id']],'@microsoft.graph.downloadUrl'=>$download]);
        if($method==='GET' && $url==='https://graph.microsoft.com/v1.0/drives/b%21test-drive/items/new-item/content')return $redirect ?? ['status'=>200,'body'=>$content];
        if($method==='GET' && $redirect!==null && $url===($redirect['location']??null))return $redirect['next']??['status'=>200,'body'=>$content];
        if($method==='GET' && $url===$download)return ['status'=>200,'body'=>$content];
        throw new LogicException('Unexpected fixture request');
    };
}
$valid=['https://example.sharepoint.com/path?sig=fixture-private','https://example-my.sharepoint.com/path?sig=fixture-private','https://region.sharepoint.com/path?sig=fixture-private','https://b0mpua-by3301.files.1drv.com/path?sig=fixture-private','https://privatecdn.sharepointonline.com/path?sig=fixture-private','https://media.svc.ms/path?sig=fixture-private','https://example.sharepoint.com:443/path?sig=fixture-private'];
$invalid=['https://example.sharepoint.com.evil.test/path?sig=fixture-private','https://evilfiles.1drv.com/path?sig=fixture-private','https://files.1drv.com.evil.test/path?sig=fixture-private','http://example.sharepoint.com/path','https://example.sharepoint.com:444/path','https://user@example.sharepoint.com/path','https://example.sharepoint.com/path#fragment','https://example.sharepoint.com\\@evil.test/path','https://127.0.0.1/path','https://169.254.169.254/path','https://graph.microsoft.com.evil.test/path','https://example.sharepoint.com/path with space'];
$doc=['storage_provider'=>'sharepoint','storage_drive_id'=>$config['drive_id'],'storage_item_id'=>'file-id','file_size'=>4,'mime_type'=>'application/pdf','etag'=>'"tag"'];
$unused=static function(){throw new LogicException('Unexpected R2 call');};
foreach($valid as $url){
    $calls=[];$c=new SharePointStorageClient($config,hostFixture($config,$url,$calls));$result=$c->checkWriteRoundTrip();
    expectHost($result['sha256_verified']&&$result['cleanup_verified'],'Probe succeeds for '.parse_url($url,PHP_URL_HOST));
    $download=array_values(array_filter($calls,fn($call)=>$call[1]===$url));expectHost(count($download)===1&&$download[0][2]===[],'No Graph bearer sent to storage endpoint');
    $transfers=[];$engine=new DocumentStorageProviderService($c,$unused,$unused,static function($m,$u,$h,$f,$s)use(&$transfers){$transfers[]=[$u,$h];fwrite($f,'test');return 200;});
    $f=tmpfile();$engine->downloadToStream($doc,$f);expectHost(stream_get_contents($f)==='test'&&$transfers===[[$url,[]]],'Regular and audit streaming use same approved endpoint without Graph bearer');fclose($f);
}
$hostParser=new ReflectionMethod(SharePointStorageClient::class,'transferHost');
foreach($invalid as $url){
    $calls=[];$c=new SharePointStorageClient($config,hostFixture($config,$url,$calls));
    if($hostParser->invoke(null,$url)===null){
        $result=$c->checkWriteRoundTrip();
        expectHost($result['sha256_verified']&&$result['cleanup_verified'],'Malformed metadata is ignored; canonical Graph download succeeds');
        expectHost(count(array_filter($calls,fn($call)=>$call[1]===$url))===0,'Unsafe metadata URL never contacted');
        $meta=$c->fileMetadata($config['drive_id'],'file-id',true);
        expectHost($meta['download_url']==='https://graph.microsoft.com/v1.0/drives/b%21test-drive/items/file-id/content','Document read replaces malformed metadata with canonical content endpoint');
    }else{
        try{$c->checkWriteRoundTrip();throw new LogicException('Expected rejection');}catch(SharePointWriteProbeException $e){expectHost($e->stage==='download'&&!$e->cleanupUnconfirmed&&str_contains($e->getMessage(),'outside')&&!str_contains($e->getMessage(),'fixture-private')&&!str_contains($e->getMessage(),'https://'),'Probe blocks unapproved hostname and cleans up');}
        expectHost(count(array_filter($calls,fn($call)=>$call[1]===$url))===0,'Unapproved hostname never contacted');
        try{$c->fileMetadata($config['drive_id'],'file-id',true);throw new LogicException('Expected rejection');}catch(SharePointTransferHostException $e){expectHost(!str_contains($e->getMessage(),'fixture-private'),'Document read also blocks unapproved hostname');}
    }
}
$graphUrl='https://graph.microsoft.com/beta/drives/b!test-drive/items/new-item/contentStream';
$calls=[];$c=new SharePointStorageClient($config,hostFixture($config,$graphUrl,$calls));$result=$c->checkWriteRoundTrip();
$canonical='https://graph.microsoft.com/v1.0/drives/b%21test-drive/items/new-item/content';
expectHost($result['sha256_verified']&&count(array_filter($calls,fn($call)=>$call[1]===$canonical&&$call[2]===['Authorization: Bearer fixture-bearer']))===1,'Graph URL uses authenticated stable canonical content endpoint');
expectHost(count(array_filter($calls,fn($call)=>$call[1]===$graphUrl))===0,'Returned arbitrary Graph path is never requested directly');
$transfers=[];$engine=new DocumentStorageProviderService($c,$unused,$unused,static function($m,$u,$h,$f,$s)use(&$transfers){$transfers[]=[$u,$h];fwrite($f,'test');return 200;});
$f=tmpfile();$engine->downloadToStream($doc,$f);expectHost(stream_get_contents($f)==='test'&&$transfers===[['https://graph.microsoft.com/v1.0/drives/b%21test-drive/items/file-id/content',['Authorization: Bearer fixture-bearer']]],'Authenticated Graph streaming is bound to stored drive and item');fclose($f);
try{$c->downloadHeaders('https://graph.microsoft.com/v1.0/me',$config['drive_id'],'file-id');throw new LogicException('Expected rejection');}catch(SharePointTransferHostException $e){expectHost(true,'Unrelated Graph endpoints cannot receive token through transfer helper');}
// Exercise the upload-session policy independently of transfer I/O.
$validate=new ReflectionMethod(SharePointStorageClient::class,'assertTransferUrl');
foreach(['https://example.sharepoint.com/up','https://sn3302.up.1drv.com/up/session'] as $url){$validate->invoke($c,$url,false);expectHost(true,'Approved upload-session host');}
foreach(['https://evil.test/up','https://sn3302.up.1drv.com.evil.test/up','https://b0mpua.files.1drv.com/up','https://graph.microsoft.com/v1.0/me'] as $url){try{$validate->invoke($c,$url,false);throw new LogicException('Expected rejection');}catch(SharePointTransferHostException $e){expectHost(true,'Unapproved upload-session host rejected');}}
// Missing, null, or non-string annotation (and malformed metadata) must not prevent use of Graph /content.
$redirectUrl='https://example.sharepoint.com/download?token=fixture-private';
$canonicalFile='https://graph.microsoft.com/v1.0/drives/b%21test-drive/items/file-id/content';
foreach(['',null,[], 'https://example.sharepoint.com/path with spaces'] as $annotation){
    $calls=[];$c=new SharePointStorageClient($config,hostFixture($config,$annotation,$calls,['status'=>302,'body'=>'','location'=>$redirectUrl]));
    $result=$c->checkWriteRoundTrip();
    expectHost($result['sha256_verified']&&$result['cleanup_verified'],'Missing or unusable annotation falls back to Graph and verifies bytes');
    expectHost(count(array_filter($calls,fn($call)=>$call[1]===$canonical&&$call[2]===['Authorization: Bearer fixture-bearer']))===1,'Fallback sends token only to canonical Graph endpoint');
    expectHost(count(array_filter($calls,fn($call)=>$call[1]===$redirectUrl&&$call[2]===[]))===1,'Redirect target receives no authorization header');
    $transfers=[];
    $engine=new DocumentStorageProviderService($c,$unused,$unused,static function($m,$u,$h,$f,$s)use(&$transfers,$canonicalFile,$redirectUrl){$transfers[]=[$u,$h];if($u===$canonicalFile){fwrite($f,'redirect-body');return ['status'=>302,'location'=>$redirectUrl];}fwrite($f,'test');return 200;});
    $f=tmpfile();$engine->downloadToStream($doc,$f);
    expectHost(stream_get_contents($f)==='test'&&$transfers===[[$canonicalFile,['Authorization: Bearer fixture-bearer']],[$redirectUrl,[]]],'Streaming follows validated redirect with clean file and no bearer token');fclose($f);
}
// Graph's redirect target is validated separately; failure must preserve conditional deletion and never leak the signed URL.
foreach([
    [null,'without a download Location'],
    ['https://evil.test/file?token=fixture-private','Host: evil.test.'],
    ['https://example.sharepoint.com.evil.test/file?token=fixture-private','Host: example.sharepoint.com.evil.test.'],
    ['http://example.sharepoint.com/file?token=fixture-private','malformed download Location'],
    ['https://127.0.0.1/file?token=fixture-private','malformed download Location'],
    ['https://graph.microsoft.com/v1.0/me','Host: graph.microsoft.com.'],
    ['https://user@example.sharepoint.com/file?token=fixture-private','malformed download Location'],
] as [$location,$reason]){
    $calls=[];$c=new SharePointStorageClient($config,hostFixture($config,'',$calls,['status'=>302,'body'=>'','location'=>$location]));
    try{$c->checkWriteRoundTrip();throw new LogicException('Expected redirect rejection');}catch(SharePointWriteProbeException $e){expectHost($e->stage==='download'&&!$e->cleanupUnconfirmed&&str_contains($e->getMessage(),$reason)&&!str_contains($e->getMessage(),'fixture-private')&&!str_contains($e->getMessage(),'https://'),'Rejected redirect provides safe diagnostic and cleans up');}
    expectHost($location===null||count(array_filter($calls,fn($call)=>$call[1]===$location))===0,'Unsafe redirect target not contacted');
    $transfers=[];$engine=new DocumentStorageProviderService($c,$unused,$unused,static function($m,$u,$h,$f,$s)use(&$transfers,$location){$transfers[]=[$u,$h];return ['status'=>302,'location'=>$location];});
    $f=tmpfile();try{$engine->downloadToStream($doc,$f);throw new LogicException('Expected streaming rejection');}catch(RuntimeException $e){expectHost(count($transfers)===1&&fstat($f)['size']===0,'Streaming blocks unsafe redirect and clears staged file');}fclose($f);
}
$calls=[];$c=new SharePointStorageClient($config,hostFixture($config,'',$calls,['status'=>302,'body'=>'','location'=>$redirectUrl,'next'=>['status'=>302,'body'=>'','location'=>'https://evil.test/file']]));
try{$c->checkWriteRoundTrip();throw new LogicException('Expected chain rejection');}catch(SharePointWriteProbeException $e){expectHost(str_contains($e->getMessage(),'additional redirect')&&!$e->cleanupUnconfirmed,'Second redirect rejected and test file cleaned up');}
expectHost(count(array_filter($calls,fn($call)=>$call[1]==='https://evil.test/file'))===0,'Additional redirect never followed');
$transfers=[];$engine=new DocumentStorageProviderService($c,$unused,$unused,static function($m,$u,$h,$f,$s)use(&$transfers,$canonicalFile,$redirectUrl){$transfers[]=[$u,$h];return ['status'=>302,'location'=>$u===$canonicalFile?$redirectUrl:'https://evil.test/file'];});
$f=tmpfile();try{$engine->downloadToStream($doc,$f);throw new LogicException('Expected chain rejection');}catch(RuntimeException $e){expectHost(count($transfers)===2&&$transfers[1][1]===[]&&fstat($f)['size']===0,'Streaming blocks second redirect and clears file');}fclose($f);
// Direct signed URLs and R2 remain non-redirecting.
$calls=[];$c=new SharePointStorageClient($config,hostFixture($config,$redirectUrl,$calls));
$transfers=[];$engine=new DocumentStorageProviderService($c,$unused,$unused,static function($m,$u,$h,$f,$s)use(&$transfers){$transfers[]=[$u,$h];return ['status'=>302,'location'=>'https://example.sharepoint.com/elsewhere'];});
$f=tmpfile();try{$engine->downloadToStream($doc,$f);throw new LogicException('Expected direct redirect rejection');}catch(RuntimeException $e){expectHost(count($transfers)===1&&fstat($f)['size']===0,'Direct signed download is not allowed to redirect');}fclose($f);
$transfers=[];$engine=new DocumentStorageProviderService(null,static fn()=>['url'=>'https://r2.example.test/signed'],static fn()=>['size'=>4,'content_type'=>'application/pdf','etag'=>'abc'],static function($m,$u,$h,$f,$s)use(&$transfers){$transfers[]=[$u,$h];return ['status'=>302,'location'=>'https://example.sharepoint.com/elsewhere'];});
$f=tmpfile();try{$engine->downloadToStream(['storage_key'=>'test.pdf','file_size'=>4,'mime_type'=>'application/pdf','etag'=>'abc'],$f);throw new LogicException('Expected R2 redirect rejection');}catch(RuntimeException $e){expectHost(count($transfers)===1&&fstat($f)['size']===0,'R2 does not follow SharePoint redirect handling');}fclose($f);
echo "$n transfer host regression checks passed (mocked Graph and storage; no live tenant).\n";
