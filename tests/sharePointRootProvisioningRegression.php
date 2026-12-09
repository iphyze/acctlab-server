<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/sharePointStorageService.php';
$config=['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'fixture-secret','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!drive','root_folder'=>'Documents/Production'];
$n=0;
function checkRoot(bool $ok,string $label):void {global $n;if(!$ok)throw new LogicException('FAIL: '.$label);++$n;echo "PASS: $label\n";}
function rootFixture(array $config,array &$folders,array &$calls,string $mode='normal'): Closure {
    $name='';$content='';
    return function($method,$url,$headers,$body,$max) use ($config,&$folders,&$calls,$mode,&$name,&$content) {
        $calls[]=[$method,$url,$body,$headers];
        $json=static fn($data,$status=200)=>['status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR)];
        $error=static fn($status)=>$json(['error'=>['message'=>'fixture-secret']],$status);
        $folder=static fn($path,$id)=>['id'=>$id,'name'=>basename($path),'folder'=>[]];
        if(str_contains($url,'login.microsoftonline.com'))return $json(['access_token'=>'fixture-token','token_type'=>'Bearer','expires_in'=>3600]);
        if(str_starts_with($url,'https://example.sharepoint.com/'))return ['status'=>200,'body'=>$content];
        if(str_contains($url,'/sites/')&&!str_contains($url,'/drives?'))return $mode==='site404'?$error(404):$json(['id'=>$config['site_id'],'webUrl'=>$config['site_url']]);
        if(str_contains($url,'/drives?'))return $json(['value'=>$mode==='wrongdrive'?[]:[['id'=>$config['drive_id'],'name'=>'Storage','driveType'=>'documentLibrary']]]);
        if($method==='GET'&&str_contains($url,'/root?'))return $json(['id'=>'root-id','folder'=>[]]);
        if($method==='GET'&&preg_match('~/root:/([^?]+)\?~',$url,$m)) {
            if($mode==='root403')return $error(403);
            if($mode==='root429')return $error(429);
            $path=rawurldecode($m[1]);
            return isset($folders[$path])?$json($folder($path,$folders[$path])):$error(404);
        }
        if($method==='GET'&&preg_match('~/items/([^/]+):/([^?]+)\?~',$url,$m)) {
            $parent=$m[1]==='root-id'?'':array_search($m[1],$folders,true);
            if($parent===false)throw new LogicException('Unknown parent');
            $path=ltrim($parent.'/'.rawurldecode($m[2]),'/');
            if($mode==='filecollision'&&$path==='Documents/Production')return $json(['id'=>'file-id','name'=>'Production','file'=>[]]);
            return isset($folders[$path])?$json($folder($path,$folders[$path])):$error(404);
        }
        if($method==='POST'&&preg_match('~/items/([^/]+)/children$~',$url,$m)) {
            $parent=$m[1]==='root-id'?'':array_search($m[1],$folders,true);
            if($parent===false)throw new LogicException('Unknown parent');
            $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
            if($data['@microsoft.graph.conflictBehavior']!=='fail'||!array_key_exists('folder',$data))throw new LogicException('Unsafe creation request');
            $path=ltrim($parent.'/'.$data['name'],'/');
            if($mode==='create403')return $error(403);
            if($mode==='conflictfile')return $error(409);
            $folders[$path]='folder-'.count($folders);
            return $mode==='race'?$error(409):$json($folder($path,$folders[$path]),201);
        }
        if($method==='PUT'){
            preg_match('~/items/([^/]+):/([^/]+):/content$~',$url,$m);
            if(($folders[$config['root_folder']]??'root-id')!==$m[1])throw new LogicException('Probe outside selected root');
            $name=rawurldecode($m[2]);$content=$body;return $json(['id'=>'test-id','name'=>$name,'eTag'=>'"probe"'],201);
        }
        if($method==='GET'&&str_contains($url,'/items/test-id?'))return $json(['id'=>'test-id','name'=>$name,'size'=>strlen($content),'file'=>[],'@microsoft.graph.downloadUrl'=>'https://example.sharepoint.com/probe']);
        if($method==='DELETE'&&str_ends_with($url,'/items/test-id'))return ['status'=>204,'body'=>''];
        throw new LogicException('Unexpected fixture request');
    };
}
function mutations(array $calls):array {return array_values(array_filter($calls,fn($c)=>in_array($c[0],['POST','PUT','DELETE'],true)&&!str_contains($c[1],'login.microsoftonline.com')));}
foreach ([['Documents'=>'parent-id'],[],['Documents'=>'parent-id','Documents/Production'=>'existing-id']] as $i=>$folders) {
    $calls=[];$client=new SharePointStorageClient($config,rootFixture($config,$folders,$calls));
    $result=$client->checkWriteRoundTrip();
    checkRoot($result['root_folders_created']===[1,2,0][$i],"Expected missing folder count ($i)");
    checkRoot($result['sha256_verified']&&$result['cleanup_verified'],"Complete round trip succeeds ($i)");
    checkRoot(array_column(mutations($calls),0)===array_merge(array_fill(0,[1,2,0][$i],'POST'),['PUT','DELETE']),"Only necessary folders and probe are written ($i)");
    checkRoot(isset($folders['Documents/Production']),"Configured root is retained ($i)");
    $calls=[];$result=$client->checkWriteRoundTrip();
    checkRoot($result['root_folders_created']===0&&array_column(mutations($calls),0)===['PUT','DELETE'],"Repeat test reuses folders ($i)");
}
$folders=['Documents'=>'parent-id'];$calls=[];$client=new SharePointStorageClient($config,rootFixture($config,$folders,$calls));
try{$client->checkConnection();throw new LogicException('Expected missing root');}catch(RuntimeException $e){checkRoot($e->getCode()===404&&mutations($calls)===[],'Read-only diagnostic never creates folders');}
foreach(['site404','wrongdrive','root403','root429','filecollision','create403','conflictfile'] as $mode){
    $folders=['Documents'=>'parent-id'];$calls=[];$client=new SharePointStorageClient($config,rootFixture($config,$folders,$calls,$mode));
    try{$client->checkWriteRoundTrip();throw new LogicException('Expected failure');}catch(SharePointWriteProbeException $e){
        checkRoot($e->stage===(in_array($mode,['site404','wrongdrive'])?'connection':'root'),"$mode reports correct stage");
        checkRoot(!str_contains($e->getMessage(),'fixture-secret')&&!$e->cleanupUnconfirmed,"$mode diagnostic safe; no test file to clean");
        checkRoot(array_column(mutations($calls),0)===(in_array($mode,['create403','conflictfile'])?['POST']:[]),"$mode never starts probe or overwrites existing items");
    }
}
$folders=['Documents'=>'parent-id'];$calls=[];$client=new SharePointStorageClient($config,rootFixture($config,$folders,$calls,'race'));$result=$client->checkWriteRoundTrip();
checkRoot($result['root_folders_created']===0&&$result['cleanup_verified'],'Concurrent creation reuses folder after 409');
$local=$config;$local['root_folder']='Documents/Local';$folders=['Documents'=>'parent-id','Documents/Production'=>'prod-id'];$calls=[];$client=new SharePointStorageClient($local,rootFixture($local,$folders,$calls));$result=$client->checkWriteRoundTrip();
checkRoot(isset($folders['Documents/Local'])&&$folders['Documents/Production']==='prod-id','Local provisioning does not touch production');
$empty=$config;$empty['root_folder']='';$folders=[];$calls=[];$client=new SharePointStorageClient($empty,rootFixture($empty,$folders,$calls));$result=$client->checkWriteRoundTrip();
checkRoot($result['root_folders_created']===0&&array_column(mutations($calls),0)===['PUT','DELETE'],'Empty root uses existing library root');
foreach(['Documents/../Production','Documents//Local','Documents\\Local'] as $invalid){$bad=$config;$bad['root_folder']=$invalid;try{new SharePointStorageClient($bad);throw new LogicException('Expected path rejection');}catch(RuntimeException $e){checkRoot($e->getCode()===422,'Reject invalid path: '.$invalid);}}
echo "$n root provisioning checks passed (simulated Microsoft Graph).\n";
