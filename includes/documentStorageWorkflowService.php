<?php

declare(strict_types=1);

require_once __DIR__ . '/documentStorageProviderService.php';

/** Shared workflow helpers; only callable after existing route/owner authorization. */
function documentWorkflowUploadConfig(mysqli $conn): array
{
    $provider = DocumentStorageProviderService::activeProvider($conn);
    if ($provider === 'r2') return ['provider' => $provider] + procurementDocumentR2Config();
    SharePointStorageClient::fromEnvironment();
    return ['provider' => $provider, 'upload_ttl' => 1800];
}

function documentWorkflowConfigured(string $provider): bool
{
    if ($provider === 'r2') return procurementDocumentR2Configured();
    try { SharePointStorageClient::fromEnvironment(); return true; }
    catch (Throwable) { return false; }
}

function documentWorkflowIntent(array $config, string $key, string $mime): array
{
    $provider = DocumentStorageProviderService::normalizeProvider($config['provider'] ?? null);
    if ($provider === 'r2') return ['storage_provider'=>'r2','upload_method'=>'signed_put'] + procurementDocumentPresignR2('PUT', $key, (int) $config['upload_ttl'], $mime);
    return ['storage_provider'=>'sharepoint','upload_method'=>'api_multipart','url'=>null,'required_headers'=>[], 'expires_in'=>$config['upload_ttl'], 'expires_at'=>gmdate('c',time()+$config['upload_ttl'])];
}

/** Upload under the existing pending-row lock. Persist the remote identity before finalization.
 * No caller-supplied provider, remote path, item ID or ETag is accepted. */
function documentWorkflowReceiveSharePoint(mysqli $conn, string $table, int $id, array $actor, ?array $file, callable $fetch): array
{
    if (!in_array($table, ['account_documents','procurement_purchase_documents'], true)) throw new LogicException('Invalid document table.');
    $meta = null; $commitAttempted = false; $engine = new DocumentStorageProviderService();
    $conn->begin_transaction();
    try {
        // Lock the document row only; do not hold the purchase row during a network upload.
        $lock = $conn->prepare("SELECT * FROM {$table} WHERE id=? FOR UPDATE");
        $lock->bind_param('i', $id);
        $lock->execute();
        $doc = $lock->get_result()->fetch_assoc();
        $lock->close();
        if (!$doc || DocumentStorageProviderService::providerForDocument($doc) !== 'sharepoint' || $doc['status'] !== 'PENDING_UPLOAD' || (int)$doc['uploaded_by_user_id'] !== (int)($actor['id'] ?? 0) || (int)($actor['id'] ?? 0) < 1) throw new RuntimeException('This upload is not available to the current user.', 409);
        if ((procurementDocumentUtcSqlTimestamp($doc['upload_expires_at'] ?? null) ?? 0) < time()) throw new RuntimeException('The upload session expired. Please start again.', 409);
        if (empty($doc['storage_item_id'])) {
            $path = $file['tmp_name'] ?? '';
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path) || (int)filesize($path) !== (int)$doc['file_size']) throw new RuntimeException('A complete file matching the approved upload is required. Check PHP upload limits.', 422);
            // Previewable types are verified from actual bytes, not the browser MIME header.
            if (in_array($doc['file_extension'], procurementDocumentPreviewableExtensions(), true)) {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
                if (!is_string($mime) || !in_array(procurementDocumentNormalizeMime($mime), $doc['file_extension'] === 'csv' ? ['text/plain','text/csv','application/csv'] : [procurementDocumentNormalizeMime($doc['mime_type'])], true)) throw new RuntimeException('The uploaded content does not match the approved document type.', 422);
            }
            $meta = $engine->uploadSharePoint($doc['storage_key'], $path, (int)$doc['file_size']);
            $candidate = array_replace($doc, ['storage_drive_id'=>$meta['storage_drive_id'], 'storage_item_id'=>$meta['storage_item_id'], 'etag'=>$meta['etag']]);
            $verified = $engine->verify($candidate);
            $stmt = $conn->prepare("UPDATE {$table} SET storage_drive_id=?, storage_item_id=?, etag=?, upload_expires_at=DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE) WHERE id=? AND status='PENDING_UPLOAD'");
            $stmt->bind_param('sssi', $candidate['storage_drive_id'], $candidate['storage_item_id'], $candidate['etag'], $id);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) throw new RuntimeException('Unable to record the uploaded item.', 409);
            $stmt->close();
        } else {
            // A resumed pending upload must still be verified against the stored remote identity.
            $verified = $engine->verify($doc);
        }
        $commitAttempted = true;
        $conn->commit();
    } catch (Throwable $e) {
        // Only clean up a known newly created item before a commit was attempted.
        // Never delete on an ambiguous commit or when the remote item identity is unknown.
        if ($meta !== null && !$commitAttempted) {
            try { $engine->cleanup(array_replace($meta, ['status'=>'PENDING_UPLOAD'])); }
            catch (Throwable) { error_log('SharePoint upload requires reconciliation for pending document ID ' . $id); }
        } elseif ($meta !== null) { error_log('SharePoint upload requires reconciliation for pending document ID ' . $id); }
        $conn->rollback();
        throw $e;
    }
    $fresh = $fetch($conn, $id);
    if (!$fresh) throw new RuntimeException('Uploaded document metadata is unavailable.', 503);
    return ['document'=>$fresh, 'metadata'=>$verified];
}

function documentWorkflowCleanup(array $row): void
{
    if (DocumentStorageProviderService::providerForDocument($row) === 'r2') { procurementDocumentBestEffortDeleteR2((string)$row['storage_key']); return; }
    if (empty($row['storage_item_id']) || empty($row['etag'])) return;
    try { (new DocumentStorageProviderService())->cleanup(array_replace($row, ['status'=>'FAILED'])); }
    catch (Throwable) { error_log('SharePoint pending document cleanup failed for ID ' . (int)$row['id']); }
}

/** Existing access route is reused with content=1; the caller already authorized the exact row.
 * Verify fully into a temporary stream before sending bytes. No Graph URL is returned. */
function documentWorkflowSendContent(array $document, string $mode): never
{
    $stream = tmpfile();
    if ($stream === false) throw new RuntimeException('Unable to prepare secure document content.', 503);
    try {
        (new DocumentStorageProviderService())->downloadToStream($document, $stream);
        $filename = procurementDocumentCleanFilename((string)$document['original_filename']);
        header('Content-Type: ' . procurementDocumentNormalizeMime((string)$document['mime_type']));
        header('Content-Disposition: ' . ($mode === 'preview' ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($filename));
        header('Content-Length: ' . (int)$document['file_size']);
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        fpassthru($stream);
    } finally { fclose($stream); }
    exit;
}
