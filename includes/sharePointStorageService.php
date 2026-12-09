<?php

declare(strict_types=1);

require_once __DIR__ . '/security.php';

/** Safe diagnostic information for a failed write probe. No upstream body or signed URL. */
final class SharePointWriteProbeException extends RuntimeException
{
    public function __construct(public readonly string $stage, public readonly bool $cleanupUnconfirmed, string $message, int $status)
    {
        parent::__construct($message, $status);
    }
}

/** A blocked hostname may be reported, but the signed URL never leaves the service. */
final class SharePointTransferHostException extends RuntimeException
{
    public function __construct(public readonly ?string $host, bool $download)
    {
        parent::__construct('Graph returned a ' . ($download ? 'download' : 'transfer') . ' URL outside the trusted Microsoft storage hosts.' . ($host === null ? '' : ' Host: ' . $host . '.'), 503);
    }
}

/** Server-only Microsoft Graph adapter. No user tokens or existing mail credentials. */
final class SharePointStorageClient
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    private const MAX_JSON = 2097152;
    private const SIMPLE_UPLOAD_MAX = 4 * 1048576;
    private ?string $token = null;
    private int $tokenUntil = 0;
    private array $config;
    private Closure $transport;

    public function __construct(array $config, ?callable $transport = null, ?float $deadline = null)
    {
        $this->config = self::validateConfig($config);
        $this->transport = Closure::fromCallable($transport ?? static fn($method,$url,$headers,$body,$maxBytes) => self::curlTransport($method,$url,$headers,$body,$maxBytes,$deadline));
    }

    public static function fromEnvironment(?float $deadline = null): self
    {
        return new self([
            'tenant_id' => envValue('SHAREPOINT_TENANT_ID', ''),
            'client_id' => envValue('SHAREPOINT_CLIENT_ID', ''),
            'client_secret' => envValue('SHAREPOINT_CLIENT_SECRET', ''),
            'secret_expires' => envValue('SHAREPOINT_SECRET_EXPIRES', ''),
            'site_id' => envValue('SHAREPOINT_SITE_ID', ''),
            'site_url' => envValue('SHAREPOINT_SITE_URL', ''),
            'drive_id' => envValue('SHAREPOINT_DRIVE_ID', ''),
            'root_folder' => envValue('SHAREPOINT_ROOT_FOLDER', ''),
        ], null, $deadline);
    }

    public static function validateConfig(array $config): array
    {
        foreach (['tenant_id','client_id','client_secret','site_id','site_url','drive_id','root_folder','secret_expires'] as $key) {
            $config[$key] = trim((string) ($config[$key] ?? ''));
        }
        foreach (['tenant_id','client_id'] as $key) {
            if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $config[$key])) {
                throw new RuntimeException('Configure a valid SharePoint ' . $key . '.', 503);
            }
        }
        if ($config['client_secret'] === '' || $config['site_id'] === '' || $config['drive_id'] === '') {
            throw new RuntimeException('SharePoint secret, site ID and drive ID are required.', 503);
        }
        $site = parse_url($config['site_url']);
        $host = strtolower((string) ($site['host'] ?? ''));
        if (!is_array($site) || ($site['scheme'] ?? '') !== 'https' || !preg_match('/^[a-z0-9-]+\.sharepoint\.com$/D', $host)
            || isset($site['user']) || isset($site['pass']) || isset($site['port']) || isset($site['query']) || isset($site['fragment'])) {
            throw new RuntimeException('SHAREPOINT_SITE_URL must be an HTTPS Microsoft 365 SharePoint site URL.', 503);
        }
        $siteIdParts = explode(',', $config['site_id']);
        if (count($siteIdParts) !== 3 || strtolower($siteIdParts[0]) !== $host
            || !preg_match('/^[0-9a-f-]{36}$/iD', $siteIdParts[1]) || !preg_match('/^[0-9a-f-]{36}$/iD', $siteIdParts[2])) {
            throw new RuntimeException('SharePoint site ID must match the configured site host.', 503);
        }
        if (!preg_match('/^[A-Za-z0-9!_-]{1,255}$/D', $config['drive_id'])) {
            throw new RuntimeException('SharePoint drive ID is invalid.', 503);
        }
        if ($config['secret_expires'] !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $config['secret_expires'], new DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d') !== $config['secret_expires'] || $date < new DateTimeImmutable('today', new DateTimeZone('UTC'))) {
                throw new RuntimeException('SharePoint secret expiry is invalid or has passed.', 503);
            }
        }
        $config['root_folder'] = trim($config['root_folder'], '/');
        self::encodePath($config['root_folder']);
        $config['host'] = $host;
        return $config;
    }

    public static function encodePath(string $path): string
    {
        if ($path === '') return '';
        if (strlen($path) > 350) throw new RuntimeException('SharePoint folder path is too long.', 422);
        $parts = explode('/', $path);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || trim($part, ' .') !== $part
                || preg_match('~[\x00-\x1f\x7f"*:<>?\\\\|]~', $part) || strlen($part) > 255) {
                throw new RuntimeException('Invalid SharePoint path segment.', 422);
            }
        }
        return implode('/', array_map('rawurlencode', $parts));
    }

    private static function curlTransport(string $method, string $url, array $headers, ?string $body, int $maxBytes, ?float $deadline = null): array
    {
        $remaining = $deadline === null ? 30000 : min(30000, (int)floor(($deadline-microtime(true))*1000));
        if ($remaining <= 0) throw new RuntimeException('SharePoint request deadline exceeded.', 503);
        if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL is required for SharePoint.', 503);
        $ch = curl_init($url);
        if ($ch === false) throw new RuntimeException('Unable to initialize SharePoint connection.', 503);
        $response = ''; $tooLarge = false; $location = null; $status = 0;
        try {
            $options = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT_MS => min(8000,$remaining), CURLOPT_TIMEOUT_MS => $remaining,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location, &$status): int {
                    if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) { $status = (int)$m[1]; $location = null; }
                    elseif (stripos($line, 'Location:') === 0) { $location = $location === null ? trim(substr($line, 9), " \t\r\n") : ''; }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$response, &$tooLarge, &$status, $maxBytes): int {
                    if ($status === 302) return strlen($chunk);
                    if (strlen($response) + strlen($chunk) > $maxBytes) { $tooLarge = true; return 0; }
                    $response .= $chunk; return strlen($chunk);
                }];
            if ($body !== null) $options[CURLOPT_POSTFIELDS] = $body;
            if (!curl_setopt_array($ch, $options)) throw new RuntimeException('Unable to configure SharePoint connection.', 503);
            $ok = curl_exec($ch);
            if ($ok === false || $tooLarge) throw new RuntimeException('SharePoint request failed or exceeded its response limit.', 503);
            return ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $response, 'location' => $location];
        } finally { curl_close($ch); }
    }

    private function request(string $method, string $url, array $headers, ?string $body, int $maxBytes = self::MAX_JSON): array
    {
        try { $result = ($this->transport)($method, $url, $headers, $body, $maxBytes); }
        catch (Throwable $error) { throw new RuntimeException('Microsoft storage connection failed. Check network, TLS and PHP cURL.', 503); }
        $status = (int) ($result['status'] ?? 0);
        if ($status < 100 || $status > 599 || !is_string($result['body'] ?? null) || strlen($result['body']) > $maxBytes) {
            throw new RuntimeException('Invalid response from Microsoft storage.', 503);
        }
        return $result;
    }

    private function decode(array $response, string $operation): array
    {
        $status = (int) $response['status'];
        if ($status < 200 || $status >= 300) {
            // Never log Graph response bodies, bearer tokens or preauthenticated URLs.
            $hint = match ($status) { 401 => ' Check application credentials.', 403 => ' Check Sites.Selected consent and the site grant.', 404 => ' Check the site, drive or folder ID.', 429 => ' Microsoft throttled the request; retry later.', default => '' };
            $code = '';
            if ($operation === 'Microsoft authentication') {
                // Only expose a numeric Entra error code, never its description or the response body.
                $error = json_decode($response['body'], true);
                $codes = is_array($error) && is_array($error['error_codes'] ?? null) ? $error['error_codes'] : [];
                foreach ($codes as $candidate) {
                    if ((is_int($candidate) || is_string($candidate)) && preg_match('/^[0-9]{4,9}$/D', (string) $candidate)) {
                        $code = (string) $candidate;
                        break;
                    }
                }
                if ($code === '' && is_array($error) && is_string($error['error_description'] ?? null)
                    && preg_match('/^AADSTS([0-9]{4,9}):/', $error['error_description'], $matches)) {
                    $code = $matches[1];
                }
                $hint = match ($code) {
                    '7000215' => ' Invalid client secret. Check the secret Value, not Secret ID, and ensure it belongs to the storage app.',
                    '7000222' => ' Client secret expired. Create a new secret and update its Value and expiry.',
                    '700016' => ' Application not found in this tenant. Check the tenant ID and application client ID.',
                    '7000218' => ' Client credential missing. Check the configured secret Value.',
                    '90002' => ' Tenant not found. Check the directory tenant ID.',
                    default => $hint,
                };
            }
            $detail = $code === '' ? '' : ' [AADSTS' . $code . ']';
            throw new RuntimeException($operation . ' failed (HTTP ' . $status . ').' . $detail . $hint, $status >= 400 && $status <= 599 ? $status : 503);
        }
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) throw new RuntimeException($operation . ' returned invalid JSON.', 503);
        return $decoded;
    }

    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->tokenUntil) return $this->token;
        $url = 'https://login.microsoftonline.com/' . $this->config['tenant_id'] . '/oauth2/v2.0/token';
        $payload = http_build_query([
            'client_id' => $this->config['client_id'], 'client_secret' => $this->config['client_secret'],
            'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials',
        ], '', '&', PHP_QUERY_RFC3986);
        $response = $this->decode($this->request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $payload), 'Microsoft authentication');
        $token = $response['access_token'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/[\x00-\x20\x7f]/', $token) || strcasecmp((string) ($response['token_type'] ?? ''), 'Bearer') !== 0) {
            throw new RuntimeException('Microsoft authentication returned no usable bearer token.', 503);
        }
        $this->token = $token;
        $this->tokenUntil = time() + max(0, min(3600, (int) ($response['expires_in'] ?? 0)) - 60);
        return $token;
    }

    private function graph(string $method, string $path, ?string $body = null, string $mime = 'application/json', array $extraHeaders = []): array
    {
        if (!str_starts_with($path, '/')) throw new LogicException('Graph path must be absolute.');
        $headers = array_merge(['Authorization: Bearer ' . $this->accessToken(), 'Accept: application/json'], $extraHeaders);
        if ($body !== null) $headers[] = 'Content-Type: ' . $mime;
        return $this->request($method, self::GRAPH . $path, $headers, $body);
    }

    private function drivePath(): string { return '/drives/' . rawurlencode($this->config['drive_id']); }

    /** Read-only by default. Only an explicit write probe may provision the configured root. */
    public function checkConnection(bool $createMissingRoot = false): array
    {
        $sitePath = '/sites/' . rawurlencode($this->config['site_id']);
        $site = $this->decode($this->graph('GET', $sitePath . '?$select=id,webUrl'), 'SharePoint site lookup');
        if (strcasecmp((string) ($site['id'] ?? ''), $this->config['site_id']) !== 0 || strcasecmp(rtrim((string) ($site['webUrl'] ?? ''), '/'), rtrim($this->config['site_url'], '/')) !== 0) {
            throw new RuntimeException('The returned SharePoint site does not match the configured site.', 503);
        }
        $path = $sitePath . '/drives?$select=id,name,driveType';
        $found = null;
        for ($page = 0; $page < 50; $page++) {
            $result = $this->decode($this->graph('GET', $path), 'SharePoint library lookup');
            foreach (($result['value'] ?? []) as $drive) {
                if (($drive['id'] ?? '') === $this->config['drive_id'] && ($drive['driveType'] ?? '') === 'documentLibrary') { $found = $drive; break; }
            }
            if ($found !== null || empty($result['@odata.nextLink'])) break;
            $next = (string) $result['@odata.nextLink'];
            // Accept only the same trusted Graph endpoint, never arbitrary redirects.
            if (!str_starts_with($next, self::GRAPH . '/') || preg_match('/[\r\n]/', $next)) throw new RuntimeException('Invalid Graph pagination link.', 503);
            $path = substr($next, strlen(self::GRAPH));
        }
        if ($found === null) throw new RuntimeException('Configured library was not found on the selected SharePoint site.', 503);
        $folder = $this->config['root_folder'];
        $path = $this->drivePath() . '/root' . ($folder === '' ? '' : ':/' . self::encodePath($folder));
        $created = 0;
        try {
            $response = $this->graph('GET', $path . '?$select=id,name,folder');
            if ($createMissingRoot && $folder !== '' && $response['status'] === 404) {
                // Site and library ownership have already been verified. Never create
                // anything on a failed site/library lookup, or on 403/429/5xx.
                $item = $this->provisionConfiguredRoot($created);
            } else {
                $item = $this->decode($response, 'SharePoint root folder lookup');
            }
            if (!is_array($item['folder'] ?? null) || !is_string($item['id'] ?? null) || $item['id'] === '') {
                throw new RuntimeException('The configured SharePoint root is not a folder.', 409);
            }
            $this->itemPath($this->driveId(), $item['id']);
        } catch (Throwable $error) {
            if ($createMissingRoot) throw self::writeProbeFailure('root', $error);
            throw $error;
        }
        $result = ['site_verified' => true, 'library_verified' => true, 'folder_verified' => true, 'folder_id' => $item['id'], 'library_name' => (string) ($found['name'] ?? '')];
        if ($createMissingRoot) $result['root_folders_created'] = $created;
        return $result;
    }

    /** Provision exactly the server-configured path, one segment at a time. */
    private function provisionConfiguredRoot(int &$created): array
    {
        $item = $this->decode($this->graph('GET', $this->drivePath() . '/root?$select=id,name,folder'), 'SharePoint library root lookup');
        if (!is_array($item['folder'] ?? null)) throw new RuntimeException('The configured SharePoint root is not a folder.', 409);
        $id = (string) ($item['id'] ?? '');
        foreach (explode('/', $this->config['root_folder']) as $segment) {
            $parent = $this->itemPath($this->driveId(), $id);
            $lookup = $parent . ':/' . self::encodePath($segment) . '?$select=id,name,folder';
            $response = $this->graph('GET', $lookup);
            if ($response['status'] === 404) {
                $response = $this->graph('POST', $parent . '/children', json_encode([
                    'name' => $segment, 'folder' => (object) [], '@microsoft.graph.conflictBehavior' => 'fail',
                ], JSON_THROW_ON_ERROR));
                if ($response['status'] === 409) {
                    // Another connection test may have created it. Re-read; never rename or replace.
                    $response = $this->graph('GET', $lookup);
                } else {
                    $item = $this->decode($response, 'SharePoint root folder creation');
                    if ($response['status'] !== 201) throw new RuntimeException('SharePoint did not confirm a newly created root folder.', 503);
                    ++$created;
                }
            }
            $item = $this->decode($response, 'SharePoint root folder lookup');
            if (!is_array($item['folder'] ?? null) || !is_string($item['name'] ?? null) || strcasecmp($item['name'], $segment) !== 0) {
                throw new RuntimeException('SharePoint path conflicts with a non-folder item.', 409);
            }
            $id = (string) ($item['id'] ?? '');
            $this->itemPath($this->driveId(), $id);
        }
        return $item;
    }

    /** Only accept well-formed HTTPS endpoints returned by authenticated Graph calls. */
    private static function transferHost(string $url): ?string
    {
        // Reject ambiguous URL parsing before handing a URL to libcurl.
        if (preg_match('~[\x00-\x20\x7f\\\\]~', $url)) return null;
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) return null;
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (strlen($host) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)) return null;
        return $host;
    }

    private function assertTransferUrl(string $url, bool $download = false): void
    {
        $host = self::transferHost($url);
        // Graph can return regional SharePoint and OneDrive transfer servers. These URLs
        // are not user-supplied and carry their own short-lived authorization.
        $suffixes = $download
            ? ['.sharepoint.com', '.sharepointonline.com', '.files.1drv.com', '.svc.ms']
            : ['.sharepoint.com', '.up.1drv.com'];
        if ($host !== null) {
            foreach ($suffixes as $suffix) {
                if (str_ends_with($host, $suffix)) return;
            }
        }
        // Report only the validated hostname, never the path, query or temporary token.
        throw new SharePointTransferHostException($host, $download);
    }

    /** Resolve an authenticated Graph URL only to the requested drive/item; never reuse its arbitrary path. */
    private function normalizeDownloadUrl(string $url, string $driveId, string $itemId): string
    {
        $path = $this->itemPath($driveId, $itemId);
        $host = self::transferHost($url);
        if ($host === null || $host === 'graph.microsoft.com') {
            // Missing or malformed metadata URLs are never contacted. Ask Graph for content
            // using our validated drive/item IDs instead; this also handles Graph-hosted URLs.
            return self::GRAPH . $path . '/content';
        }
        $this->assertTransferUrl($url, true);
        return $url;
    }

    /** Graph credentials go only to the exact internally constructed content endpoint. */
    public function downloadHeaders(string $url, string $driveId, string $itemId): array
    {
        $canonical = self::GRAPH . $this->itemPath($driveId, $itemId) . '/content';
        if ($url === $canonical) return ['Authorization: Bearer ' . $this->accessToken()];
        $this->assertTransferUrl($url, true);
        return [];
    }

    /** Follow only the documented 302 from the exact authenticated Graph content endpoint. */
    public function contentRedirect(string $source, string $driveId, string $itemId, mixed $location): string
    {
        if ($source !== self::GRAPH . $this->itemPath($driveId, $itemId) . '/content') {
            throw new RuntimeException('Unexpected storage download redirect.', 503);
        }
        if (!is_string($location) || $location === '') throw new RuntimeException('Graph content response did not include a download Location header.', 503);
        if (self::transferHost($location) === null) throw new RuntimeException('Graph content response included a malformed download Location header.', 503);
        $this->assertTransferUrl($location, true);
        return $location;
    }

    private function downloadProbe(string $url, int $size, string $itemId): string
    {
        $url = $this->normalizeDownloadUrl($url, $this->driveId(), $itemId);
        $headers = $this->downloadHeaders($url, $this->driveId(), $itemId);
        // Keep a bounded response, then verify the actual successful payload size.
        $response = $this->request('GET', $url, $headers, null, max($size, 16384));
        if ($response['status'] === 302) {
            $location = $this->contentRedirect($url, $this->driveId(), $itemId, $response['location'] ?? null);
            // A preauthenticated storage URL never receives Graph credentials.
            $response = $this->request('GET', $location, [], null, max($size, 16384));
            if ($response['status'] === 302) throw new RuntimeException('Unexpected additional storage download redirect.', 503);
        }
        if ($response['status'] !== 200) throw new RuntimeException('SharePoint test file download failed (HTTP ' . $response['status'] . ').', $response['status'] >= 400 && $response['status'] <= 599 ? $response['status'] : 503);
        if (strlen($response['body']) !== $size) throw new RuntimeException('SharePoint test file size does not match.', 503);
        return $response['body'];
    }

    public function driveId(): string { return $this->config['drive_id']; }

    private function itemPath(string $driveId, string $itemId): string
    {
        if ($driveId !== $this->driveId()) throw new RuntimeException('Document belongs to a different SharePoint library.', 409);
        if (!preg_match('/^[A-Za-z0-9!_-]{1,255}$/D', $itemId)) throw new RuntimeException('Invalid SharePoint item ID.', 422);
        return $this->drivePath() . '/items/' . rawurlencode($itemId);
    }

    private function validatedItem(array $item, string $driveId, ?string $expectedId = null): array
    {
        $id = (string) ($item['id'] ?? '');
        $this->itemPath($driveId, $id);
        $etag = $item['eTag'] ?? null;
        if (($expectedId !== null && $id !== $expectedId) || !isset($item['file']) || !is_array($item['file'])
            || !is_int($item['size'] ?? null) || $item['size'] < 0 || !is_string($etag) || $etag === ''
            || strlen($etag) > 160 || preg_match('/[\x00-\x1f\x7f]/', $etag)
            || (isset($item['parentReference']['driveId']) && $item['parentReference']['driveId'] !== $driveId)) {
            throw new RuntimeException('Unexpected SharePoint file metadata.', 409);
        }
        return ['storage_provider'=>'sharepoint','storage_drive_id'=>$driveId,'storage_item_id'=>$id,
            'size'=>$item['size'],'content_type'=>strtolower(trim((string) ($item['file']['mimeType'] ?? ''))),'etag'=>$etag];
    }

    /** Resolve and create only folders below the configured, existing root. */
    private function ensureFolder(string $relativeFolder): string
    {
        $full = $this->config['root_folder'];
        $root = $this->decode($this->graph('GET', $this->drivePath() . '/root' . ($full === '' ? '' : ':/' . self::encodePath($full)) . '?$select=id,folder'), 'SharePoint root lookup');
        if (!isset($root['folder'])) throw new RuntimeException('Configured SharePoint root is not a folder.', 503);
        $id = (string) ($root['id'] ?? '');
        $segments = $relativeFolder === '' ? [] : explode('/', $relativeFolder);
        // The application/year/module prefix is shared across uploads. Resolve it in
        // one request rather than traversing each existing folder individually.
        if (count($segments) >= 4) {
            $prefix = array_slice($segments, 0, 3);
            $lookup = $this->itemPath($this->driveId(), $id) . ':/' . self::encodePath(implode('/', $prefix)) . '?$select=id,name,folder';
            $response = $this->graph('GET', $lookup);
            if ($response['status'] !== 404) {
                $folder = $this->decode($response, 'SharePoint folder lookup or creation');
                if (!isset($folder['folder']) || ($folder['name'] ?? '') !== $prefix[2]) throw new RuntimeException('SharePoint path conflicts with a non-folder item.', 409);
                $id = (string) ($folder['id'] ?? '');
                $this->itemPath($this->driveId(), $id);
                $segments = array_slice($segments, 3);
            }
        }
        foreach ($segments as $segment) {
            $parent = $this->itemPath($this->driveId(), $id);
            $lookup = $parent . ':/' . self::encodePath($segment) . '?$select=id,name,folder';
            $response = $this->graph('GET', $lookup);
            if ($response['status'] === 404) {
                $response = $this->graph('POST', $parent . '/children', json_encode(['name'=>$segment,'folder'=>(object) [],'@microsoft.graph.conflictBehavior'=>'fail'], JSON_THROW_ON_ERROR));
                if ($response['status'] === 409) $response = $this->graph('GET', $lookup);
            }
            $folder = $this->decode($response, 'SharePoint folder lookup or creation');
            if (!isset($folder['folder']) || ($folder['name'] ?? '') !== $segment) throw new RuntimeException('SharePoint path conflicts with a non-folder item.', 409);
            $id = (string) ($folder['id'] ?? '');
        }
        $this->itemPath($this->driveId(), $id);
        return $id;
    }

    /** New immutable object. Upload sessions use conflict=fail; no replacement by path. */
    public function uploadFile(string $key, string $localPath, int $expectedSize): array
    {
        self::encodePath(($this->config['root_folder'] === '' ? '' : $this->config['root_folder'] . '/') . $key);
        if ($expectedSize < 1 || $expectedSize > 100 * 1048576 || !is_file($localPath) || !is_readable($localPath)) throw new RuntimeException('SharePoint upload requires a readable file of 1 byte to 100 MiB.', 422);
        $source = fopen($localPath, 'rb');
        if ($source === false) throw new RuntimeException('Could not open upload file.', 422);
        try {
            if ((int) (fstat($source)['size'] ?? -1) !== $expectedSize) throw new RuntimeException('Upload file size does not match.', 409);
            $folder = dirname($key);
            $name = basename($key);
            $parent = $this->ensureFolder($folder === '.' ? '' : $folder);
            $itemPath = $this->itemPath($this->driveId(), $parent) . ':/' . self::encodePath($name);
            // Small files need no upload-session negotiation. Explicit conflict=fail
            // prevents Graph's default PUT replacement behavior. Never retry a failed
            // PUT through a session, because the outcome may be ambiguous.
            if ($expectedSize <= self::SIMPLE_UPLOAD_MAX) {
                $bytes = stream_get_contents($source, $expectedSize);
                if (!is_string($bytes) || strlen($bytes) !== $expectedSize) throw new RuntimeException('Upload file changed during reading.', 409);
                $response = $this->graph('PUT', $itemPath . ':/content?@microsoft.graph.conflictBehavior=fail', $bytes, 'application/octet-stream');
                $item = $this->decode($response, 'SharePoint small file upload');
                if ($response['status'] !== 201 || ($item['name'] ?? '') !== $name) throw new RuntimeException('SharePoint did not confirm a newly created document.', 409);
                $meta = $this->validatedItem($item, $this->driveId());
                if ($meta['size'] !== $expectedSize) throw new RuntimeException('SharePoint upload size does not match.', 409);
                return $meta + ['storage_key'=>$key];
            }
            $path = $itemPath . ':/createUploadSession';
            $session = $this->decode($this->graph('POST', $path, json_encode(['item'=>['@microsoft.graph.conflictBehavior'=>'fail','name'=>$name]], JSON_THROW_ON_ERROR)), 'SharePoint upload session');
            $url = (string) ($session['uploadUrl'] ?? '');
            $this->assertTransferUrl($url);
            $offset = 0;
            while ($offset < $expectedSize) {
                $length = min(5 * 1048576, $expectedSize - $offset);
                $chunk = stream_get_contents($source, $length);
                if (!is_string($chunk) || strlen($chunk) !== $length) throw new RuntimeException('Upload file changed during reading.', 409);
                $end = $offset + $length - 1;
                // No Graph bearer token on the preauthenticated upload session URL.
                $response = $this->request('PUT', $url, ['Content-Type: application/octet-stream','Content-Length: ' . $length,'Content-Range: bytes ' . $offset . '-' . $end . '/' . $expectedSize], $chunk);
                $item = $this->decode($response, 'SharePoint upload fragment');
                $offset += $length;
                if ($offset < $expectedSize) {
                    if ($response['status'] !== 202 || !in_array($offset . '-', $item['nextExpectedRanges'] ?? [], true)) throw new RuntimeException('SharePoint did not confirm the expected next byte range.', 503);
                } else {
                    if ($response['status'] !== 201 || ($item['name'] ?? '') !== $name) throw new RuntimeException('SharePoint did not confirm a newly created document.', 409);
                    $meta = $this->validatedItem($item, $this->driveId());
                    if ($meta['size'] !== $expectedSize) throw new RuntimeException('SharePoint upload size does not match.', 409);
                    return $meta + ['storage_key'=>$key];
                }
            }
            throw new LogicException('Upload did not complete.');
        } finally { fclose($source); }
    }

    /** Item IDs, rather than mutable filenames, determine the existing document location. */
    public function fileMetadata(string $driveId, string $itemId, bool $withDownload = false): array
    {
        $path = $this->itemPath($driveId, $itemId);
        $item = $this->decode($this->graph('GET', $path . '?$select=id,name,size,file,eTag,parentReference' . ($withDownload ? ',@microsoft.graph.downloadUrl' : '')), 'SharePoint document lookup');
        $meta = $this->validatedItem($item, $driveId, $itemId);
        if ($withDownload) {
            $url = is_string($item['@microsoft.graph.downloadUrl'] ?? null) ? $item['@microsoft.graph.downloadUrl'] : '';
            $meta['download_url'] = $this->normalizeDownloadUrl($url, $driveId, $itemId);
        }
        return $meta;
    }

    /** Cleanup only an explicitly identified file, with its recorded version token. */
    public function deleteFile(string $driveId, string $itemId, string $etag): void
    {
        $path = $this->itemPath($driveId, $itemId);
        if ($etag === '' || strlen($etag) > 160 || preg_match('/[\x00-\x1f\x7f]/', $etag)) throw new RuntimeException('A safe SharePoint ETag is required for cleanup.', 422);
        try { $meta = $this->fileMetadata($driveId, $itemId); }
        catch (RuntimeException $e) { if ($e->getCode() === 404) return; throw $e; }
        if (!hash_equals($etag, $meta['etag'])) throw new RuntimeException('SharePoint document changed; refusing cleanup.', 409);
        $response = $this->graph('DELETE', $path, null, 'application/json', ['If-Match: ' . $etag]);
        if (!in_array($response['status'], [204,404], true)) throw new RuntimeException('SharePoint cleanup failed (HTTP ' . $response['status'] . ').', $response['status']);
    }

    /** Convert known probe failures to safe, actionable diagnostics. */
    private static function writeProbeFailure(string $stage, Throwable $error, ?string $testFilename = null): SharePointWriteProbeException
    {
        $labels = ['connection'=>'site/library verification','root'=>'configured root folder verification or creation','upload'=>'test upload','metadata'=>'test metadata verification','download'=>'test download','integrity'=>'test file integrity','cleanup'=>'test cleanup'];
        $status = (int) $error->getCode();
        if ($status < 400 || $status > 599) $status = 503;
        $raw = $error->getMessage();
        $remoteStatus = null;
        // Only a status embedded in our own fixed Graph error format is accepted.
        if (preg_match('/^(?:SharePoint (?:test upload|test metadata|test file download|site lookup|library lookup|library root lookup|root folder lookup|root folder creation)|Microsoft authentication) failed \(HTTP ([45][0-9]{2})\)\./D', $raw, $match)) $remoteStatus = $status = (int) $match[1];
        $detail = match ($status) {
            401 => ' Check the application credentials or download authorization.',
            403 => ' Check that Sites.Selected has admin consent and the application has write access to this specific site.',
            404 => ' Check the configured library and folder or the test item.',
            409, 412 => ' The file or version conflicted; no existing document will be overwritten or forcibly deleted.',
            429 => ' Microsoft throttled the request. Retry later.',
            default => '',
        };
        // Match fixed messages rather than forwarding arbitrary exception text.
        $known = [
            'Graph returned a download URL outside the configured SharePoint host.' => ' Graph returned a download URL outside the configured SharePoint host; the security check blocked it.',
            'SharePoint test file metadata does not match.' => ' The test file metadata does not match.',
            'Graph content response did not include a download Location header.' => ' Graph returned HTTP 302 without a download Location header.',
            'Graph content response included a malformed download Location header.' => ' Graph returned a malformed download Location header; no unsafe URL was contacted.',
            'Unexpected storage download redirect.' => ' The storage endpoint returned an unexpected redirect; no further request was made.',
            'Unexpected additional storage download redirect.' => ' The storage endpoint returned an additional redirect; no further request was made.',
            'SharePoint test file size does not match.' => ' The downloaded file size does not match.',
            'SharePoint test file integrity check failed.' => ' SHA-256 integrity verification failed.',
            'Microsoft storage connection failed. Check network, TLS and PHP cURL.' => ' Check network connectivity, TLS and PHP cURL.',
            'Test upload did not confirm a newly created file.' => ' Microsoft did not confirm a newly created file.',
            'Test upload returned unexpected item metadata.' => ' Microsoft returned unexpected item metadata.',
            'Configured library was not found on the selected SharePoint site.' => ' The configured library was not found.',
            'Invalid Graph pagination link.' => ' Invalid Graph pagination link.',
            'The configured SharePoint root is not a folder.' => ' The configured path must point to a folder, not a file.',
            'SharePoint path conflicts with a non-folder item.' => ' A configured folder name conflicts with an existing item. Nothing was overwritten.',
            'SharePoint did not confirm a newly created root folder.' => ' Microsoft did not confirm folder creation. Retry to resolve the existing path.',
            'No safe cleanup ETag returned.' => ' No safe cleanup ETag was returned.',
        ];
        if (isset($known[$raw])) $detail .= $known[$raw];
        if ($error instanceof SharePointTransferHostException) {
            $detail .= ' Microsoft returned a transfer endpoint outside the trusted Microsoft storage hosts; the security check blocked it.';
            if ($error->host !== null) $detail .= ' Host: ' . $error->host . '.';
            $detail .= ' Check the hostname with IT; do not share the complete download URL.';
        }
        if ($raw === 'Delete did not complete.') $remoteStatus = $status;
        if (preg_match('/^Microsoft authentication failed \(HTTP [45][0-9]{2}\)\. \[AADSTS([0-9]{4,9})\]/', $raw, $code)) $detail .= ' Microsoft code AADSTS' . $code[1] . '.';
        $cleanupUnconfirmed = $testFilename !== null;
        if ($cleanupUnconfirmed && preg_match('/^storage-connection-test-[0-9a-f]{32}\.txt$/D', $testFilename)) {
            $detail .= ' Check the configured folder for this test file only: ' . $testFilename . '. If present, ask IT to remove it.';
        }
        $http = $remoteStatus === null ? '' : ' (HTTP ' . $remoteStatus . ')';
        return new SharePointWriteProbeException($stage, $cleanupUnconfirmed, 'SharePoint ' . $labels[$stage] . ' failed' . $http . '.' . $detail, $status);
    }

    /** Explicit opt-in write/read/delete test. Never touches a real document. */
    public function checkWriteRoundTrip(): array
    {
        try { $connection = $this->checkConnection(true); }
        catch (SharePointWriteProbeException $error) { throw $error; }
        catch (Throwable $error) { throw self::writeProbeFailure('connection', $error); }
        $filename = 'storage-connection-test-' . bin2hex(random_bytes(16)) . '.txt';
        $content = 'SharePoint connectivity test ' . bin2hex(random_bytes(32)) . "\n";
        $path = $this->drivePath() . '/items/' . rawurlencode($connection['folder_id']) . ':/' . rawurlencode($filename) . ':/content';
        $itemId = null; $etag = null; $failure = null; $result = null; $stage = 'upload';
        try {
            $upload = $this->graph('PUT', $path, $content, 'text/plain');
            $created = $this->decode($upload, 'SharePoint test upload');
            if ($upload['status'] !== 201) throw new RuntimeException('Test upload did not confirm a newly created file.', 503);
            $itemId = $created['id'] ?? null;
            if (!is_string($itemId) || $itemId === '' || ($created['name'] ?? '') !== $filename) {
                $itemId = null; throw new RuntimeException('Test upload returned unexpected item metadata.', 503);
            }
            $etag = $created['eTag'] ?? null;
            $stage = 'metadata';
            $metadata = $this->decode($this->graph('GET', $this->drivePath() . '/items/' . rawurlencode($itemId) . '?$select=id,name,size,file,eTag,@microsoft.graph.downloadUrl'), 'SharePoint test metadata');
            if (($metadata['id'] ?? '') !== $itemId || ($metadata['name'] ?? '') !== $filename || !isset($metadata['file']) || (int) ($metadata['size'] ?? -1) !== strlen($content)) {
                throw new RuntimeException('SharePoint test file metadata does not match.', 503);
            }
            $stage = 'download';
            $downloadUrl = is_string($metadata['@microsoft.graph.downloadUrl'] ?? null) ? $metadata['@microsoft.graph.downloadUrl'] : '';
            $actual = $this->downloadProbe($downloadUrl, strlen($content), $itemId);
            $stage = 'integrity';
            if (!hash_equals(hash('sha256', $content), hash('sha256', $actual))) throw new RuntimeException('SharePoint test file integrity check failed.', 503);
            $result = ['upload_verified' => true, 'download_verified' => true, 'sha256_verified' => true];
        } catch (Throwable $error) { $failure = $error; }
        if ($itemId !== null) {
            try {
                if (!is_string($etag) || $etag === '' || preg_match('/[\r\n]/', $etag)) throw new RuntimeException('No safe cleanup ETag returned.', 503);
                $headers = ['If-Match: ' . $etag];
                $deleted = $this->graph('DELETE', $this->drivePath() . '/items/' . rawurlencode($itemId), null, 'application/json', $headers);
                if (!in_array($deleted['status'], [204, 404], true)) throw new RuntimeException('Delete did not complete.', $deleted['status']);
            } catch (Throwable $error) { throw self::writeProbeFailure('cleanup', $error, $filename); }
        } elseif ($failure !== null) {
            throw self::writeProbeFailure($stage, $failure, $filename);
        }
        if ($failure !== null) throw self::writeProbeFailure($stage, $failure);
        return $connection + $result + ['cleanup_verified' => true];
    }
}
