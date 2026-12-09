<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/documentStorageProviderService.php';

$n=0;
function check(bool $ok, string $label): void { global $n; if (!$ok) throw new RuntimeException('FAIL: '.$label); ++$n; echo "PASS: $label\n"; }
function rejects(callable $fn, string $fragment=''): bool { try { $fn(); } catch (Throwable $e) { return $fragment === '' || str_contains($e->getMessage(),$fragment); } return false; }
$config=['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'test-secret','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!test-drive','root_folder'=>'Private','secret_expires'=>'2099-12-31'];
$key='acctlab/2026/supplier_fund_request/123/aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa/v1/bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb.pdf';
$doc=['storage_provider'=>'sharepoint','storage_key'=>$key,'storage_drive_id'=>$config['drive_id'],'storage_item_id'=>'file-id','file_size'=>4,'mime_type'=>'application/pdf','etag'=>'"{item},1"','status'=>'ACTIVE'];
$legacy=['storage_key'=>'procurement/2026/old.pdf','file_size'=>4,'mime_type'=>'application/pdf','etag'=>'abc123','status'=>'ACTIVE'];
check(DocumentStorageProviderService::providerForDocument($legacy)==='r2','Legacy row uses R2');
check(DocumentStorageProviderService::providerForDocument($doc)==='sharepoint','Recorded SharePoint provider wins');
foreach (['',null,'cloudflare','R2','unknown'] as $bad) check(rejects(fn()=>DocumentStorageProviderService::providerForDocument(['storage_provider'=>$bad]),'Unknown'),'Invalid provider fails closed');
check(DocumentStorageProviderService::newSharePointKey($key)===$key,'Canonical Account key supported');
check(DocumentStorageProviderService::newSharePointKey(str_replace('acctlab/','procurement/',$key))===str_replace('acctlab/','procurement/',$key),'Canonical Procurement key supported');
foreach (['../file.pdf','acctlab/2026/file.pdf',str_replace('/123/','/0/',$key),str_replace('/v1/','/v0/',$key)] as $bad) check(rejects(fn()=>DocumentStorageProviderService::newSharePointKey($bad),'canonical'),'Noncanonical upload key rejected');

function graphFixture(array $doc, array &$calls, string $mode='normal'): Closure {
    $offset=0; $count=0; $folder=0;
    return function(string $method,string $url,array $headers,?string $body,int $max) use ($doc,&$calls,$mode,&$offset,&$count,&$folder): array {
        $calls[]=['method'=>$method,'url'=>$url,'headers'=>$headers,'body'=>$method==='PUT'?strlen($body??''):$body];
        $json=static fn(array $data,int $status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
        $meta=static fn(int $size,string $etag)=>['id'=>'file-id','name'=>basename($doc['storage_key']),'size'=>$size,'file'=>['mimeType'=>'application/pdf'],'eTag'=>$etag,'parentReference'=>['driveId'=>$doc['storage_drive_id']]];
        if (str_contains($url,'login.microsoftonline.com')) return $json(['access_token'=>'fake-token','token_type'=>'Bearer','expires_in'=>3600]);
        if ($method==='PUT' && str_contains($url,'example.sharepoint.com')) {
            $range=array_values(array_filter($headers,fn($h)=>str_starts_with($h,'Content-Range:')))[0]??'';
            if (!preg_match('/bytes (\d+)-(\d+)\/(\d+)/',$range,$m) || (int)$m[1]!==$offset || strlen($body)!==(int)$m[2]-(int)$m[1]+1) throw new RuntimeException('Invalid range');
            $offset+=(int)strlen($body);
            if ($offset<(int)$m[3]) return $json(['nextExpectedRanges'=>[$mode==='bad-range'?'1-':$offset.'-']],202);
            if ($mode==='conflict') return $json(['error'=>[]],409);
            return $json($meta($offset,$doc['etag']),201);
        }
        if (str_contains($url,'/root:/Private?')) return $json(['id'=>'root-id','folder'=>[]]);
        if ($method==='GET' && str_contains($url,'?$select=id,name,folder')) return $json([],404);
        if ($method==='POST' && str_ends_with($url,'/children')) {
            $payload=json_decode($body,true); return $json(['id'=>'folder-'.(++$folder),'name'=>$payload['name'],'folder'=>[]],201);
        }
        if ($method==='POST' && str_ends_with($url,'/createUploadSession')) return $json(['uploadUrl'=>$mode==='bad-upload-url'?'https://evil.test/steal':'https://example.sharepoint.com/upload?secret=private']);
        if ($method==='GET' && str_contains($url,'/items/file-id?')) {
            ++$count;
            if ($mode==='missing') return $json([],404);
            $m=$meta($mode==='size'?5:4,$mode==='etag'||($mode==='changed'&&$count>1)?'"changed"':$doc['etag']);
            if ($mode==='folder') {unset($m['file']);$m['folder']=[];}
            if ($mode==='mime') $m['file']['mimeType']='image/png';
            if ($mode==='wrong-drive') $m['parentReference']['driveId']='other';
            $m['@microsoft.graph.downloadUrl']=$mode==='bad-url'?'https://evil.test/file':'https://example.sharepoint.com/read?secret=private';
            return $json($m);
        }
        if ($method==='DELETE' && str_contains($url,'/items/file-id')) return ['status'=>$mode==='delete-failed'?412:204,'body'=>''];
        throw new RuntimeException('Unexpected mock call');
    };
}
$signs=[];$heads=[];$transfers=[];
$sign=function($method,$key,$ttl,$mime=null) use (&$signs){$signs[]=[$method,$key,$ttl,$mime];return ['url'=>'https://r2.example.test/object?signature=private','expires_in'=>$ttl,'expires_at'=>'2099-01-01','required_headers'=>$mime?['Content-Type'=>$mime]:[]];};
$head=function($key,$missing) use (&$heads){$heads[]=[$key,$missing];return ['size'=>4,'content_type'=>'application/pdf','etag'=>'abc123'];};
$transfer=function($method,$url,$headers,$target,$max) use (&$transfers){$transfers[]=[$method,$url,$headers,$max];if ($method==='GET') fwrite($target,'test');return $method==='GET'?200:204;};
$calls=[];$client=new SharePointStorageClient($config,graphFixture($doc,$calls));$engine=new DocumentStorageProviderService($client,$sign,$head,$transfer);
$intent=$engine->prepareR2Upload($legacy['storage_key'],'application/pdf',600);
check($intent['storage_provider']==='r2'&&$intent['storage_item_id']===null&&$signs[0][0]==='PUT'&&$signs[0][3]==='application/pdf','R2 signed upload retained');
check($engine->verify($legacy)['etag']==='abc123'&&count($calls)===0,'Legacy verification never touches SharePoint');
check($engine->prepareRead($legacy)['provider']==='r2','R2 reads retain signed URL');
$r=$engine->prepareRead($doc);check($r['provider']==='sharepoint'&&$r['expires_at']===null&&!isset($r['metadata']['download_url']),'SharePoint read descriptor does not invent expiry or duplicate URL');
check(count($heads)===2,'SharePoint reads never invoke R2');
$f=tmpfile();$engine->downloadToStream($doc,$f);check(stream_get_contents($f)==='test'&&end($transfers)[2]===[],'SharePoint bytes retrieved without bearer token');fclose($f);
$f=tmpfile();$engine->downloadToStream($legacy,$f);check(stream_get_contents($f)==='test'&&end($transfers)[2]===['If-Match: "abc123"'],'R2 download preserves ETag condition');fclose($f);
check(rejects(fn()=>$engine->verify(array_replace($legacy,['file_size'=>3])),'size'),'R2 size mismatch fails');
check(rejects(fn()=>$engine->verify(array_replace($legacy,['etag'=>'old'])),'ETag'),'R2 ETag mismatch fails');
check(rejects(fn()=>$engine->verify(array_replace($doc,['storage_drive_id'=>'other'])),'different'),'Wrong SharePoint drive rejected');
check(rejects(fn()=>$engine->verify(array_replace($doc,['storage_item_id'=>'../bad'])),'item ID'),'Unsafe item ID rejected');
check(rejects(fn()=>$engine->verify(array_replace($doc,['storage_item_id'=>null])),'item ID'),'Missing SharePoint ID never falls back to R2');
foreach (['size'=>'size','etag'=>'ETag','mime'=>'type','folder'=>'metadata','wrong-drive'=>'metadata','missing'=>'404','bad-url'=>'outside'] as $mode=>$message) {
    $calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls,$mode)),$sign,$head,$transfer);
    check(rejects(fn()=>$e->prepareRead($doc),$message),'SharePoint failure rejected: '.$mode);
    check(count(array_filter($calls,fn($c)=>str_contains($c['url'],'evil.test')))===0,'No untrusted URL contacted: '.$mode);
}
$calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls,'changed')),$sign,$head,$transfer);$f=tmpfile();
check(rejects(fn()=>$e->downloadToStream($doc,$f),'ETag')&&fstat($f)['size']===0,'Changed SharePoint file truncates temporary output');fclose($f);
$short=static function($method,$url,$headers,$target,$max){fwrite($target,'x');return 200;};$e=new DocumentStorageProviderService(null,$sign,$head,$short);$f=tmpfile();check(rejects(fn()=>$e->downloadToStream($legacy,$f),'size')&&fstat($f)['size']===0,'Short download is discarded');fclose($f);
check(rejects(fn()=>$engine->cleanup($doc),'Only failed'),'Active document cannot be physically deleted');
check(rejects(fn()=>$engine->cleanup(array_replace($doc,['status'=>'SUPERSEDED'])),'Only failed'),'Previous version cannot be physically deleted');
$calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls)),$sign,$head,$transfer);$e->cleanup(array_replace($doc,['status'=>'FAILED']));$last=end($calls);
check($last['method']==='DELETE'&&in_array('If-Match: '.$doc['etag'],$last['headers'],true),'SharePoint cleanup uses conditional deletion by ID');
$engine->cleanup(array_replace($legacy,['status'=>'PENDING_UPLOAD']));check(end($signs)[0]==='DELETE'&&end($transfers)[0]==='DELETE','R2 pending cleanup uses existing signer');
$calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls,'etag')),$sign,$head,$transfer);check(rejects(fn()=>$e->cleanup(array_replace($doc,['status'=>'FAILED'])),'changed')&&count(array_filter($calls,fn($c)=>$c['method']==='DELETE'))===0,'Changed SharePoint item is not deleted');
$calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls,'missing')),$sign,$head,$transfer);$e->cleanup(array_replace($doc,['status'=>'FAILED']));check(count(array_filter($calls,fn($c)=>$c['method']==='DELETE'))===0,'Missing SharePoint item cleanup idempotent');
$path=tempnam(sys_get_temp_dir(),'sp-regression-');$size=5*1048576+17;file_put_contents($path,str_repeat('A',$size));
try {
    $calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls)),$sign,$head,$transfer);$stored=$e->uploadSharePoint($key,$path,$size);
    check($stored['storage_provider']==='sharepoint'&&$stored['storage_item_id']==='file-id'&&$stored['size']===$size,'Chunked SharePoint upload returns durable identity');
    $folders=array_values(array_filter($calls,fn($c)=>str_ends_with($c['url'],'/children')));check(count($folders)===6,'Creates canonical folder hierarchy');
    check(json_decode($folders[0]['body'],true)['@microsoft.graph.conflictBehavior']==='fail','Folder creation does not rename conflicts');
    $sessions=array_values(array_filter($calls,fn($c)=>str_ends_with($c['url'],'/createUploadSession')));check(json_decode($sessions[0]['body'],true)['item']['@microsoft.graph.conflictBehavior']==='fail','Upload session refuses overwrite');
    $puts=array_values(array_filter($calls,fn($c)=>$c['method']==='PUT'));check(count($puts)===2&&$puts[0]['body']===5*1048576&&$puts[1]['body']===17,'5 MiB aligned chunk and last fragment');
    check(!str_contains(implode(' ',$puts[0]['headers']),'Authorization'),'Upload URL never receives Graph bearer');
    check(rejects(fn()=>$e->uploadSharePoint($key,$path,$size-1),'size'),'Reject mismatched local upload size');
    foreach (['bad-upload-url'=>'outside','bad-range'=>'byte range','conflict'=>'409'] as $mode=>$message) {
        $calls=[];$e=new DocumentStorageProviderService(new SharePointStorageClient($config,graphFixture($doc,$calls,$mode)),$sign,$head,$transfer);
        check(rejects(fn()=>$e->uploadSharePoint($key,$path,$size),$message),'Upload failure rejected: '.$mode);
        check(count(array_filter($calls,fn($c)=>str_contains($c['url'],'evil.test')))===0,'No untrusted upload URL contacted: '.$mode);
    }
} finally { unlink($path); }
echo "$n checks passed (mocked Graph and R2; no live storage or SQL).\n";
