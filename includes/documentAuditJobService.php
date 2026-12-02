<?php

declare(strict_types=1);
require_once __DIR__ . '/documentAuditExportService.php';

const DOCUMENT_AUDIT_JOB_MAX_DOCUMENTS = 10000;
const DOCUMENT_AUDIT_JOB_MAX_BYTES = 10737418240; // 10 GiB per job
const DOCUMENT_AUDIT_JOB_PART_DOCUMENTS = 25;
const DOCUMENT_AUDIT_JOB_MAX_ATTEMPTS = 3;
const DOCUMENT_AUDIT_JOB_PART_SECONDS = 450;

function documentAuditJobId(mixed $id): string
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new RuntimeException('Invalid export job ID.', 422);
    }
    return $id;
}

// Explicit persistent private storage, not the transient PHP temp directory.
function documentAuditJobRoot(): string
{
    $configured = (string) envValue('DOCUMENT_AUDIT_JOB_DIR', '');
    $windows = documentAuditWindows();
    $root = documentAuditAbsolutePath($configured, $windows) ? realpath($configured) : false;
    if ($root === false || documentAuditIsFilesystemRoot($root, $windows) || !is_dir($root) || !is_writable($root)
        || is_link($configured) || (!$windows && (fileperms($root) & 0077) !== 0)) {
        throw new RuntimeException('Configure a persistent private audit job directory (0700 on Unix; restricted NTFS ACL on Windows).', 503);
    }
    // On Windows, the operator must restrict the directory ACL before use.
    documentAuditAssertOutsideWebRoot($root);
    return $root;
}

function documentAuditJobDir(string $root, string $id, bool $create = false): string
{
    $dir = $root . '/job-' . documentAuditJobId($id);
    if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) { throw new RuntimeException('Invalid job storage.', 503); }
    if ($create && !is_dir($dir) && !mkdir($dir, 0700)) { throw new RuntimeException('Unable to create job storage.', 503); }
    return $dir;
}

function documentAuditJobArchive(string $dir, int $part): string
{
    if ($part < 1 || $part > DOCUMENT_AUDIT_JOB_MAX_DOCUMENTS) { throw new RuntimeException('Invalid part number.', 422); }
    return $dir . '/part-' . $part . '.zip';
}

function documentAuditJobFilename(array $job, int $part): string
{
    $criteria = json_decode($job['criteria_json'], true, 512, JSON_THROW_ON_ERROR);
    return sprintf('Audit_%s_%s_to_%s_part-%03d-of-%03d%s.zip', $job['export_scope'], $criteria['start_date'], $criteria['end_date'], $part, (int)$job['total_parts'], $job['status'] === 'PARTIAL' ? '_PARTIAL' : '');
}

// Greedy deterministic partitioning, preserving snapshot order; no document split.
function documentAuditJobPartition(array $rows): array
{
    if (!$rows) { throw new RuntimeException('No documents match the selected audit criteria.', 422); }
    if (count($rows) > DOCUMENT_AUDIT_JOB_MAX_DOCUMENTS) { throw new RuntimeException('Maximum 10,000 documents per job. Narrow the audit period.', 413); }
    $parts = []; $part = []; $bytes = 0; $total = 0;
    foreach ($rows as $row) {
        $size = filter_var($row['file_size'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>DOCUMENT_AUDIT_EXPORT_MAX_BYTES]]);
        if ($size === false) { throw new RuntimeException('A document exceeds the 100 MiB per-file limit or has invalid size metadata.', 413); }
        if ($size > DOCUMENT_AUDIT_JOB_MAX_BYTES - $total) { throw new RuntimeException('Maximum 10 GiB per job. Narrow the audit period.', 413); }
        if ($part && (count($part) >= DOCUMENT_AUDIT_JOB_PART_DOCUMENTS || $size > DOCUMENT_AUDIT_EXPORT_MAX_BYTES - $bytes)) {
            $parts[] = ['rows'=>$part,'bytes'=>$bytes]; $part = []; $bytes = 0;
        }
        $part[] = $row; $bytes += $size; $total += $size;
    }
    if ($part) { $parts[] = ['rows'=>$part,'bytes'=>$bytes]; }
    return ['parts'=>$parts,'bytes'=>$total];
}

function documentAuditJobRows(mysqli $conn, array $criteria): array
{
    $zone = $criteria['scope'] === 'acctlab' ? '+01:00' : documentAuditProcurementTimezone();
    [$sql,$params] = documentAuditDiscoveryQuery($criteria,$zone,true);
    $limit = DOCUMENT_AUDIT_JOB_MAX_DOCUMENTS + 1;
    $stmt = documentAuditExecute($conn,"SELECT * FROM ({$sql}) q ORDER BY application,module,owner_id,document_id LIMIT {$limit}",$params);
    try { $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); } finally { $stmt->close(); }
    if (count($rows) > DOCUMENT_AUDIT_JOB_MAX_DOCUMENTS) { throw new RuntimeException('Maximum 10,000 documents per job. Narrow the audit period.', 413); }
    foreach ($rows as &$row) {
        $tz = $row['application'] === 'acctlab' ? 'UTC' : $zone;
        $row['uploaded_at'] = (new DateTimeImmutable($row['uploaded_at'],new DateTimeZone($tz)))->setTimezone(new DateTimeZone('Africa/Lagos'))->format(DATE_ATOM);
    }
    unset($row);
    return $rows;
}

function documentAuditJobSelect(mysqli $conn, string $sql, array $params = [], string $types = ''): array
{
    $stmt = documentAuditExecute($conn,$sql,$params,$types);
    try { return $stmt->get_result()->fetch_all(MYSQLI_ASSOC); } finally { $stmt->close(); }
}

function documentAuditJobWrite(mysqli $conn, string $sql, array $params = [], string $types = ''): int
{
    $stmt = documentAuditExecute($conn,$sql,$params,$types);
    try { return $stmt->affected_rows; } finally { $stmt->close(); }
}

function documentAuditJobCreate(mysqli $conn, array $criteria, string $source, int $actor): array
{
    documentAuditAuthorize($conn,$actor,$source,$criteria['scope']);
    documentAuditJobRoot();
    if (!class_exists('ZipArchive') || !function_exists('curl_init')) { throw new RuntimeException('PHP ZIP and cURL extensions are required.',503); }
    procurementDocumentR2Config();
    unset($criteria['page'],$criteria['page_size']);
    $id = bin2hex(random_bytes(16));
    $conn->begin_transaction();
    try {
        // Serialize submissions by the same user, across both applications.
        documentAuditJobSelect($conn,'SELECT id FROM user_table WHERE id=? FOR UPDATE',[$actor],'i');
        documentAuditAuthorize($conn,$actor,$source,$criteria['scope']);
        $active = documentAuditJobSelect($conn,"SELECT id FROM document_audit_jobs WHERE actor_user_id=? AND status IN ('QUEUED','PROCESSING') AND expires_at_utc>UTC_TIMESTAMP() LIMIT 2",[$actor],'i');
        if (count($active) >= 2) { throw new RuntimeException('You already have two active audit exports. Wait for one to finish.',429); }
        $rows = documentAuditJobRows($conn,$criteria);
        $partition = documentAuditJobPartition($rows);
        $parts = $partition['parts'];
        documentAuditJobWrite($conn,"INSERT INTO document_audit_jobs (id,actor_user_id,source_app,export_scope,criteria_json,total_documents,total_bytes,total_parts,created_at_utc,updated_at_utc,expires_at_utc) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY))",
            [$id,$actor,$source,$criteria['scope'],json_encode($criteria,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),count($rows),$partition['bytes'],count($parts)],'sisssiii');
        foreach ($parts as $i=>$part) {
            documentAuditJobWrite($conn,'INSERT INTO document_audit_job_parts (job_id,part_number,snapshot_json,document_count,estimated_bytes) VALUES (?,?,?,?,?)',[$id,$i+1,json_encode($part['rows'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),count($part['rows']),$part['bytes']],'sisii');
        }
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
    return documentAuditJobDetail($conn,$id,$source,$actor);
}

function documentAuditJobOwned(mysqli $conn, string $id, string $source, int $actor): array
{
    $rows = documentAuditJobSelect($conn,'SELECT *, (expires_at_utc<=UTC_TIMESTAMP()) AS is_expired FROM document_audit_jobs WHERE id=? AND source_app=? AND actor_user_id=?', [documentAuditJobId($id),$source,$actor],'ssi');
    if (!$rows) { throw new RuntimeException('Audit export not found.',404); }
    $job = $rows[0];
    documentAuditAuthorize($conn,$actor,$source,$job['export_scope']);
    return $job;
}

// Explicit allowlist: never return snapshot JSON, storage keys, paths or credentials.
function documentAuditJobPublic(array $job): array
{
    $out = array_intersect_key($job,array_flip(['id','source_app','export_scope','status','total_documents','total_bytes','total_parts','processed_documents','exported_documents','unavailable_documents','completed_parts','archive_bytes','error_message','created_at_utc','updated_at_utc','finished_at_utc','expires_at_utc']));
    foreach (['total_documents','total_bytes','total_parts','processed_documents','exported_documents','unavailable_documents','completed_parts','archive_bytes'] as $field) { $out[$field]=(int)$out[$field]; }
    if (!empty($job['is_expired'])) { $out['status']='EXPIRED'; }
    $out['criteria'] = json_decode($job['criteria_json'],true,512,JSON_THROW_ON_ERROR);
    $out['progress_percent'] = $out['total_documents'] > 0 ? min(100,(int)floor(100*$out['processed_documents']/$out['total_documents'])) : 0;
    $out['downloadable'] = in_array($out['status'],['READY','PARTIAL'],true);
    return $out;
}

function documentAuditJobDetail(mysqli $conn, string $id, string $source, int $actor): array
{
    $job = documentAuditJobOwned($conn,$id,$source,$actor);
    $out = documentAuditJobPublic($job);
    $parts = documentAuditJobSelect($conn,'SELECT part_number,document_count,estimated_bytes,status,exported_documents,unavailable_documents,archive_bytes,finished_at_utc FROM document_audit_job_parts WHERE job_id=? ORDER BY part_number',[$id],'s');
    foreach ($parts as &$part) {
        foreach (['part_number','document_count','estimated_bytes','exported_documents','unavailable_documents','archive_bytes'] as $field) { $part[$field]=(int)$part[$field]; }
        $part['downloadable']=$out['downloadable'] && $part['status']==='DONE';
        $part['filename']=$part['downloadable'] ? documentAuditJobFilename($job,$part['part_number']) : null;
    }
    unset($part);
    return $out+['parts'=>$parts];
}

function documentAuditJobHistory(mysqli $conn, string $source, int $actor, array $query): array
{
    documentAuditAuthorize($conn,$actor,$source,$source);
    $scopes = [$source];
    if (documentAuditAccountRole($conn,$actor) && documentAuditProcurementRole($conn,$actor)) { $scopes=['acctlab','procuredesk','both']; }
    $page=documentAuditInteger($query,'page',1,100000); $size=documentAuditInteger($query,'page_size',20,100);
    $in=implode(',',array_fill(0,count($scopes),'?'));
    $where="actor_user_id=? AND source_app=? AND export_scope IN ({$in})";
    $params=[$actor,$source,...$scopes]; $types='is'.str_repeat('s',count($scopes));
    $total=(int)documentAuditJobSelect($conn,"SELECT COUNT(*) AS n FROM document_audit_jobs WHERE {$where}",$params,$types)[0]['n'];
    $rows=documentAuditJobSelect($conn,"SELECT *, (expires_at_utc<=UTC_TIMESTAMP()) AS is_expired FROM document_audit_jobs WHERE {$where} ORDER BY created_at_utc DESC,id DESC LIMIT ? OFFSET ?",[...$params,$size,($page-1)*$size],$types.'ii');
    return ['jobs'=>array_map('documentAuditJobPublic',$rows),'total'=>$total,'page'=>$page,'page_size'=>$size];
}

function documentAuditJobDownload(mysqli $conn, string $id, int $part, string $source, int $actor): void
{
    $job=documentAuditJobOwned($conn,$id,$source,$actor);
    if (!empty($job['is_expired'])) { throw new RuntimeException('This export has expired.',410); }
    if (!in_array($job['status'],['READY','PARTIAL'],true)) { throw new RuntimeException('This export is not ready.',409); }
    $rows=documentAuditJobSelect($conn,"SELECT archive_bytes FROM document_audit_job_parts WHERE job_id=? AND part_number=? AND status='DONE'",[$id,$part],'si');
    if (!$rows) { throw new RuntimeException('Archive part not found.',404); }
    $path=documentAuditJobArchive(documentAuditJobDir(documentAuditJobRoot(),$id),$part);
    $file=(!is_link($path) && is_file($path)) ? @fopen($path,'rb') : false;
    if ($file===false) { throw new RuntimeException('Archive unavailable. Generate a new export.',410); }
    try {
        $size=(int)$rows[0]['archive_bytes'];
        if ((fstat($file)['size'] ?? -1)!==$size || $size<=0) { throw new RuntimeException('Archive unavailable. Generate a new export.',410); }
        $filename=documentAuditJobFilename($job,$part);
        if (headers_sent()) { throw new RuntimeException('Unexpected output before download.',500); }
        // Recheck authorization and expiry immediately before recording transfer start.
        $job=documentAuditJobOwned($conn,$id,$source,$actor);
        if (!empty($job['is_expired']) || !in_array($job['status'],['READY','PARTIAL'],true)) { throw new RuntimeException('This export is no longer available.',410); }
        documentAuditJobWrite($conn,'INSERT INTO document_audit_job_download_log (job_id,part_number,actor_user_id,source_app,archive_bytes,started_at_utc) VALUES (?,?,?,?,?,UTC_TIMESTAMP())',[$id,$part,$actor,$source,$size],'siisi');
        @ini_set('display_errors','0'); @ini_set('zlib.output_compression','0');
        while (ob_get_level()>0 && @ob_end_clean()) {}
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('Content-Length: '.$size);
        header('X-Document-Audit-Outcome: '.($job['status']==='READY'?'COMPLETE':'PARTIAL'));
        header('Access-Control-Expose-Headers: Content-Disposition, X-Document-Audit-Outcome');
        header('Cache-Control: private, no-store, max-age=0');
        fpassthru($file);
    } finally { fclose($file); }
}

function documentAuditJobRequest(mysqli $conn, string $source, int $actor, bool $download = false): void
{
    @ini_set('display_errors','0');
    try {
        header('Cache-Control: private, no-store, max-age=0');
        $method=$_SERVER['REQUEST_METHOD']??'';
        if ($download) {
            if ($method!=='GET') { throw new RuntimeException('Method not allowed.',405); }
            if (!isset($_GET['part'])) { throw new RuntimeException('Part number is required.',422); }
            documentAuditJobDownload($conn,documentAuditJobId($_GET['id']??null),documentAuditInteger($_GET,'part',1,DOCUMENT_AUDIT_JOB_MAX_DOCUMENTS),$source,$actor);
            return;
        }
        if ($method==='GET') {
            $data=isset($_GET['id']) ? documentAuditJobDetail($conn,documentAuditJobId($_GET['id']),$source,$actor) : documentAuditJobHistory($conn,$source,$actor,$_GET);
            jsonResponse(['status'=>'Success','data'=>$data]);
        }
        if ($method!=='POST') { throw new RuntimeException('Method not allowed.',405); }
        $body=file_get_contents('php://input',false,null,0,16385);
        if ($body===false || strlen($body)>16384) { throw new RuntimeException('Invalid export request.',422); }
        $input=json_decode($body,true);
        if (!is_array($input) || array_is_list($input)) { throw new RuntimeException('Send a JSON object with audit criteria.',422); }
        $data=documentAuditJobCreate($conn,documentAuditCriteria($input,$source),$source,$actor);
        jsonResponse(['status'=>'Success','data'=>$data],202);
    } catch (Throwable $e) {
        if (headers_sent()) { error_log('Audit archive transfer interrupted.'); return; }
        $status=(int)$e->getCode(); if ($status<400 || $status>599) { $status=500; }
        if ($status>=500) { error_log('Document audit jobs request failed; status '.$status); }
        jsonResponse(['status'=>'Failed','message'=>$status>=500?'Unable to access audit exports. Check server configuration.':$e->getMessage()],$status);
    }
}

// Worker only: expires DB access first, then removes only known job directories.
// Cleanup remains retryable when disk deletion fails. History and download logs remain.
function documentAuditJobCleanup(mysqli $conn, string $root): int
{
    documentAuditJobWrite($conn,"UPDATE document_audit_jobs SET status='EXPIRED',updated_at_utc=UTC_TIMESTAMP() WHERE expires_at_utc<=UTC_TIMESTAMP() AND status<>'EXPIRED'");
    $jobs=documentAuditJobSelect($conn,"SELECT id FROM document_audit_jobs WHERE status='EXPIRED' AND cleaned_at_utc IS NULL ORDER BY expires_at_utc LIMIT 30");
    $cleaned=0;
    foreach ($jobs as $job) {
        $id=$job['id']; $dir=documentAuditJobDir($root,$id);
        if (is_dir($dir)) {
            foreach (new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->getFilename()==='work' && $entry->isDir() && !$entry->isLink()) { documentAuditExportCleanup($entry->getPathname()); }
                elseif ($entry->isFile() || $entry->isLink()) { @unlink($entry->getPathname()); }
            }
            @rmdir($dir);
        }
        if (file_exists($dir)) { continue; }
        $conn->begin_transaction();
        try {
            documentAuditJobWrite($conn,'UPDATE document_audit_job_parts SET snapshot_json=NULL WHERE job_id=?',[$id],'s');
            documentAuditJobWrite($conn,'UPDATE document_audit_jobs SET cleaned_at_utc=UTC_TIMESTAMP() WHERE id=?',[$id],'s');
            $conn->commit(); ++$cleaned;
        } catch (Throwable $e) { $conn->rollback(); throw $e; }
    }
    return $cleaned;
}

function documentAuditJobFail(mysqli $conn, string $id, string $message): void
{
    $conn->begin_transaction();
    try {
        documentAuditJobWrite($conn,"UPDATE document_audit_jobs SET status='FAILED',error_message=?,finished_at_utc=UTC_TIMESTAMP(),updated_at_utc=UTC_TIMESTAMP(),expires_at_utc=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY) WHERE id=? AND status IN ('QUEUED','PROCESSING')",[$message,$id],'ss');
        documentAuditJobWrite($conn,"UPDATE document_audit_job_parts SET status=CASE WHEN status='DONE' THEN 'DONE' ELSE 'FAILED' END,snapshot_json=NULL WHERE job_id=?",[$id],'s');
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); throw $e; }
}

// Exactly one worker holds the shared private-root flock on a single host.
// A committed part is never rebuilt; an interrupted, uncommitted part is retried.
function documentAuditJobProcessOne(mysqli $conn, string $root): string
{
    $jobs=documentAuditJobSelect($conn,"SELECT * FROM document_audit_jobs WHERE status IN ('QUEUED','PROCESSING') AND expires_at_utc>UTC_TIMESTAMP() ORDER BY updated_at_utc,id LIMIT 1");
    if (!$jobs) { return 'IDLE'; }
    $job=$jobs[0]; $id=$job['id'];
    try { documentAuditAuthorize($conn,(int)$job['actor_user_id'],$job['source_app'],$job['export_scope']); }
    catch (RuntimeException $e) {
        if ($e->getCode()!==403) { throw $e; }
        documentAuditJobFail($conn,$id,'Export access was revoked.'); return 'FAILED';
    }
    $parts=documentAuditJobSelect($conn,"SELECT * FROM document_audit_job_parts WHERE job_id=? AND status IN ('PENDING','RUNNING') ORDER BY part_number LIMIT 1",[$id],'s');
    if (!$parts) { documentAuditJobFail($conn,$id,'Export snapshot is incomplete. Generate a new export.'); return 'FAILED'; }
    $part=$parts[0]; $number=(int)$part['part_number'];
    if ((int)$part['attempts']>=DOCUMENT_AUDIT_JOB_MAX_ATTEMPTS) { documentAuditJobFail($conn,$id,'Archive generation was interrupted repeatedly. Generate a new export.'); return 'FAILED'; }
    // Fail configuration checks before consuming an attempt.
    if (!class_exists('ZipArchive') || !function_exists('curl_init')) { throw new RuntimeException('PHP ZIP and cURL extensions required.'); }
    procurementDocumentR2Config();
    $dir=documentAuditJobDir($root,$id,true); $work=$dir.'/work';
    if (is_link($work)) { throw new RuntimeException('Invalid staging directory.'); }
    if (is_dir($work)) { documentAuditExportCleanup($work); }
    $final=documentAuditJobArchive($dir,$number);
    // A crash after rename but before DB commit can leave an unpublished archive.
    if ((file_exists($final)||is_link($final)) && !unlink($final)) { throw new RuntimeException('Unable to remove uncommitted archive.'); }
    $free=disk_free_space($root);
    if ($free===false || $free < 2*(int)$part['estimated_bytes']+16777216) {
        documentAuditJobFail($conn,$id,'Insufficient private archive storage. Free space and generate a new export.'); return 'FAILED';
    }
    if (!mkdir($work,0700)) { throw new RuntimeException('Unable to create staging directory.'); }
    $conn->begin_transaction();
    try {
        documentAuditJobWrite($conn,"UPDATE document_audit_job_parts SET status='RUNNING',attempts=attempts+1 WHERE job_id=? AND part_number=?",[$id,$number],'si');
        documentAuditJobWrite($conn,"UPDATE document_audit_jobs SET status='PROCESSING',error_message=NULL,updated_at_utc=UTC_TIMESTAMP() WHERE id=?",[$id],'s');
        $conn->commit();
    } catch (Throwable $e) { $conn->rollback(); documentAuditExportCleanup($work); throw $e; }
    try {
        $rows=json_decode((string)$part['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($rows) || count($rows)!==(int)$part['document_count'] || documentAuditExportCheckLimits($rows)!==(int)$part['estimated_bytes']) { throw new RuntimeException('Invalid stored snapshot.'); }
        $criteria=json_decode($job['criteria_json'],true,512,JSON_THROW_ON_ERROR);
        $criteria['archive_part']=$number; $criteria['archive_parts']=(int)$job['total_parts']; $criteria['export_job_id']=$id;
        $result=documentAuditExportBuild($rows,$criteria,$work,'documentAuditExportRetrieve',microtime(true)+DOCUMENT_AUDIT_JOB_PART_SECONDS);
        if ((!documentAuditWindows() && !chmod($result['path'],0600)) || !rename($result['path'],$final)) { throw new RuntimeException('Unable to publish archive.'); }
        // Source staging files are no longer needed after ZIP close and rename.
        documentAuditExportCleanup($work);
        documentAuditAuthorize($conn,(int)$job['actor_user_id'],$job['source_app'],$job['export_scope']);
        $conn->begin_transaction();
        try {
            // Mark this part and increment counts atomically, preventing double-counting on restart.
            $changed=documentAuditJobWrite($conn,"UPDATE document_audit_job_parts SET status='DONE',snapshot_json=NULL,exported_documents=?,unavailable_documents=?,archive_bytes=?,finished_at_utc=UTC_TIMESTAMP() WHERE job_id=? AND part_number=? AND status='RUNNING'",[$result['exported_documents'],$result['unavailable_documents'],$result['archive_bytes'],$id,$number],'iiisi');
            if ($changed!==1) { throw new RuntimeException('Unable to commit archive part.'); }
            $complete=(int)$job['completed_parts']+1===(int)$job['total_parts'];
            $status=$complete ? (((int)$job['unavailable_documents']+$result['unavailable_documents'])>0?'PARTIAL':'READY') : 'PROCESSING';
            $changed=documentAuditJobWrite($conn,"UPDATE document_audit_jobs SET processed_documents=processed_documents+?,exported_documents=exported_documents+?,unavailable_documents=unavailable_documents+?,archive_bytes=archive_bytes+?,completed_parts=completed_parts+1,status=?,updated_at_utc=UTC_TIMESTAMP(),finished_at_utc=IF(?=1,UTC_TIMESTAMP(),NULL),expires_at_utc=IF(?=1,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),expires_at_utc) WHERE id=? AND status='PROCESSING' AND expires_at_utc>UTC_TIMESTAMP()",[(int)$part['document_count'],$result['exported_documents'],$result['unavailable_documents'],$result['archive_bytes'],$status,(int)$complete,(int)$complete,$id],'iiiisiis');
            if ($changed!==1) { throw new RuntimeException('Job expired before publication.'); }
            $conn->commit();
        } catch (Throwable $e) { $conn->rollback(); throw $e; }
        return $status;
    } catch (Throwable $e) {
        // Never delete the final archive here: a lost DB connection at COMMIT
        // can be ambiguous. On the next run only uncommitted parts are removed.
        if ($e instanceof mysqli_sql_exception) { throw $e; }
        if ($e->getCode()===403) { documentAuditJobFail($conn,$id,'Export access was revoked.'); return 'FAILED'; }
        if ((int)$part['attempts']+1>=DOCUMENT_AUDIT_JOB_MAX_ATTEMPTS) {
            documentAuditJobFail($conn,$id,'Archive generation failed after three attempts. Generate a new export.'); return 'FAILED';
        }
        documentAuditJobWrite($conn,"UPDATE document_audit_jobs SET error_message='Archive part will be retried automatically.',updated_at_utc=UTC_TIMESTAMP() WHERE id=?",[$id],'s');
        return 'RETRY';
    } finally { documentAuditExportCleanup($work); }
}

function documentAuditJobNotify(mysqli $conn): void
{
    $jobs=documentAuditJobSelect($conn,"SELECT id,actor_user_id,source_app,export_scope,status FROM document_audit_jobs WHERE status IN ('READY','PARTIAL','FAILED') AND notified_at_utc IS NULL AND expires_at_utc>UTC_TIMESTAMP() ORDER BY finished_at_utc LIMIT 10");
    foreach ($jobs as $job) {
        try {
            try { documentAuditAuthorize($conn,(int)$job['actor_user_id'],$job['source_app'],$job['export_scope']); }
            catch (RuntimeException $e) {
                if ($e->getCode()!==403) { throw $e; }
                // Do not notify a user who no longer has access.
                documentAuditJobWrite($conn,'UPDATE document_audit_jobs SET notified_at_utc=UTC_TIMESTAMP() WHERE id=?',[$job['id']],'s'); continue;
            }
            $notification=['type'=>'document_audit_export','title'=>'Document audit export '.$job['status'],
                'message'=>match($job['status']) {'READY'=>'Your audit export is ready to download.','PARTIAL'=>'Your audit export is ready with unavailable documents. Review the included reports.',default=>'Your audit export failed. Review the export history.'},
                'severity'=>match($job['status']) {'READY'=>'success','PARTIAL'=>'warning',default=>'error'},
                'recipient_ids'=>[(int)$job['actor_user_id']], 'source_app'=>$job['source_app'],'category'=>'reports',
                'entity_type'=>'document_audit_job','entity_id'=>$job['id'],'dedupe_key'=>'document-audit-'.$job['id'],
                'route'=>'/reports/document-audit'];
            if ($job['source_app']==='acctlab') { require_once __DIR__.'/accountNotificationService.php'; accountNotificationPublish($conn,$notification); }
            else { require_once __DIR__.'/procurementNotificationService.php'; procurementNotificationPublish($conn,$notification); }
            documentAuditJobWrite($conn,'UPDATE document_audit_jobs SET notified_at_utc=UTC_TIMESTAMP() WHERE id=?',[$job['id']],'s');
        } catch (Throwable) { error_log('Document audit notification could not be published; will retry.'); }
    }
}

function documentAuditJobWorker(mysqli $conn): array
{
    $root=documentAuditJobRoot();
    $lockPath=$root.'/.worker.lock';
    if (is_link($lockPath)) { throw new RuntimeException('Invalid worker lock.'); }
    $lock=fopen($lockPath,'c');
    if ($lock===false) { throw new RuntimeException('Unable to open worker lock.'); }
    try {
        if (!flock($lock,LOCK_EX|LOCK_NB)) { return ['status'=>'BUSY']; }
        $cleaned=documentAuditJobCleanup($conn,$root);
        $status=documentAuditJobProcessOne($conn,$root);
        documentAuditJobNotify($conn);
        return ['status'=>$status,'expired_cleaned'=>$cleaned];
    } finally { fclose($lock); }
}
