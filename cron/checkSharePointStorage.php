<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';
if (!is_file($autoload)) { fwrite(STDERR, "Backend Composer dependencies are unavailable.\n"); exit(1); }

// Environment loading errors may contain source text. Do not print them.
try {
    require_once $autoload;
    require_once $root . '/includes/sharePointStorageService.php';
} catch (Throwable $error) {
    fwrite(STDERR, "Unable to load the backend configuration. Check .env syntax and Composer dependencies.\n");
    exit(1);
}

// Compare what the application actually reads against an isolated parse of the file.
// Report variable names and flags only, never values, lengths, hashes or tokens.
function sharePointConfigurationDiagnostics(string $root): array
{
    $keys = ['SHAREPOINT_TENANT_ID','SHAREPOINT_CLIENT_ID','SHAREPOINT_CLIENT_SECRET',
        'SHAREPOINT_SECRET_EXPIRES','SHAREPOINT_SITE_URL','SHAREPOINT_SITE_ID','SHAREPOINT_DRIVE_ID','SHAREPOINT_ROOT_FOLDER'];
    $result = ['env_file_exists'=>is_file($root . '/.env'), 'warnings'=>[]];
    try {
        $file = Dotenv\Dotenv::createArrayBacked($root)->safeLoad();
        $result['env_file_parsed'] = true;
        foreach ($keys as $key) {
            if (!array_key_exists($key, $file)) {
                if (!in_array($key, ['SHAREPOINT_SECRET_EXPIRES','SHAREPOINT_ROOT_FOLDER'], true)) {
                    $result['warnings'][] = $key . ' is not defined in the API .env file.';
                }
                continue;
            }
            if (!hash_equals(trim((string)$file[$key]), trim((string)envValue($key, '')))) {
                $result['warnings'][] = $key . ' differs from the value read by PHP; check existing environment variables or .env interpolation.';
            }
        }
        $lines = $result['env_file_exists'] ? @file($root . '/.env', FILE_IGNORE_NEW_LINES) : false;
        if (is_array($lines)) {
            foreach ($keys as $key) {
                $count = 0;
                foreach ($lines as $line) {
                    if (preg_match('/^\s*(?:export\s+)?' . preg_quote($key, '/') . '\s*=/', $line)) ++$count;
                }
                if ($count > 1) $result['warnings'][] = $key . ' occurs more than once in .env. Keep one definition.';
            }
        }
    } catch (Throwable $error) {
        $result['env_file_parsed'] = false;
        $result['warnings'][] = 'Could not independently parse the API .env file; check file syntax.';
    }
    $secret = trim((string)envValue('SHAREPOINT_CLIENT_SECRET', ''));
    if (preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $secret)) {
        $result['warnings'][] = 'Client secret looks like a GUID; verify you copied the secret Value rather than its Secret ID.';
    }
    return $result;
}

$diagnostics = sharePointConfigurationDiagnostics($root);
try {
    $args = array_slice($argv, 1);
    if ($args !== [] && $args !== ['--write-test']) { throw new RuntimeException('Usage: php cron/checkSharePointStorage.php [--write-test]', 422); }
    $client = SharePointStorageClient::fromEnvironment();
    $result = $args === ['--write-test'] ? $client->checkWriteRoundTrip() : $client->checkConnection();
    unset($result['folder_id']);
    echo json_encode(['status'=>'Success', 'data'=>$result, 'configuration'=>$diagnostics], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
} catch (Throwable $error) {
    $message = $error instanceof RuntimeException ? $error->getMessage() : 'Unexpected SharePoint setup error.';
    $details = $error instanceof SharePointWriteProbeException ? ['stage'=>$error->stage, 'cleanup_unconfirmed'=>$error->cleanupUnconfirmed] : [];
    fwrite(STDERR, json_encode(['status'=>'Failed','message'=>$message,'configuration'=>$diagnostics]+$details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}
