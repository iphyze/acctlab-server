<?php

declare(strict_types=1);
require_once __DIR__ . '/documentAuditService.php';
require_once __DIR__ . '/documentAuditReportService.php';
require_once __DIR__ . '/documentStorageProviderService.php';

// Interim HTTP limits. Batch 3 will supply a resumable worker for larger exports.
const DOCUMENT_AUDIT_EXPORT_MAX_DOCUMENTS = 100;
const DOCUMENT_AUDIT_EXPORT_MAX_BYTES = 104857600;
const DOCUMENT_AUDIT_EXPORT_SECONDS = 60;

function documentAuditExportSnapshot(mysqli $conn, array $criteria, string $source, int $actorId): array
{
    documentAuditAuthorize($conn, $actorId, $source, $criteria['scope']);
    $zone = $criteria['scope'] === 'acctlab' ? '+01:00' : documentAuditProcurementTimezone();
    [$sql, $params] = documentAuditDiscoveryQuery($criteria, $zone, true);
    // One bounded SELECT, independent of preview pagination. No storage I/O inside a transaction.
    $limit = DOCUMENT_AUDIT_EXPORT_MAX_DOCUMENTS + 1;
    $stmt = documentAuditExecute($conn, "SELECT * FROM ({$sql}) q ORDER BY application,module,owner_id,document_id LIMIT {$limit}", $params);
    try { $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); } finally { $stmt->close(); }
    $bytes = documentAuditExportCheckLimits($rows);
    foreach ($rows as &$row) {
        $tz = $row['application'] === 'acctlab' ? 'UTC' : $zone;
        $row['uploaded_at'] = (new DateTimeImmutable($row['uploaded_at'], new DateTimeZone($tz)))
            ->setTimezone(new DateTimeZone('Africa/Lagos'))->format(DATE_ATOM);
    }
    unset($row);
    return ['rows'=>$rows, 'bytes'=>$bytes];
}

function documentAuditExportCheckLimits(array $rows): int
{
    if (count($rows) > DOCUMENT_AUDIT_EXPORT_MAX_DOCUMENTS) {
        throw new RuntimeException('This export exceeds 100 documents. Narrow the audit period or module selection.', 413);
    }
    $bytes = 0;
    foreach ($rows as $row) {
        $size = (int) $row['file_size'];
        if ($size < 0 || $size > DOCUMENT_AUDIT_EXPORT_MAX_BYTES - $bytes) {
            throw new RuntimeException('This export exceeds 100 MiB. Narrow the audit period or module selection.', 413);
        }
        $bytes += $size;
    }
    return $bytes;
}

function documentAuditExportSegment(string $value, int $max = 80): string
{
    // ASCII paths avoid ZIP extraction differences and Windows reserved punctuation.
    $value = preg_replace('/[^a-zA-Z0-9._ -]+/', '_', $value) ?? '';
    $value = trim(substr($value, 0, $max), ' ._-');
    if ($value === '' || preg_match('/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\.|$)/i', $value)) {
        return 'item_' . $value;
    }
    return $value;
}

function documentAuditExportPath(array $row): string
{
    $app = $row['application'] === 'procuredesk' ? 'ProcureDesk' : 'AcctLab';
    $module = documentAuditExportSegment((string) $row['module']);
    $reference = (string) ($row['po_number'] ?: ($row['reference'] ?: ($row['purchase_number'] ?: 'Unresolved')));
    $owner = 'Record-' . (int) $row['owner_id'] . '_' . documentAuditExportSegment($reference, 60);
    $original = str_replace('\\', '/', (string) $row['original_filename']);
    $original = basename($original);
    $ext = pathinfo($original, PATHINFO_EXTENSION);
    $suffix = preg_match('/^[a-zA-Z0-9]{1,12}$/D', $ext) ? '.' . $ext : '';
    $base = $suffix !== '' ? substr($original, 0, -strlen($suffix)) : $original;
    $name = 'D' . (int) $row['document_id'] . '_v' . (int) $row['version_number'] . '_'
        . documentAuditExportSegment((string) $row['document_type'], 30) . '_' . documentAuditExportSegment($base, 80) . $suffix;
    return "{$app}/{$module}/{$owner}/{$name}";
}

function documentAuditExportValidKey(array $row): bool
{
    $prefix = $row['application'] === 'procuredesk' ? 'procurement/' : ($row['application'] === 'acctlab' ? 'acctlab/' : '');
    $key = (string) ($row['storage_key'] ?? '');
    return $prefix !== '' && str_starts_with($key, $prefix)
        && preg_match('/^[a-zA-Z0-9_\/.\-]+$/D', $key) === 1
        && !array_intersect(explode('/', $key), ['', '.', '..']);
}

function documentAuditExportMetadataStatus(array $row, int $size, array $headers): string
{
    if ($size !== (int) $row['file_size']) { return 'SIZE_MISMATCH'; }
    $expectedMime = procurementDocumentNormalizeMime((string) $row['mime_type']);
    if ($expectedMime !== '' && procurementDocumentNormalizeMime((string) ($headers['content-type'] ?? '')) !== $expectedMime) {
        return 'TYPE_MISMATCH';
    }
    $expectedEtag = trim((string) ($row['etag'] ?? ''), "\"' ");
    if ($expectedEtag !== '' && trim((string) ($headers['etag'] ?? ''), "\"' ") !== $expectedEtag) { return 'ETAG_MISMATCH'; }
    return 'EXPORTED';
}

// Resolve a frozen document provider; only snapshots predating Batch 1 default to R2.
function documentAuditExportProvider(array $row): string
{
    try { return DocumentStorageProviderService::providerForDocument($row); }
    catch (RuntimeException) { return 'unknown'; }
}

// One lazy dispatcher per archive, so SharePoint can reuse its Graph token.
function documentAuditExportRetriever(float $deadline): Closure
{
    $engine = null;
    return static function(array $row,string $path,float $until) use (&$engine,$deadline): string {
        return documentAuditExportRetrieve($row,$path,min($until,$deadline),
            static function() use (&$engine,$deadline): DocumentStorageProviderService {
                return $engine ??= new DocumentStorageProviderService(deadline:$deadline);
            });
    };
}

function documentAuditExportRetrieveSharePoint(array $row,string $path,float $deadline,callable $engine): string
{
    if (!documentAuditExportValidKey($row) || !is_string($row['storage_drive_id']??null) || $row['storage_drive_id']==='' ||
        !is_string($row['storage_item_id']??null) || !preg_match('/^[A-Za-z0-9!_-]{1,255}$/D',$row['storage_item_id'])) return 'INVALID_STORAGE_KEY';
    // SharePoint rows must have a verified, immutable recorded version; never silently accept a missing ETag.
    if (!is_string($row['etag']??null) || $row['etag']==='') return 'INVALID_STORAGE_KEY';
    if ((int)$row['file_size']<1) return 'SIZE_MISMATCH';
    $file=fopen($path,'xb+');
    if ($file===false) throw new RuntimeException('Unable to stage export.',503);
    $status='RETRIEVAL_FAILED';
    try {
        try {
            $engine()->downloadToStream($row,$file);
            if (!fflush($file)) throw new DocumentStorageStagingException('Unable to flush export staging file.',503);
            $status='EXPORTED';
        } catch (DocumentStorageStagingException $error) {
            throw $error; // Retry a failed local archive, not a purportedly missing remote file.
        } catch (DocumentStorageIntegrityException $error) {
            $status=$error->reason;
        } catch (RuntimeException $error) {
            // Only stable, non-sensitive status codes enter the manifest.
            $status=match($error->getCode()) {
                404,410=>'MISSING', 401,403=>'ACCESS_DENIED', 422=>'INVALID_STORAGE_KEY',
                412=>'ETAG_MISMATCH', default=>'RETRIEVAL_FAILED',
            };
        }
        if (microtime(true)>=$deadline) { $status='RETRIEVAL_FAILED'; throw new RuntimeException('Export timed out. Narrow the audit period.',503); }
        return $status;
    } finally {
        fclose($file);
        if ($status!=='EXPORTED' && is_file($path)) @unlink($path);
    }
}

function documentAuditExportRetrieve(array $row, string $path, float $deadline, ?callable $engine = null): string
{
    if (microtime(true)>=$deadline) throw new RuntimeException('Export timed out. Narrow the audit period.',503);
    $provider=documentAuditExportProvider($row);
    if ($provider==='unknown') return 'INVALID_STORAGE_PROVIDER';
    if ($provider==='sharepoint') return documentAuditExportRetrieveSharePoint($row,$path,$deadline,
        $engine ?? static fn()=>new DocumentStorageProviderService(deadline:$deadline));
    // Legacy and explicit R2 rows retain the existing direct signed GET implementation.
    if (!documentAuditExportValidKey($row)) { return 'INVALID_STORAGE_KEY'; }
    $remaining = (int) floor(($deadline - microtime(true)) * 1000);
    if ($remaining <= 0) { throw new RuntimeException('Export timed out. Narrow the audit period.', 503); }
    try { $url = procurementDocumentPresignR2('GET', (string) $row['storage_key'], 120)['url']; }
    catch (RuntimeException) { return 'RETRIEVAL_FAILED'; }
    $file = fopen($path, 'xb');
    if ($file === false) { throw new RuntimeException('Unable to stage export.', 503); }
    $curl = null; $bytes = 0; $status = 0; $headers = []; $oversize = false; $writeFailed = false;
    try {
        $curl = curl_init($url);
        if ($curl === false) { throw new RuntimeException('Unable to initialize storage retrieval.', 503); }
        $options = [
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT_MS=>min(5000,$remaining), CURLOPT_TIMEOUT_MS=>min(15000,$remaining),
            CURLOPT_HEADERFUNCTION=>static function ($ch, string $line) use (&$headers, &$status): int {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) { $status=(int)$m[1]; $headers=[]; }
                elseif (($pos=strpos($line, ':')) !== false) { $headers[strtolower(trim(substr($line,0,$pos)))]=trim(substr($line,$pos+1)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($ch, string $chunk) use ($file, $row, &$bytes, &$status, &$oversize, &$writeFailed): int {
                $n = strlen($chunk);
                if ($status !== 200) { return $n; } // Never archive HTTP error bodies.
                if ($n > (int)$row['file_size'] - $bytes) { $oversize=true; return 0; }
                $written = fwrite($file, $chunk);
                if ($written !== $n) { $writeFailed=true; return 0; }
                $bytes += $n; return $n;
            },
        ];
        if (!curl_setopt_array($curl, $options)) { throw new RuntimeException('Unable to configure storage retrieval.', 503); }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($writeFailed) { throw new RuntimeException('Unable to write export staging file.', 503); }
        if ($status === 404 || $status === 410) { return 'MISSING'; }
        if ($status === 401 || $status === 403) { return 'ACCESS_DENIED'; }
        if ($oversize) { return 'SIZE_MISMATCH'; }
        if ($ok === false || $status !== 200) { return 'RETRIEVAL_FAILED'; }
        if (!fflush($file)) { throw new RuntimeException('Unable to flush export staging file.', 503); }
        return documentAuditExportMetadataStatus($row, $bytes, $headers);
    } finally {
        if ($curl !== null && $curl !== false) { curl_close($curl); }
        fclose($file);
    }
}

// Windows uses NTFS ACLs, not POSIX mode bits. Only drive-qualified local paths
// are supported on Windows; configure the public root for CLI as well as Apache.
function documentAuditWindows(): bool
{
    return PHP_OS_FAMILY === 'Windows';
}

function documentAuditAbsolutePath(string $path, bool $windows): bool
{
    if ($windows) {
        return preg_match('~^[A-Za-z]:/~D', str_replace('\\', '/', $path)) === 1;
    }
    return str_starts_with($path, '/');
}

function documentAuditPathKey(string $path, bool $windows): string
{
    return $windows ? strtolower(rtrim(str_replace('\\', '/', $path), '/')) : rtrim($path, '/');
}

function documentAuditPathWithin(string $path, string $parent, bool $windows): bool
{
    $path = documentAuditPathKey($path, $windows);
    $parent = documentAuditPathKey($parent, $windows);
    return $path === $parent || str_starts_with($path, $parent . '/');
}

function documentAuditIsFilesystemRoot(string $path, bool $windows): bool
{
    $key = documentAuditPathKey($path, $windows);
    return $key === '' || ($windows && preg_match('/^[a-z]:$/D', $key) === 1);
}

// The only in-web-root exception is an explicitly opted-in Windows local
// XAMPP sibling directory. The Apache deny rule must also be verified by the
// operator over HTTP; reading .htaccess cannot prove Apache honors it.
function documentAuditLocalWebrootEligible(string $root, string $project, string $public, bool $windows, bool $enabled, string $environment, bool $localRequest): bool
{
    return $windows && $enabled && $environment === 'local' && $localRequest
        && $public !== '' && documentAuditAbsolutePath($public, true)
        && documentAuditPathKey(dirname(str_replace('\\', '/', $project)), true) === documentAuditPathKey($public, true)
        && documentAuditPathKey($root, true) === documentAuditPathKey($project . '/private-document-audit', true);
}

function documentAuditLocalDenyRules(string $contents): bool
{
    // Accept only these two directives, whitespace and comments. Do not accept
    // additional directives that could override the deny rule.
    $rules = [];
    foreach (preg_split('/\r\n|\n|\r/', $contents) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) { continue; }
        $rules[] = strtolower(preg_replace('/[ \t]+/', ' ', $line));
    }
    sort($rules);
    return $rules === ['options -indexes', 'require all denied'];
}

function documentAuditAssertOutsideWebRoot(string $root): void
{
    $windows = documentAuditWindows();
    $explicit = (string) envValue('DOCUMENT_AUDIT_PUBLIC_ROOT', '');
    $explicitReal = $explicit !== '' ? realpath($explicit) : false;
    if ($windows && (!documentAuditAbsolutePath($explicit, true) || !is_dir($explicit) || $explicitReal === false)) {
        throw new RuntimeException('Configure DOCUMENT_AUDIT_PUBLIC_ROOT as an existing absolute Windows directory.', 503);
    }
    $api = realpath(dirname(__DIR__));
    $project = realpath(dirname(__DIR__, 2));
    $serverPublic = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
    $localRequest = PHP_SAPI === 'cli' || in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $exception = $project !== false && $explicitReal !== false && documentAuditLocalWebrootEligible(
        $root, $project, $explicitReal, $windows,
        (string) envValue('DOCUMENT_AUDIT_ALLOW_LOCAL_WEBROOT', '0') === '1',
        appEnvironment(), $localRequest
    );
    if ($exception && (PHP_SAPI !== 'cli' && ($serverPublic === false || documentAuditPathKey($serverPublic, true) !== documentAuditPathKey($explicitReal, true)))) {
        $exception = false;
    }
    // Never permit storage inside the API tree, even with local opt-in.
    if ($api !== false && documentAuditPathWithin($root, $api, $windows)) {
        throw new RuntimeException('Audit storage must be outside the API directory.', 503);
    }
    foreach ([$serverPublic, $explicitReal] as $public) {
        if ($public !== false && documentAuditPathWithin($root, $public, $windows)) {
            if (!$exception || documentAuditPathKey($public, true) !== documentAuditPathKey($explicitReal, true)) {
                throw new RuntimeException('Audit storage must be outside the public web root.', 503);
            }
            $deny = $root . '/.htaccess';
            $contents = !is_link($deny) && is_file($deny) ? @file_get_contents($deny, false, null, 0, 4097) : false;
            if ($contents === false || strlen($contents) > 4096 || !documentAuditLocalDenyRules($contents)) {
                throw new RuntimeException('Local audit storage requires .htaccess with Options -Indexes and Require all denied.', 503);
            }
        }
    }
}

function documentAuditExportDirectory(): string
{
    // Windows staging defaults to the explicitly ACL-restricted job directory.
    $default = documentAuditWindows() ? (string) envValue('DOCUMENT_AUDIT_JOB_DIR', '') : sys_get_temp_dir();
    $configured = (string) envValue('DOCUMENT_AUDIT_TEMP_DIR', $default);
    $root = $configured !== '' && (!documentAuditWindows() || documentAuditAbsolutePath($configured, true)) ? realpath($configured) : false;
    if ($root === false || is_link($configured) || !is_dir($root) || !is_writable($root) || documentAuditIsFilesystemRoot($root, documentAuditWindows())) {
        throw new RuntimeException('Configure a writable private audit staging directory.', 503);
    }
    documentAuditAssertOutsideWebRoot($root);
    $dir = $root . DIRECTORY_SEPARATOR . 'acctlab-audit-' . bin2hex(random_bytes(16));
    if (!mkdir($dir, 0700)) { throw new RuntimeException('Unable to create private audit staging.', 503); }
    register_shutdown_function('documentAuditExportCleanup', $dir);
    return $dir;
}

function documentAuditExportCleanup(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) { return; }
    foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
        if ($entry->isFile() || $entry->isLink()) { @unlink($entry->getPathname()); }
    }
    @rmdir($dir);
}

function documentAuditExportCsvCell(mixed $value): string
{
    $text = (string) $value;
    // Prevent formula execution when auditors open the CSV in Excel.
    return preg_match('/^[\s\x00-\x1f]*[=+\-@]/u', $text) || preg_match('/^[\t\r\n]/', $text) ? "'" . $text : $text;
}

function documentAuditExportCsv(array $rows): string
{
    $fields = ['application','module','document_id','owner_id','owner_state','reference','po_number','purchase_number','supplier','project_code','transaction_date','uploaded_at','uploaded_by_email','document_type','original_filename','version_number','status','file_size','download_status','zip_path','storage_provider'];
    $stream = fopen('php://temp', 'w+b');
    fputcsv($stream, $fields, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($stream, array_map(static fn ($field) => documentAuditExportCsvCell($row[$field] ?? ''), $fields), ',', '"', '');
    }
    rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
    return "\xEF\xBB\xBF" . $csv;
}

/** Strip internal identifiers before creating any report; record per-part provider counts. */
function documentAuditExportManifestRow(array $row,string $status,array &$providers): array
{
    $row['download_status']=$status;
    $row['zip_path']='';
    $provider=$row['storage_provider']=documentAuditExportProvider($row);
    $providers[$provider]??=['matched_documents'=>0,'exported_documents'=>0,'unavailable_documents'=>0];
    ++$providers[$provider]['matched_documents'];
    ++$providers[$provider][$status==='EXPORTED'?'exported_documents':'unavailable_documents'];
    unset($row['storage_key'],$row['etag'],$row['document_group_uuid'],$row['storage_drive_id'],$row['storage_item_id']);
    return $row;
}

/** Shared archive engine; caller owns directory lifecycle and authorizes snapshot. */
function documentAuditExportBuild(array $rows, array $criteria, string $dir, callable $retrieve, float $deadline): array
{
    documentAuditExportCheckLimits($rows);
    $zipPath = $dir . '/export.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) { throw new RuntimeException('Unable to create ZIP.', 503); }
    $manifest = []; $missing = []; $exported = 0; $providers=[];
    try {
        foreach ($rows as $i => $row) {
            if (microtime(true) >= $deadline) { throw new RuntimeException('Export timed out. Narrow the audit period.', 503); }
            $file = $dir . '/object-' . $i;
            $status = $retrieve($row, $file, $deadline);
            $row=documentAuditExportManifestRow($row,$status,$providers);
            if ($status === 'EXPORTED') {
                $path = documentAuditExportPath($row);
                if (!$zip->addFile($file, $path) || !$zip->setCompressionName($path, ZipArchive::CM_STORE)) { throw new RuntimeException('Unable to add document to ZIP.', 503); }
                $row['zip_path'] = $path; ++$exported;
                // ZipArchive reads source files at close(), so retain until then.
            } else {
                if (is_file($file)) { @unlink($file); }
                $missing[] = $row;
            }
            $manifest[] = $row;
        }
        $summary = ['criteria'=>$criteria,'timezone'=>'Africa/Lagos','generated_at_utc'=>gmdate(DATE_ATOM),'matched_documents'=>count($rows),'exported_documents'=>$exported,'unavailable_documents'=>count($missing),'outcome'=>$missing ? 'PARTIAL' : 'COMPLETE','storage_providers'=>$providers];
        if (!$zip->addFromString('Document Register.csv', documentAuditExportCsv($manifest))
            || !$zip->addFromString('Unavailable Documents.csv', documentAuditExportCsv($missing))
            || !$zip->addFromString('Export Summary.json', json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))
            || !$zip->addFromString('Document Register.xlsx', documentAuditReportWorkbook($dir.'/register.xlsx', $manifest, 'Document Register'))
            || !$zip->addFromString('Unavailable Documents.xlsx', documentAuditReportWorkbook($dir.'/unavailable.xlsx', $missing, 'Unavailable Documents'))
            || !$zip->addFromString('Export Summary.pdf', documentAuditReportPdf($summary, $manifest))) {
            throw new RuntimeException('Unable to write export reports.', 503);
        }
    } catch (Throwable $error) {
        $zip->unchangeAll(); $zip->close(); throw $error;
    }
    if (!$zip->close()) { throw new RuntimeException('Unable to finalize ZIP.', 503); }
    clearstatcache(true, $zipPath);
    $size = filesize($zipPath);
    if ($size === false || $size <= 0) { throw new RuntimeException('Unable to read completed ZIP.', 503); }
    return $summary + ['path'=>$zipPath,'archive_bytes'=>$size];
}

function documentAuditExportBeginLog(mysqli $conn, array $criteria, string $source, int $actor, array $snapshot): int
{
    $stmt = documentAuditExecute($conn, 'INSERT INTO document_audit_export_log (actor_user_id,source_app,export_scope,criteria_json,matched_documents,matched_bytes,created_at_utc) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())',
        [$actor,$source,$criteria['scope'],json_encode($criteria, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),count($snapshot['rows']),$snapshot['bytes']], 'isssii');
    $id = (int) $conn->insert_id; $stmt->close(); return $id;
}

function documentAuditExportFinishLog(mysqli $conn, int $id, ?array $result): void
{
    if ($result === null) {
        $stmt = documentAuditExecute($conn, "UPDATE document_audit_export_log SET outcome='FAILED',finished_at_utc=UTC_TIMESTAMP() WHERE id=? AND outcome='STARTED'", [$id], 'i');
    } else {
        $stmt = documentAuditExecute($conn, 'UPDATE document_audit_export_log SET outcome=?,exported_documents=?,unavailable_documents=?,archive_bytes=?,finished_at_utc=UTC_TIMESTAMP(),transfer_started_at_utc=UTC_TIMESTAMP() WHERE id=? AND outcome=\'STARTED\'',
            [$result['outcome'],$result['exported_documents'],$result['unavailable_documents'],$result['archive_bytes'],$id], 'siiii');
    }
    $affected = $stmt->affected_rows; $stmt->close();
    if ($affected !== 1) { throw new RuntimeException('Unable to record export audit outcome.', 503); }
}

function documentAuditExportRequest(mysqli $conn, string $source, int $actorId): void
{
    // Binary endpoint: avoid displaying internal warnings or compressing the ZIP again.
    @ini_set('display_errors', '0');
    @ini_set('zlib.output_compression', '0');
    $dir = null; $logId = null; $sending = false;
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { throw new RuntimeException('Method not allowed.', 405); }
        $body = file_get_contents('php://input', false, null, 0, 16385);
        if ($body === false || strlen($body) > 16384) { throw new RuntimeException('Invalid export request.', 422); }
        $input = json_decode($body, true);
        if (!is_array($input) || array_is_list($input)) { throw new RuntimeException('Send a JSON object with audit criteria.', 422); }
        $criteria = documentAuditCriteria($input, $source);
        unset($criteria['page'], $criteria['page_size']);
        documentAuditAuthorize($conn, $actorId, $source, $criteria['scope']);
        if (!class_exists('ZipArchive') || !function_exists('curl_init')) { throw new RuntimeException('PHP ZIP and cURL extensions are required.', 503); }
        $snapshot = documentAuditExportSnapshot($conn, $criteria, $source, $actorId);
        $logId = documentAuditExportBeginLog($conn, $criteria, $source, $actorId, $snapshot);
        $dir = documentAuditExportDirectory();
        $free = disk_free_space($dir);
        if ($free === false || $free < 2 * $snapshot['bytes'] + 16777216) { throw new RuntimeException('Insufficient private staging space.', 503); }
        $deadline=microtime(true)+DOCUMENT_AUDIT_EXPORT_SECONDS;
        $result = documentAuditExportBuild($snapshot['rows'], $criteria, $dir, documentAuditExportRetriever($deadline), $deadline);
        // Recheck current authorization before releasing bytes.
        documentAuditAuthorize($conn, $actorId, $source, $criteria['scope']);
        $file = fopen($result['path'], 'rb');
        if ($file === false) { throw new RuntimeException('Unable to open completed export.', 503); }
        try {
            if (headers_sent()) { throw new RuntimeException('Unexpected output before ZIP download.', 500); }
            documentAuditExportFinishLog($conn, $logId, $result);
            $sending = true;
            while (ob_get_level() > 0 && @ob_end_clean()) {}
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="Audit_' . $criteria['scope'] . '_' . $criteria['start_date'] . '_to_' . $criteria['end_date'] . ($result['outcome'] === 'PARTIAL' ? '_PARTIAL' : '') . '.zip"');
            header('Content-Length: ' . $result['archive_bytes']);
            header('X-Document-Audit-Outcome: ' . $result['outcome']);
            header('Access-Control-Expose-Headers: Content-Disposition, X-Document-Audit-Outcome');
            header('Cache-Control: private, no-store, max-age=0');
            fpassthru($file);
        } finally { fclose($file); }
    } catch (Throwable $error) {
        if ($logId !== null && !$sending) {
            try { documentAuditExportFinishLog($conn, $logId, null); } catch (Throwable) { error_log('Document audit export: unable to record failure.'); }
        }
        // Never log signed URLs, storage keys or raw R2 error messages.
        if ($dir !== null) { documentAuditExportCleanup($dir); }
        if ($sending) { error_log('Document audit export transfer interrupted.'); return; }
        $status = (int)$error->getCode();
        if ($status < 400 || $status > 599) { $status = 500; }
        if ($status >= 500) { error_log('Document audit export failed; status ' . $status); }
        jsonResponse(['status'=>'Failed','message'=>$status >= 500 ? 'Unable to generate document export. Check server configuration or narrow the audit period.' : $error->getMessage()], $status);
    } finally {
        if ($dir !== null) { documentAuditExportCleanup($dir); }
    }
}
