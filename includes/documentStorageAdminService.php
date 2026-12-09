<?php

declare(strict_types=1);
require_once __DIR__ . '/documentStorageWorkflowService.php';

function storageAdminAuthorize(mysqli $conn, string $source, int $actor): void
{
    $sql = match ($source) {
        'acctlab' => "SELECT id FROM user_table WHERE id=? AND status='Active' AND integrity='Super_Admin'",
        'procuredesk' => "SELECT u.id FROM user_table u JOIN procurement_user_access a ON a.user_id=u.id WHERE u.id=? AND u.status='Active' AND a.is_active=1 AND a.role='super_admin'",
        default => throw new RuntimeException('Storage administration access denied.',403),
    };
    $stmt=$conn->prepare($sql);
    try { $stmt->bind_param('i',$actor); $stmt->execute(); $allowed=$stmt->get_result()->fetch_assoc(); }
    finally { $stmt->close(); }
    if (!$allowed) throw new RuntimeException('Active Super Admin access is required.',403);
}

function storageAdminSettings(mysqli $conn, bool $lock=false): array
{
    $result=$conn->query('SELECT active_provider, updated_at_utc, (SELECT COALESCE(MAX(id),0) FROM document_storage_provider_switch_log) AS revision FROM document_storage_provider_settings WHERE id=1'.($lock?' FOR UPDATE':''));
    $row=$result->fetch_assoc(); $result->free();
    if (!$row) throw new RuntimeException('Storage provider settings are unavailable.',503);
    $revision=(string)$row['revision'];
    if ($lock) {
        // Current read after acquiring the singleton row lock; never use an old snapshot.
        $result=$conn->query('SELECT id FROM document_storage_provider_switch_log ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $revision=(string)($result->fetch_assoc()['id']??0); $result->free();
    }
    return ['active_provider'=>DocumentStorageProviderService::normalizeProvider($row['active_provider']), 'revision'=>$revision, 'updated_at_utc'=>$row['updated_at_utc']];
}

function storageAdminState(mysqli $conn): array
{
    $state=storageAdminSettings($conn);
    $result=$conn->query('SELECT id, previous_provider, new_provider, actor_user_id, source_app, changed_at_utc FROM document_storage_provider_switch_log ORDER BY id DESC LIMIT 50');
    $history=$result->fetch_all(MYSQLI_ASSOC); $result->free();
    return $state+['upload_policy'=>storageAdminUploadPolicy($conn),'providers'=>['r2'=>['configured'=>documentWorkflowConfigured('r2')],'sharepoint'=>['configured'=>documentWorkflowConfigured('sharepoint')]],'history'=>$history];
}

/** Both applications already enforce this singleton policy on new upload intents. */
function storageAdminUploadPolicy(mysqli $conn): array
{
    return array_intersect_key(procurementDocumentSettings($conn), array_flip([
        'max_file_size_mb', 'max_file_size_bytes', 'allowed_extensions', 'supported_extensions', 'updated_by', 'updated_at',
    ]));
}

function storageAdminUploadPolicyInput(array $input): array
{
    if (array_diff(array_keys($input), ['action','max_file_size_mb','allowed_extensions'])) {
        throw new RuntimeException('Unexpected upload policy fields.',422);
    }
    $max=$input['max_file_size_mb']??null;
    if ((!is_int($max)&&!is_float($max)) || !is_finite((float)$max) || $max<1 || $max>100) {
        throw new RuntimeException('Maximum file size must be between 1 MB and 100 MB.',422);
    }
    $extensions=$input['allowed_extensions']??null;
    if (!is_array($extensions)||!array_is_list($extensions)||!$extensions) {
        throw new RuntimeException('Select at least one supported document format.',422);
    }
    foreach ($extensions as $extension) {
        if (!is_string($extension)||!in_array($extension, PROCUREMENT_DOCUMENT_SUPPORTED_EXTENSIONS,true)) {
            throw new RuntimeException('Unsupported document format.',422);
        }
    }
    return ['max_file_size_mb'=>$max,'allowed_extensions'=>array_values(array_unique($extensions))];
}

/** Only accept the provider and revision; no credentials or URLs from the browser. */
function storageAdminInput(array $input): array
{
    $action=$input['action']??null;
    if (!in_array($action,['test','switch'],true)) throw new RuntimeException('Invalid storage settings action.',422);
    $allowed=$action==='switch'?['action','provider','revision']:['action','provider'];
    if (array_diff(array_keys($input),$allowed)) throw new RuntimeException('Unexpected storage settings fields.',422);
    $provider=DocumentStorageProviderService::normalizeProvider($input['provider']??null);
    $revision=$input['revision']??null;
    if ($action==='switch' && (!is_string($revision)||!preg_match('/^(0|[1-9][0-9]{0,19})$/D',$revision))) throw new RuntimeException('Reload storage settings before switching.',422);
    return [$action,$provider,$revision];
}

/** Tiny probe in a dedicated prefix, not a business document. Never return signed URLs or raw cURL errors. */
function storageAdminR2Request(string $method,string $key,?string $content=null): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required.',503);
    $signed=procurementDocumentPresignR2($method,$key,120,$method==='PUT'?'text/plain':null);
    $headers=$method==='PUT'?['Content-Type: text/plain','If-None-Match: *']:[];
    $ch=curl_init($signed['url']); $body='';
    if ($ch===false) throw new RuntimeException('Storage probe initialization failed.',503);
    try {
        $options=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_WRITEFUNCTION=>static function($ch,string $bytes) use (&$body): int { if(strlen($body)+strlen($bytes)>16384)return 0; $body.=$bytes; return strlen($bytes); }];
        if ($method==='PUT') $options[CURLOPT_POSTFIELDS]=$content;
        if (!curl_setopt_array($ch,$options)||curl_exec($ch)===false) throw new RuntimeException('Cloudflare storage probe transfer failed.',503);
        return ['status'=>(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'body'=>$body];
    } finally { curl_close($ch); }
}

function storageAdminR2Probe(?callable $request=null): array
{
    $request??='storageAdminR2Request';
    $key='storage-connection-tests/'.bin2hex(random_bytes(24)).'.txt';
    $content='Storage connection test '.bin2hex(random_bytes(32));
    $created=false; $failure=null;
    try {
        $put=$request('PUT',$key,$content);
        if (!in_array($put['status'],[200,201],true)) throw new RuntimeException('Cloudflare test upload failed.',503);
        $created=true;
        $get=$request('GET',$key,null);
        if ($get['status']!==200 || !hash_equals(hash('sha256',$content),hash('sha256',$get['body']))) throw new RuntimeException('Cloudflare test download integrity check failed.',503);
    } catch(Throwable $e) { $failure=$e; }
    if ($created) {
        try { $delete=$request('DELETE',$key,null); if(!in_array($delete['status'],[204,200,404],true)) throw new RuntimeException('Test cleanup failed.',503); }
        catch(Throwable) { throw new RuntimeException('Cloudflare test cleanup failed; ask IT to check the storage-connection-tests prefix.',503); }
    }
    if ($failure) throw $failure;
    return ['upload_verified'=>true,'download_verified'=>true,'sha256_verified'=>true,'cleanup_verified'=>true];
}

function storageAdminProbe(string $provider): array
{
    DocumentStorageProviderService::normalizeProvider($provider);
    if (!documentWorkflowConfigured($provider)) throw new RuntimeException('The selected provider is not configured on the server.',422);
    try {
        if ($provider==='r2') return storageAdminR2Probe();
        $result=SharePointStorageClient::fromEnvironment(microtime(true)+65)->checkWriteRoundTrip();
        if (empty($result['sha256_verified']) || empty($result['cleanup_verified'])) throw new RuntimeException('Incomplete SharePoint test.',503);
        return ['upload_verified'=>true,'download_verified'=>true,'sha256_verified'=>true,'cleanup_verified'=>true];
    } catch(SharePointWriteProbeException $e) {
        // The exception is constructed entirely from fixed stage labels, status codes and safe hints.
        error_log('SharePoint storage probe failed at '.$e->stage.'; status '.(int)$e->getCode());
        throw new RuntimeException($e->getMessage().' Active storage provider was not changed.',422);
    } catch(Throwable $e) {
        // Never return Graph response bodies, tokens, storage URLs or secrets.
        error_log('Storage provider connection test failed for '.$provider.'; status '.(int)$e->getCode());
        throw new RuntimeException('The storage test failed. Ask IT to verify server credentials, permissions, connectivity and possible leftover test files.',422);
    }
}

function storageAdminAssertRevision(array $state,string $revision): void
{
    if ($state['revision']!==$revision) throw new RuntimeException('Storage settings changed. Refresh the page and try again.',409);
}

function storageAdminSwitch(mysqli $conn,string $source,int $actor,string $provider,string $revision): array
{
    storageAdminAuthorize($conn,$source,$actor);
    $current=storageAdminSettings($conn);
    storageAdminAssertRevision($current,$revision);
    if ($current['active_provider']===$provider) return storageAdminState($conn);
    // Do not hold the database lock during external storage requests.
    storageAdminProbe($provider);
    $conn->begin_transaction();
    try {
        $current=storageAdminSettings($conn,true);
        storageAdminAssertRevision($current,$revision);
        storageAdminAuthorize($conn,$source,$actor);
        $old=$current['active_provider'];
        $stmt=$conn->prepare('UPDATE document_storage_provider_settings SET active_provider=?,updated_by_user_id=?,updated_by_application=?,updated_at_utc=UTC_TIMESTAMP() WHERE id=1');
        try { $stmt->bind_param('sis',$provider,$actor,$source); $stmt->execute(); if($stmt->affected_rows!==1)throw new RuntimeException('Storage settings update failed.',503); } finally {$stmt->close();}
        $stmt=$conn->prepare('INSERT INTO document_storage_provider_switch_log (previous_provider,new_provider,actor_user_id,source_app,changed_at_utc) VALUES (?,?,?,?,UTC_TIMESTAMP())');
        try {$stmt->bind_param('ssis',$old,$provider,$actor,$source);$stmt->execute();} finally {$stmt->close();}
        $conn->commit();
    } catch(Throwable $e) { $conn->rollback(); throw $e; }
    return storageAdminState($conn);
}

function storageAdminRequest(mysqli $conn,string $source,int $actor): never
{
    @ini_set('display_errors','0');
    header('Cache-Control: private, no-store, max-age=0');
    try {
        storageAdminAuthorize($conn,$source,$actor);
        $method=$_SERVER['REQUEST_METHOD']??'';
        if ($method==='GET') jsonResponse(['status'=>'Success','data'=>storageAdminState($conn)]);
        if ($method!=='POST') throw new RuntimeException('Method not allowed.',405);
        // AcctLab uses a verified Authorization bearer token at the route,
        // not cookie authentication. Its CSRF cookie is deliberately scoped
        // to /auth and is not sent to /settings/document-storage. Enforce
        // trusted origins here without broadening the authentication cookies.
        // ProcureDesk's cookie covers its storage route; retain its CSRF check.
        if ($source==='acctlab') requireTrustedRequestOrigin(); else procurementRequireCsrfToken();
        $body=file_get_contents('php://input',false,null,0,4097);
        if ($body===false || strlen($body)>4096) throw new RuntimeException('Invalid storage settings request.',422);
        $input=json_decode($body,true);
        if (!is_array($input)||array_is_list($input)) throw new RuntimeException('Invalid storage settings request.',422);
        if (($input['action']??null)==='upload-policy') {
            $policy=storageAdminUploadPolicyInput($input);
            procurementDocumentSaveSettings($conn,$policy,['id'=>$actor]);
            jsonResponse(['status'=>'Success','data'=>storageAdminUploadPolicy($conn)]);
        }
        [$action,$provider,$revision]=storageAdminInput($input);
        $data=$action==='test'?storageAdminProbe($provider):storageAdminSwitch($conn,$source,$actor,$provider,$revision);
        jsonResponse(['status'=>'Success','data'=>$data]);
    } catch(Throwable $e) {
        $status=(int)$e->getCode();if($status<400||$status>599)$status=500;
        if($status>=500)error_log('Storage administration request failed; status '.$status);
        jsonResponse(['status'=>'Failed','message'=>$status>=500?'Unable to manage storage settings. Check server configuration.':$e->getMessage()],$status);
    }
}
