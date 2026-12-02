<?php

declare(strict_types=1);
require_once __DIR__.'/../includes/documentAuditJobService.php';
$count=0;
function jobCheck(bool $ok,string $label): void { global $count; if (!$ok) { throw new RuntimeException('FAIL: '.$label); } ++$count; echo 'PASS: '.$label.PHP_EOL; }
function jobReject(callable $fn,int $code): bool { try { $fn(); } catch (RuntimeException $e) { return $e->getCode()===$code; } return false; }
$id=str_repeat('a',32);
jobCheck(documentAuditJobId($id)===$id,'Valid opaque job ID');
foreach (['../secret',str_repeat('A',32),str_repeat('a',31),['id'=>$id],null] as $bad) { jobCheck(jobReject(fn()=>documentAuditJobId($bad),422),'Invalid job ID rejected'); }
$row=['file_size'=>1];
jobCheck(jobReject(fn()=>documentAuditJobPartition([]),422),'Empty snapshot rejected');
$rows=array_map(static fn($i)=>['file_size'=>1,'document_id'=>$i],range(1,51));
$p=documentAuditJobPartition($rows);
jobCheck(array_map(fn($part)=>count($part['rows']),$p['parts'])===[25,25,1] && $p['bytes']===51,'Partition by document count');
jobCheck(array_merge(...array_column($p['parts'],'rows'))===$rows,'No document lost, duplicated or reordered');
$p=documentAuditJobPartition([['file_size'=>60000000],['file_size'=>50000000],['file_size'=>50000000]]);
jobCheck(array_column($p['parts'],'bytes')===[60000000,100000000],'Partition by byte budget');
jobCheck(count(documentAuditJobPartition([['file_size'=>104857600]])['parts'])===1,'Exact single-object maximum supported');
foreach ([-1,104857601,'invalid',1.5] as $size) { jobCheck(jobReject(fn()=>documentAuditJobPartition([['file_size'=>$size]]),413),'Invalid/oversize metadata rejected'); }
jobCheck(jobReject(fn()=>documentAuditJobPartition(array_fill(0,10001,$row)),413),'Maximum job document count enforced');
jobCheck(jobReject(fn()=>documentAuditJobPartition(array_fill(0,103,['file_size'=>104857600])),413),'Maximum job byte count enforced');
$criteria=documentAuditCriteria(['start_date'=>'2026-01-01','end_date'=>'2026-06-30','scope'=>'both'],'acctlab');
$job=['id'=>$id,'source_app'=>'acctlab','export_scope'=>'both','status'=>'PROCESSING','total_documents'=>'51','total_bytes'=>'51','total_parts'=>'3','processed_documents'=>'25','exported_documents'=>'24','unavailable_documents'=>'1','completed_parts'=>'1','archive_bytes'=>'100','criteria_json'=>json_encode($criteria),'snapshot_json'=>'secret','storage_key'=>'secret','actor_user_id'=>123];
$public=documentAuditJobPublic($job);
jobCheck($public['progress_percent']===49 && $public['total_documents']===51 && !$public['downloadable'],'Progress computed from committed parts');
jobCheck(!array_key_exists('snapshot_json',$public) && !array_key_exists('storage_key',$public) && !array_key_exists('actor_user_id',$public) && !array_key_exists('criteria_json',$public),'Public payload excludes internal fields');
$ready=array_replace($job,['status'=>'READY','processed_documents'=>51]);
jobCheck(documentAuditJobPublic($ready)['downloadable'] && documentAuditJobPublic($ready)['progress_percent']===100,'Ready archive downloadable');
$partial=array_replace($ready,['status'=>'PARTIAL']);
jobCheck(documentAuditJobPublic($partial)['downloadable'],'Partial archive downloadable');
$expired=array_replace($ready,['is_expired'=>1]);
jobCheck(documentAuditJobPublic($expired)['status']==='EXPIRED' && !documentAuditJobPublic($expired)['downloadable'],'Expired archive blocked even before cron cleanup');
jobCheck(documentAuditJobFilename($partial,2)==='Audit_both_2026-01-01_to_2026-06-30_part-002-of-003_PARTIAL.zip','Deterministic labeled part filename');
$root=sys_get_temp_dir().'/audit-job-regression-'.bin2hex(random_bytes(8));
mkdir($root,0700); $old=getenv('DOCUMENT_AUDIT_JOB_DIR');
try {
    putenv('DOCUMENT_AUDIT_JOB_DIR='.$root);
    jobCheck(documentAuditJobRoot()===realpath($root),'Private persistent root accepted');
    $dir=documentAuditJobDir($root,$id,true);
    jobCheck(is_dir($dir) && (fileperms($dir)&0777)===0700,'Private job directory created');
    jobCheck(documentAuditJobArchive($dir,1)===$dir.'/part-1.zip','Fixed archive path');
    jobCheck(jobReject(fn()=>documentAuditJobArchive($dir,0),422),'Invalid part rejected');
    rmdir($dir);
    symlink('/tmp',$dir);
    jobCheck(jobReject(fn()=>documentAuditJobDir($root,$id),503),'Symlink job path refused');
    unlink($dir);
    chmod($root,0755); clearstatcache(true,$root);
    jobCheck(jobReject(fn()=>documentAuditJobRoot(),503),'Public-readable root refused');
    chmod($root,0700); clearstatcache(true,$root);
    $oldWeb=$_SERVER['DOCUMENT_ROOT']??null;
    $_SERVER['DOCUMENT_ROOT']=dirname($root);
    try { jobCheck(jobReject(fn()=>documentAuditJobRoot(),503),'Root inside web document tree refused'); }
    finally { if ($oldWeb===null) { unset($_SERVER['DOCUMENT_ROOT']); } else { $_SERVER['DOCUMENT_ROOT']=$oldWeb; } }
    $lock=fopen($root.'/.worker.lock','c'); $other=fopen($root.'/.worker.lock','c');
    jobCheck(flock($lock,LOCK_EX|LOCK_NB) && !flock($other,LOCK_EX|LOCK_NB),'Concurrent worker lock excluded');
    fclose($lock); jobCheck(flock($other,LOCK_EX|LOCK_NB),'Worker lock released on close'); fclose($other); unlink($root.'/.worker.lock');
} finally { rmdir($root); $old===false?putenv('DOCUMENT_AUDIT_JOB_DIR'):putenv('DOCUMENT_AUDIT_JOB_DIR='.$old); }
$base=dirname(__DIR__); $index=file_get_contents($base.'/index.php');
foreach (['reports','procurement/reports'] as $route) {
    foreach (['jobs','jobs/download'] as $path) { jobCheck(str_contains($index,"'/{$route}/document-audit/{$path}'"),'Endpoint registered '.$route.'/'.$path); }
    foreach (['documentAuditJobs.php','documentAuditJobDownload.php'] as $file) { $contents=file_get_contents($base.'/routes/'.$route.'/'.$file); jobCheck(str_contains($contents,$route==='reports'?'requireSuperAdmin()':'procurementRequireSuperAdmin($conn)'),'App-specific auth '.$route.'/'.$file); }
}
$sql=file_get_contents($base.'/database/20261202_document_audit_batch3.sql');
jobCheck(substr_count($sql,'CREATE TABLE IF NOT EXISTS')===3 && !preg_match('/\b(DROP|ALTER|DELETE|TRUNCATE)\b/i',$sql),'Additive three-table migration');
$service=file_get_contents($base.'/includes/documentAuditJobService.php');
jobCheck(str_contains($service,"WHERE id=? AND source_app=? AND actor_user_id=?"),'Job lookup scoped to requester and originating app');
jobCheck(str_contains($service,"WHERE job_id=? AND part_number=? AND status='RUNNING'") && str_contains($service,'processed_documents=processed_documents+?'),'Atomic part completion and aggregate progress SQL');
jobCheck(str_contains($service,'document_audit_job_download_log') && str_contains($service,'fpassthru($file)'),'Download audit log and streamed file');
jobCheck(str_contains($service,"snapshot_json=NULL") && str_contains($service,"cleaned_at_utc=UTC_TIMESTAMP()"),'Expiry clears private snapshots and marks cleanup');
jobCheck(str_contains($service,'accountNotificationPublish($conn,$notification)') && str_contains($service,'procurementNotificationPublish($conn,$notification)'),'Both existing notification publishers wired');
$worker=file_get_contents($base.'/cron/processDocumentAuditJobs.php');
jobCheck(str_contains($worker,"PHP_SAPI !== 'cli'"),'Worker CLI-only');
echo "$count checks passed (pure PHP/filesystem/static checks; no live DB, notification delivery or R2).\n";
