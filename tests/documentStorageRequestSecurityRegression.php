<?php

declare(strict_types=1);

// Exercise the real security helpers in isolated PHP processes: jsonResponse
// exits immediately on rejection, as it does in a normal API request.
$root = dirname(__DIR__);
$n = 0;
function check(bool $ok, string $label): void {
    global $n;
    if (!$ok) throw new RuntimeException($label);
    ++$n;
    echo "PASS: $label\n";
}
function scenario(string $root, string $origin, string $guard, array $cookies = [], string $header = ''): array {
    $script = '$_ENV["ALLOWED_ORIGINS"]="http://localhost:5173";$_ENV["CSRF_COOKIE_NAME"]="acctlab_csrf";'
        . 'if(is_file('.var_export($root.'/vendor/autoload.php',true).')) require '.var_export($root.'/vendor/autoload.php',true).';'
        . '$_SERVER["HTTP_ORIGIN"]='.var_export($origin,true).';'
        . '$_SERVER["HTTP_X_CSRF_TOKEN"]='.var_export($header,true).';'
        . '$_COOKIE='.var_export($cookies,true).';'
        . 'require '.var_export($root.'/includes/security.php',true).';'
        . $guard.'(); echo json_encode(["status"=>"accepted"]);';
    $proc = proc_open([PHP_BINARY,'-r',$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('Unable to start PHP subprocess.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc)!==0 || $error!=='') throw new RuntimeException('Security scenario failed: '.$error);
    return json_decode($output,true,512,JSON_THROW_ON_ERROR);
}
check(scenario($root,'http://localhost:5173','requireCsrfToken',[],'token')['status']==='Failed','Reproduce missing auth-path cookie rejection despite header');
check(scenario($root,'http://localhost:5173','requireTrustedRequestOrigin')['status']==='accepted','Trusted storage request can proceed without auth cookie after bearer authorization');
check(scenario($root,'https://untrusted.example','requireTrustedRequestOrigin')['status']==='Failed','Untrusted browser origin rejected');
check(scenario($root,'http://localhost:5173','requireCsrfToken',['acctlab_csrf'=>'token'],'token')['status']==='accepted','Existing matching auth CSRF pair accepted');
check(scenario($root,'http://localhost:5173','requireCsrfToken',['acctlab_csrf'=>'token'],'wrong')['status']==='Failed','Existing mismatched auth CSRF pair rejected');
$routes = $root.'/routes/';
$admin = file_get_contents($root.'/includes/documentStorageAdminService.php');
$guard = file_get_contents($routes.'settings/documentStorage.php');
$middleware = file_get_contents($root.'/includes/authMiddleware.php');
check(strpos($guard,'requireSuperAdmin()')<strpos($guard,'storageAdminRequest('),'Storage dispatch follows Super Admin bearer guard');
check(str_contains($middleware,"return requireRoles(['Super_Admin']);") && str_contains($middleware,'JWT::decode(bearerTokenFromRequest()') && str_contains($middleware,'return $matches[1];'),'Route requires signed bearer authentication, not cookies');
check(str_contains($admin,"status='Active' AND integrity='Super_Admin'") && strpos($admin,'storageAdminAuthorize($conn,$source,$actor);',strpos($admin,'function storageAdminRequest'))<strpos($admin,'requireTrustedRequestOrigin(); else procurementRequireCsrfToken();'),'Current database role checked before mutation guard');
check(str_contains($admin,'else procurementRequireCsrfToken();'),'ProcureDesk CSRF still enforced');
foreach (['refresh','logout'] as $action) check(str_contains(file_get_contents($routes.'auth/'.$action.'.php'),'requireCsrfToken();'),"$action still requires auth CSRF");
$security = file_get_contents($root.'/includes/security.php');
check(str_contains($security,"'/acctlab-server/api/auth'") && str_contains($security,"'path' => authCookiePath()"),'Authentication cookies remain narrowly scoped');
echo "$n checks passed. Real origin/CSRF helper tests and static route authorization checks; no live DB or browser.\n";
