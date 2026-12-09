<?php

declare(strict_types=1);

require_once __DIR__ . '/procurementDocumentStorageService.php';
require_once __DIR__ . '/sharePointStorageService.php';

/** Stable machine-readable integrity failures; existing exception messages remain unchanged. */
final class DocumentStorageIntegrityException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message) { parent::__construct($message, 409); }
}

final class DocumentStorageStagingException extends RuntimeException {}

/** Server-only storage dispatcher. Callers must authorize the document/owner first.
 * No HTTP routes or provider-setting mutation until all document workflows are wired.
 */
final class DocumentStorageProviderService
{
    private ?SharePointStorageClient $sharePoint;
    private Closure $signR2;
    private Closure $headR2;
    private Closure $transfer;
    private ?float $deadline;

    public function __construct(?SharePointStorageClient $sharePoint = null, ?callable $signR2 = null, ?callable $headR2 = null, ?callable $transfer = null, ?float $deadline = null)
    {
        $this->deadline = $deadline;
        $this->sharePoint = $sharePoint;
        $this->signR2 = Closure::fromCallable($signR2 ?? 'procurementDocumentPresignR2');
        $this->headR2 = Closure::fromCallable($headR2 ?? 'procurementDocumentR2Head');
        $this->transfer = Closure::fromCallable($transfer ?? static fn($method,$url,$headers,$target,$maxBytes) => self::curlTransfer($method,$url,$headers,$target,$maxBytes,$deadline));
    }

    public static function normalizeProvider(mixed $provider): string
    {
        if (!is_string($provider) || !in_array($provider, ['r2','sharepoint'], true)) throw new RuntimeException('Unknown document storage provider.', 409);
        return $provider;
    }

    /** Only legacy rows without the new column are implicitly R2. Invalid values fail closed. */
    public static function providerForDocument(array $document): string
    {
        return self::normalizeProvider(array_key_exists('storage_provider', $document) ? $document['storage_provider'] : 'r2');
    }

    /** For new intents only. Never consult the active setting when reading an existing row. */
    public static function activeProvider(mysqli $conn): string
    {
        try {
            $result = $conn->query('SELECT active_provider FROM document_storage_provider_settings WHERE id = 1');
            if (!$result) throw new RuntimeException('Settings query failed.');
            $row = $result->fetch_assoc(); $result->free();
            if (!$row) throw new RuntimeException('Settings row missing.');
            return self::normalizeProvider($row['active_provider'] ?? null);
        } catch (Throwable) { throw new RuntimeException('Document storage settings are unavailable. Apply the storage foundation migration.', 503); }
    }

    private function sp(): SharePointStorageClient { return $this->sharePoint ??= SharePointStorageClient::fromEnvironment($this->deadline); }

    private static function key(array $doc): string
    {
        $key = $doc['storage_key'] ?? '';
        if (!is_string($key) || $key === '' || strlen($key) > 512 || preg_match('~[\x00-\x1f\x7f\\\\]~', $key)) throw new RuntimeException('Invalid document storage key.', 422);
        foreach (explode('/', $key) as $part) if ($part === '' || $part === '.' || $part === '..') throw new RuntimeException('Invalid document storage key.', 422);
        return $key;
    }

    /** The existing key builders supply immutable UUID paths for each new document version. */
    public static function newSharePointKey(string $key): string
    {
        $uuid = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
        if (!preg_match('~^(?:acctlab|procurement)/20[0-9]{2}/[a-z0-9_]+/[1-9][0-9]*/'.$uuid.'/v[1-9][0-9]*/'.$uuid.'\.[a-z0-9]+$~D', $key)) throw new RuntimeException('SharePoint uploads require a canonical new document key.', 422);
        return $key;
    }

    /** Existing browser-to-R2 signed PUT. The caller persists the chosen provider with the intent. */
    public function prepareR2Upload(string $key, string $mime, int $ttl): array
    {
        return ['storage_provider'=>'r2','storage_drive_id'=>null,'storage_item_id'=>null,'storage_key'=>self::key(['storage_key'=>$key])]
            + ($this->signR2)('PUT', $key, $ttl, $mime);
    }

    /** SharePoint uses authenticated server-side uploads. $localPath must be a validated PHP upload temp file. */
    public function uploadSharePoint(string $key, string $localPath, int $size): array
    {
        return $this->sp()->uploadFile(self::newSharePointKey($key), $localPath, $size);
    }

    private function spMetadata(array $doc, bool $withDownload = false): array
    {
        return $this->sp()->fileMetadata((string) ($doc['storage_drive_id'] ?? ''), (string) ($doc['storage_item_id'] ?? ''), $withDownload);
    }

    private static function compareMetadata(array $doc, array $meta): void
    {
        if (!isset($meta['size']) || (int) $meta['size'] !== (int) ($doc['file_size'] ?? -1)) throw new DocumentStorageIntegrityException('SIZE_MISMATCH','Stored document size does not match.');
        if (procurementDocumentNormalizeMime((string) ($meta['content_type'] ?? '')) !== procurementDocumentNormalizeMime((string) ($doc['mime_type'] ?? ''))) throw new DocumentStorageIntegrityException('TYPE_MISMATCH','Stored document type does not match.');
        $etag = (string) ($doc['etag'] ?? '');
        if ($etag !== '' && !hash_equals($etag, (string) ($meta['etag'] ?? ''))) throw new DocumentStorageIntegrityException('ETAG_MISMATCH','Stored document ETag does not match.');
    }

    public function verify(array $doc): array
    {
        $provider = self::providerForDocument($doc);
        $meta = $provider === 'r2' ? ($this->headR2)(self::key($doc), 410) : $this->spMetadata($doc);
        self::compareMetadata($doc, $meta);
        return $meta;
    }

    /** Internal short-lived access descriptor; do not log the URL. Authorization belongs to the caller. */
    public function prepareRead(array $doc, int $r2Ttl = 300): array
    {
        $provider = self::providerForDocument($doc);
        if ($provider === 'r2') {
            $meta = $this->verify($doc);
            return ['provider'=>$provider,'metadata'=>$meta] + ($this->signR2)('GET', self::key($doc), $r2Ttl, null);
        }
        $meta = $this->spMetadata($doc, true);
        self::compareMetadata($doc, $meta);
        $url = $meta['download_url']; unset($meta['download_url']);
        // Microsoft controls the lifetime. Do not promise an invented expiry timestamp.
        return ['provider'=>$provider,'metadata'=>$meta,'url'=>$url,'expires_in'=>null,'expires_at'=>null];
    }

    /** Download into a caller-owned empty temporary stream. On failure truncate it; caller closes/deletes it. */
    public function downloadToStream(array $doc, $target): array
    {
        $size = (int) ($doc['file_size'] ?? -1);
        if (!is_resource($target) || get_resource_type($target) !== 'stream' || $size < 1 || $size > 100 * 1048576 || ftell($target) !== 0 || (fstat($target)['size'] ?? -1) !== 0 || !stream_get_meta_data($target)['seekable']) throw new RuntimeException('A new seekable temporary stream and a valid document size are required.', 422);
        $read = $this->prepareRead($doc);
        $etag = (string) ($read['metadata']['etag'] ?? '');
        try {
            $headers = $read['provider'] === 'sharepoint'
                ? $this->sp()->downloadHeaders($read['url'], (string) $doc['storage_drive_id'], (string) $doc['storage_item_id'])
                : [];
            if ($read['provider'] === 'r2' && $etag !== '') {
                if (!preg_match('/^[A-Za-z0-9_-]+$/D', $etag)) throw new RuntimeException('Invalid R2 ETag.', 409);
                $headers[] = 'If-Match: "' . $etag . '"';
            }
            $status = ($this->transfer)('GET', $read['url'], $headers, $target, $size);
            if (is_array($status)) {
                if ($read['provider'] !== 'sharepoint' || ($status['status'] ?? null) !== 302) throw new RuntimeException('Unexpected storage download redirect.', 503);
                $location = $this->sp()->contentRedirect($read['url'], (string)$doc['storage_drive_id'], (string)$doc['storage_item_id'], $status['location'] ?? null);
                // Do not forward the Graph token or any redirect body to the storage endpoint.
                if (!ftruncate($target, 0) || !rewind($target)) throw new DocumentStorageStagingException('Unable to reset storage staging file.', 503);
                $status = ($this->transfer)('GET', $location, [], $target, $size);
                if (is_array($status)) throw new RuntimeException('Unexpected additional storage download redirect.', 503);
            }
            if ($status !== 200) throw new RuntimeException('Document download failed (HTTP ' . $status . ').', $status >= 400 && $status <= 599 ? $status : 503);
            if (ftell($target) !== $size) throw new DocumentStorageIntegrityException('SIZE_MISMATCH','Downloaded document size does not match.');
            // Detect a changed SharePoint item during retrieval. Graph credentials are restricted to the exact Graph content endpoint.
            if ($read['provider'] === 'sharepoint') {
                $after = $this->spMetadata($doc);
                self::compareMetadata($doc, $after);
                if (!hash_equals($etag, $after['etag'])) throw new DocumentStorageIntegrityException('ETAG_MISMATCH','SharePoint document changed during download.');
            }
            rewind($target);
            return $read['metadata'];
        } catch (Throwable $e) { ftruncate($target, 0); rewind($target); throw $e; }
    }

    /** Physical deletion is for failed/pending upload cleanup only, not normal document removal. */
    public function cleanup(array $doc): void
    {
        if (!in_array($doc['status'] ?? '', ['FAILED','PENDING_UPLOAD'], true)) throw new RuntimeException('Only failed or pending uploads may be cleaned up.', 409);
        if (self::providerForDocument($doc) === 'sharepoint') {
            $this->sp()->deleteFile((string) ($doc['storage_drive_id'] ?? ''), (string) ($doc['storage_item_id'] ?? ''), (string) ($doc['etag'] ?? ''));
            return;
        }
        $signed = ($this->signR2)('DELETE', self::key($doc), 120, null);
        $status = ($this->transfer)('DELETE', $signed['url'], [], null, 65536);
        if (!in_array($status, [204,404], true)) throw new RuntimeException('R2 cleanup failed (HTTP ' . $status . ').', 503);
    }

    /** Bounded HTTPS transfer. Return a 302 descriptor for caller validation, never follow automatically. */
    private static function curlTransfer(string $method, string $url, array $headers, $target, int $maxBytes, ?float $deadline = null): int|array
    {
        $remaining = $deadline === null ? 120000 : min(120000,(int)floor(($deadline-microtime(true))*1000));
        if ($remaining <= 0) throw new RuntimeException('Document transfer deadline exceeded.',503);
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $url)) throw new RuntimeException('Invalid storage transfer URL.', 503);
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for storage transfers.', 503);
        $curl = curl_init($url); $count = 0; $oversize = false; $writeFailed = false; $status = 0; $location = null;
        if ($curl === false) throw new RuntimeException('Unable to initialize storage transfer.', 503);
        try {
            if (!curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT_MS=>min(10000,$remaining),CURLOPT_TIMEOUT_MS=>$remaining,
                CURLOPT_HEADERFUNCTION=>static function ($ch,string $line) use (&$status, &$location): int {
                    if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line,$m)) { $status=(int)$m[1]; $location = null; }
                    elseif (stripos($line, 'Location:') === 0) { $location = $location === null ? trim(substr($line, 9), " \t\r\n") : ''; }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function ($ch, string $bytes) use (&$count, &$oversize, &$writeFailed, &$status, $target, $maxBytes): int {
                    $length = strlen($bytes);
                    // Error bodies must not enter a file stream or mask HTTP error status.
                    if ($target !== null && $status !== 200) return $length;
                    $count += $length;
                    if ($count > $maxBytes) { $oversize=true; return 0; }
                    $written=$target === null ? $length : (int)fwrite($target,$bytes);
                    if ($written!==$length) $writeFailed=true;
                    return $written;
                }])) throw new RuntimeException('Unable to configure storage transfer.', 503);
            $ok=curl_exec($curl);
            if ($writeFailed) throw new DocumentStorageStagingException('Unable to write storage staging file.',503);
            if ($oversize && $target !== null) throw new DocumentStorageIntegrityException('SIZE_MISMATCH','Downloaded document size exceeds recorded size.');
            if ($ok === false) throw new RuntimeException('Storage transfer failed or exceeded its size limit.', 503);
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            return $method === 'GET' && $code === 302 ? ['status'=>302,'location'=>$location] : $code;
        } finally { curl_close($curl); }
    }
}
