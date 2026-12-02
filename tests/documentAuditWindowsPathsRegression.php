<?php

declare(strict_types=1);
require_once __DIR__.'/../includes/documentAuditJobService.php';
$tests = [
    'Windows forward slashes' => documentAuditAbsolutePath('C:/Users/User/private-audit', true),
    'Windows backslashes' => documentAuditAbsolutePath('C:\\Users\\User\\private-audit', true),
    'Drive-relative path denied' => !documentAuditAbsolutePath('C:private-audit', true),
    'Relative path denied' => !documentAuditAbsolutePath('private-audit', true),
    'UNC path denied' => !documentAuditAbsolutePath('\\\\server\\share', true),
    'Drive root recognized' => documentAuditIsFilesystemRoot('C:\\', true),
    'Non-root directory accepted' => !documentAuditIsFilesystemRoot('C:/Users/User', true),
    'Mixed case and separators in public path' => documentAuditPathWithin('c:\\XAMPP\\htdocs\\audit', 'C:/xampp/HTDOCS', true),
    'Public root itself denied' => documentAuditPathWithin('C:/xampp/htdocs/', 'c:\\xampp\\htdocs', true),
    'Sibling path not misclassified' => !documentAuditPathWithin('C:/xampp/htdocs-private', 'C:/xampp/htdocs', true),
    'Private user path outside web root' => !documentAuditPathWithin('C:/Users/User/private-audit', 'C:/xampp/htdocs', true),
    'Linux absolute path accepted' => documentAuditAbsolutePath('/home/user/audit', false),
    'Linux rejects Windows path' => !documentAuditAbsolutePath('C:/Users/User/audit', false),
    'Linux root recognized' => documentAuditIsFilesystemRoot('/', false),
    'Linux path case preserved' => !documentAuditPathWithin('/home/User/audit', '/home/user', false),
    'Linux nested web path detected' => documentAuditPathWithin('/var/www/html/audit', '/var/www/html', false),
    'Linux public filesystem root detected' => documentAuditPathWithin('/var/www/html', '/', false),
];
$project = 'C:/xampp/htdocs/acctlab-server';
$public = 'C:/xampp/htdocs';
$local = $project . '/private-document-audit';
$tests += [
    'Exact local sibling allowed with opt-in' => documentAuditLocalWebrootEligible($local, $project, $public, true, true, 'local', true),
    'Case and separators normalized' => documentAuditLocalWebrootEligible('c:\\xampp\\htdocs\\acctlab-server\\private-document-audit', $project, $public, true, true, 'local', true),
    'Disabled opt-in refuses sibling' => !documentAuditLocalWebrootEligible($local, $project, $public, true, false, 'local', true),
    'Linux refuses exception' => !documentAuditLocalWebrootEligible($local, $project, $public, false, true, 'local', true),
    'Production refuses exception' => !documentAuditLocalWebrootEligible($local, $project, $public, true, true, 'production', true),
    'Remote request refuses exception' => !documentAuditLocalWebrootEligible($local, $project, $public, true, true, 'local', false),
    'Different public root refuses exception' => !documentAuditLocalWebrootEligible($local, $project, 'C:/xampp', true, true, 'local', true),
    'API subdirectory refuses exception' => !documentAuditLocalWebrootEligible($project.'/api/private-document-audit', $project, $public, true, true, 'local', true),
    'Other sibling refuses exception' => !documentAuditLocalWebrootEligible($project.'/other', $project, $public, true, true, 'local', true),
    'Child directory refuses exception' => !documentAuditLocalWebrootEligible($local.'/nested', $project, $public, true, true, 'local', true),
    'Deny rules with Windows newlines accepted' => documentAuditLocalDenyRules("Options -Indexes\r\nRequire all denied\r\n"),
    'Comments and whitespace accepted' => documentAuditLocalDenyRules("# protected\n Require all denied\n Options   -Indexes\n"),
    'Directory listing protection alone insufficient' => !documentAuditLocalDenyRules("Options -Indexes\n"),
    'Additional allow directive rejected' => !documentAuditLocalDenyRules("Options -Indexes\nRequire all denied\nRequire all granted\n"),
    'Conditional deny rejected' => !documentAuditLocalDenyRules("<IfModule mod_authz_core.c>\nOptions -Indexes\nRequire all denied\n</IfModule>"),
    'Empty protection rejected' => !documentAuditLocalDenyRules(''),
];
foreach ($tests as $label=>$ok) {
    if (!$ok) { throw new RuntimeException('FAIL: '.$label); }
    echo 'PASS: '.$label.PHP_EOL;
}
echo count($tests).' checks passed (path and deny-rule logic only; native Windows ACLs, Apache and PHP runtime not tested).'.PHP_EOL;
