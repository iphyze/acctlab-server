<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/sharePointStorageService.php';
$config = ['tenant_id'=>'11111111-1111-1111-1111-111111111111','client_id'=>'22222222-2222-2222-2222-222222222222','client_secret'=>'synthetic-secret&=','site_url'=>'https://example.sharepoint.com/sites/Storage','site_id'=>'example.sharepoint.com,33333333-3333-3333-3333-333333333333,44444444-4444-4444-4444-444444444444','drive_id'=>'b!fake_drive'];
$cases = [
    [401,['error_codes'=>[7000215], 'error_description'=>'private-response-content'], 'AADSTS7000215', 'Invalid client secret'],
    [401,['error_codes'=>['7000222']], 'AADSTS7000222', 'expired'],
    [400,['error_codes'=>[700016]], 'AADSTS700016', 'not found in this tenant'],
    [401,['error_description'=>'AADSTS7000218: private-response-content'], 'AADSTS7000218', 'credential missing'],
    [400,['error_codes'=>[90002]], 'AADSTS90002', 'Tenant not found'],
    [401,['error_codes'=>['private-response-content']], '', 'Check application credentials'],
    [401,['error_codes'=>[1234567]], 'AADSTS1234567', 'Check application credentials'],
    [401,'<html>private-response-content</html>', '', 'Check application credentials'],
];
foreach ($cases as [$status,$body,$code,$hint]) {
    $calls=0;
    $client=new SharePointStorageClient($config, function($method,$url,$headers,$payload,$max) use ($status,$body,&$calls) {
        ++$calls;
        if ($method!=='POST' || !str_starts_with($url,'https://login.microsoftonline.com/')) throw new LogicException('Unexpected request');
        parse_str($payload,$params);
        if ($params['client_secret']!=='synthetic-secret&=' || $params['scope']!=='https://graph.microsoft.com/.default') throw new LogicException('Wrong token request');
        return ['status'=>$status,'body'=>is_array($body)?json_encode($body):$body];
    });
    try { $client->checkConnection(); throw new LogicException('Expected failure'); }
    catch (RuntimeException $e) {
        $message=$e->getMessage();
        if ($e->getCode()!==$status || ($code!=='' && !str_contains($message,$code)) || ($code==='' && str_contains($message,'AADSTS')) || !str_contains($message,$hint) || str_contains($message,'private-response-content') || str_contains($message,'synthetic-secret') || $calls!==1) throw new LogicException('Diagnostic regression: '.$message);
    }
}
echo count($cases)." authentication diagnostic cases passed.\n";
