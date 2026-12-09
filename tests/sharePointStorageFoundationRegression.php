<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/sharePointStorageService.php';

$count = 0;
function check(bool $ok, string $label): void {
    global $count;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    ++$count; echo 'PASS: ' . $label . PHP_EOL;
}
function rejects(callable $fn, string $message = ''): bool {
    try { $fn(); } catch (RuntimeException $e) { return $message === '' || str_contains($e->getMessage(), $message); }
    return false;
}
$config = [
    'tenant_id'=>'11111111-1111-1111-1111-111111111111', 'client_id'=>'22222222-2222-2222-2222-222222222222',
    'client_secret'=>'fake-secret&=', 'site_url'=>'https://example.sharepoint.com/sites/Storage',
    'site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444',
    'drive_id'=>'b!fake_drive', 'root_folder'=>'Private files/2026', 'secret_expires'=>'2099-12-31',
];
check(SharePointStorageClient::validateConfig($config)['host'] === 'example.sharepoint.com', 'Valid configuration');
check(SharePointStorageClient::encodePath('Private files/a#b%') === 'Private%20files/a%23b%25', 'Path segments are encoded independently');
foreach (['../file','a//b','a\\b','a/..','a/ bad','a/x?','a/x:'] as $bad) check(rejects(fn()=>SharePointStorageClient::encodePath($bad)), 'Invalid path rejected: ' . $bad);
foreach (['https://example.sharepoint.com.evil.test/sites/Storage','http://example.sharepoint.com/sites/Storage','https://evil@example.sharepoint.com/sites/Storage','https://example.sharepoint.com:444/sites/Storage'] as $bad) {
    check(rejects(fn()=>new SharePointStorageClient(array_replace($config,['site_url'=>$bad]))), 'Invalid site URL rejected');
}
check(rejects(fn()=>new SharePointStorageClient(array_replace($config,['secret_expires'=>'2000-01-01']))), 'Expired client secret rejected');
check(rejects(fn()=>new SharePointStorageClient(array_replace($config,['client_secret'=>'']))), 'Missing secret rejected');
check(rejects(fn()=>new SharePointStorageClient(array_replace($config,['site_id'=>str_replace('example','wrong',$config['site_id'])]))), 'Site ID/URL mismatch rejected');

function fixture(array $config, string $mode, array &$calls): Closure {
    $content = ''; $name = '';
    return function (string $method, string $url, array $headers, ?string $body, int $max) use ($config,$mode,&$calls,&$content,&$name): array {
        $calls[] = [$method,$url,$headers,$body,$max];
        $json = fn(array $data, int $status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
        if (str_starts_with($url,'https://login.microsoftonline.com/')) return $json(['access_token'=>'fake-token','token_type'=>'Bearer','expires_in'=>3600]);
        if (str_starts_with($url,'https://example.sharepoint.com/')) return ['status'=>200,'body'=>$mode==='corrupt'?str_repeat('X',strlen($content)):$content];
        if ($method === 'DELETE') return ['status'=>$mode==='delete-fail'?412:204,'body'=>''];
        if ($method === 'PUT') {
            preg_match('~:/([^/]+):/content$~',$url,$m); $name=rawurldecode($m[1]); $content=$body;
            return $json(['id'=>'created-id','name'=>$name,'eTag'=>'"probe-etag"'],201);
        }
        if (str_contains($url,'/items/created-id?')) return $json(['id'=>'created-id','name'=>$name,'size'=>strlen($content),'file'=>[],'eTag'=>'"probe-etag"','@microsoft.graph.downloadUrl'=>$mode==='bad-download'?'https://evil.test/file':'https://example.sharepoint.com/signed-probe?secret=hidden']);
        if (str_contains($url,'/drives?')) {
            if ($mode==='wrong-drive') return $json(['value'=>[]]);
            if ($mode==='bad-next') return $json(['value'=>[],'@odata.nextLink'=>'https://evil.test/steal']);
            if (!str_contains($url,'skiptoken')) return $json(['value'=>[],'@odata.nextLink'=>$url.'&skiptoken=1']);
            return $json(['value'=>[['id'=>$config['drive_id'],'name'=>'Storage','driveType'=>'documentLibrary']]]);
        }
        if (str_contains($url,'/root:/Private%20files/2026?')) return $json(['id'=>'folder-id','name'=>'2026','folder'=>[]]);
        if (str_contains($url,'/sites/')) {
            if ($mode==='forbidden') return $json(['secret'=>'fake-secret&='],403);
            return $json(['id'=>$config['site_id'],'webUrl'=>$config['site_url']]);
        }
        throw new RuntimeException('Unexpected fixture request');
    };
}
$calls=[]; $client=new SharePointStorageClient($config,fixture($config,'normal',$calls));
$result=$client->checkConnection();
check($result['folder_verified'] && $result['library_name']==='Storage','Read-only check validates selected site, paginated library and root folder');
check(count(array_filter($calls,fn($c)=>$c[0]==='PUT'||$c[0]==='DELETE'))===0,'Read-only check has no storage writes');
parse_str($calls[0][3],$form);
check($form['grant_type']==='client_credentials' && $form['scope']==='https://graph.microsoft.com/.default' && $form['client_secret']==='fake-secret&=', 'Correct client credentials flow with encoded secret');
check(count(array_filter($calls,fn($c)=>str_contains($c[1],'login.microsoftonline.com')))===1,'Reuses token within request');
$calls=[]; $client=new SharePointStorageClient($config,fixture($config,'normal',$calls));
$result=$client->checkWriteRoundTrip();
check($result['upload_verified'] && $result['sha256_verified'] && $result['cleanup_verified'], 'Write/read/hash/delete test succeeds');
$download=array_values(array_filter($calls,fn($c)=>str_starts_with($c[1],'https://example.sharepoint.com/')))[0];
check($download[2]===[],'Does not send Graph bearer token to preauthenticated download host');
$delete=end($calls);
check($delete[0]==='DELETE' && in_array('If-Match: "probe-etag"',$delete[2],true),'Cleanup uses original item ID and ETag');
foreach (['wrong-drive'=>'not found','bad-next'=>'pagination','forbidden'=>'HTTP 403','corrupt'=>'integrity','bad-download'=>'outside','delete-fail'=>'cleanup failed'] as $mode=>$message) {
    $calls=[]; $client=new SharePointStorageClient($config,fixture($config,$mode,$calls));
    check(rejects(fn()=> $client->checkWriteRoundTrip(),$message),'Failure handled: '.$mode);
    if (in_array($mode,['corrupt','bad-download'],true)) check(end($calls)[0]==='DELETE','Failed read still cleans up probe');
    if ($mode==='bad-next'||$mode==='bad-download') check(count(array_filter($calls,fn($c)=>str_contains($c[1],'evil.test')))===0,'Untrusted URL not contacted');
}
$sql=file_get_contents(__DIR__.'/../database/20261203_document_storage_provider_foundation.sql');
check(substr_count($sql,"DEFAULT ''r2''")===2 && str_contains($sql,"VALUES (1, 'r2')"),'Existing rows and future legacy inserts remain R2');
check(!preg_match('/\b(DELETE FROM|DROP TABLE|TRUNCATE TABLE)\b/i',$sql),'Migration has no destructive DDL or DML');
echo "$count checks passed (mocked Graph and static SQL; no live tenant or MySQL connection).\n";
