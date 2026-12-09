<?php

declare(strict_types=1);

// Shared metadata discovery. No storage URLs or object keys are returned to clients.
const DOCUMENT_AUDIT_MODULES = [
    'procuredesk' => ['local_final_purchase', 'local_advance_purchase', 'fx_final_purchase', 'fx_advance_purchase', 'unresolved_procurement'],
    'acctlab' => ['supplier_fund_request', 'advance_payment_request', 'fx_fund_request', 'compass_fund_request', 'payment_batch', 'unresolved_account'],
];

function documentAuditDate(mixed $value): DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        throw new RuntimeException('Dates must use YYYY-MM-DD.', 422);
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Africa/Lagos'));
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1000-01-01' || $value > '9999-12-30') {
        throw new RuntimeException('Invalid audit date.', 422);
    }
    return $date;
}

function documentAuditString(array $query, string $key, string $default = '', int $max = 255): string
{
    $value = $query[$key] ?? $default;
    if (!is_string($value) || strlen($value) > $max) {
        throw new RuntimeException('Invalid ' . $key . '.', 422);
    }
    return trim($value);
}

function documentAuditInteger(array $query, string $key, int $default, int $max): int
{
    $value = filter_var($query[$key] ?? $default, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
    if ($value === false) {
        throw new RuntimeException('Invalid ' . $key . '.', 422);
    }
    return $value;
}

function documentAuditCriteria(array $query, string $source): array
{
    $scope = documentAuditString($query, 'scope', $source);
    if (!in_array($scope, ['acctlab', 'procuredesk', 'both'], true)) {
        throw new RuntimeException('Invalid application scope.', 422);
    }
    $start = documentAuditDate($query['start_date'] ?? null);
    $end = documentAuditDate($query['end_date'] ?? null);
    if ($end < $start) {
        throw new RuntimeException('End date must not be before start date.', 422);
    }
    $basis = documentAuditString($query, 'date_basis', 'upload');
    if (!in_array($basis, ['upload', 'transaction'], true)) {
        throw new RuntimeException('Invalid date basis.', 422);
    }
    $history = documentAuditString($query, 'include_history', '1');
    if (!in_array($history, ['0', '1'], true)) {
        throw new RuntimeException('include_history must be 0 or 1.', 422);
    }
    $allowed = $scope === 'both' ? array_merge(...array_values(DOCUMENT_AUDIT_MODULES)) : DOCUMENT_AUDIT_MODULES[$scope];
    $raw = documentAuditString($query, 'modules', '', 1000);
    $modules = $raw === '' ? $allowed : array_values(array_unique(array_map('trim', explode(',', $raw))));
    if (array_diff($modules, $allowed)) {
        throw new RuntimeException('One or more modules are outside the selected application scope.', 422);
    }
    return [
        'scope' => $scope, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
        'date_basis' => $basis, 'include_history' => $history === '1', 'modules' => $modules,
        'supplier' => documentAuditString($query, 'supplier'), 'project_code' => documentAuditString($query, 'project_code'),
        'page' => documentAuditInteger($query, 'page', 1, 1000000), 'page_size' => documentAuditInteger($query, 'page_size', 50, 200),
    ];
}

// Account uploads use UTC_TIMESTAMP(); procurement uploads use NOW() in the
// configured DB session timezone. Override only if historic uploads used another zone.
function documentAuditBounds(array $criteria, string $timezone): array
{
    $zone = new DateTimeZone($timezone);
    return [documentAuditDate($criteria['start_date'])->setTimezone($zone)->format('Y-m-d H:i:s'),
        documentAuditDate($criteria['end_date'])->modify('+1 day')->setTimezone($zone)->format('Y-m-d H:i:s')];
}

function documentAuditProcurementTimezone(): string
{
    $zone = (string) envValue('DOCUMENT_AUDIT_PROCUREMENT_UPLOAD_TIME_ZONE', envValue('DB_TIME_ZONE', '+01:00'));
    try {
        new DateTimeZone($zone);
    } catch (Throwable) {
        throw new RuntimeException('Configure the historic procurement upload timezone before using document audit.', 503);
    }
    return $zone;
}

function documentAuditAccountRole(mysqli $conn, int $userId): bool
{
    $stmt = $conn->prepare("SELECT id FROM user_table WHERE id = ? AND status = 'Active' AND integrity = 'Super_Admin' LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $allowed = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $allowed;
}

function documentAuditProcurementRole(mysqli $conn, int $userId): bool
{
    $stmt = $conn->prepare("SELECT u.id FROM user_table u JOIN procurement_user_access a ON a.user_id = u.id
        JOIN procurement_permissions p ON p.code = 'documents.audit_export' AND p.is_active = 1
        WHERE u.id = ? AND u.status = 'Active' AND a.is_active = 1 AND a.role = 'super_admin' LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $allowed = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $allowed;
}

function documentAuditAuthorize(mysqli $conn, int $userId, string $source, string $scope): void
{
    // Check the current DB role, not only a potentially stale JWT claim.
    if ($userId <= 0 || !isset(DOCUMENT_AUDIT_MODULES[$source]) || !in_array($scope, ['acctlab','procuredesk','both'], true)) {
        throw new RuntimeException('Document audit access denied.', 403);
    }
    if (($source === 'acctlab' || $scope !== 'procuredesk') && !documentAuditAccountRole($conn, $userId)) {
        throw new RuntimeException('AcctLab Super Admin access is required for this audit scope.', 403);
    }
    if (($source === 'procuredesk' || $scope !== 'acctlab') && !documentAuditProcurementRole($conn, $userId)) {
        throw new RuntimeException('ProcureDesk Super Admin access is required for this audit scope.', 403);
    }
}

function documentAuditText(string $expr): string
{
    return "CONVERT({$expr} USING utf8mb4) COLLATE utf8mb4_unicode_ci";
}

function documentAuditLegacyDate(array $columns): string
{
    $parts = array_map(static fn ($c) => "STR_TO_DATE(NULLIF(TRIM(o.{$c}), ''), '%Y-%m-%d')", $columns);
    $parts[] = 'o.created_at';
    return 'COALESCE(' . implode(', ', $parts) . ')';
}

// Fixed SQL definitions: no identifiers or SQL expressions are derived from input.
function documentAuditSources(): array
{
    $procModules = "'local_final_purchase','local_advance_purchase','fx_final_purchase','fx_advance_purchase'";
    $accountModules = "'supplier_fund_request','advance_payment_request','fx_fund_request','compass_fund_request','payment_batch'";
    $proc = [
        'app' => 'procuredesk', 'from' => 'procurement_purchase_documents d LEFT JOIN procurement_requests o ON o.id = d.procurement_request_id',
        'module' => "CASE WHEN o.request_type IN ({$procModules}) THEN o.request_type ELSE 'unresolved_procurement' END",
        'owner' => 'd.procurement_request_id', 'owner_state' => "CASE WHEN o.id IS NULL THEN 'MISSING' WHEN o.deleted_at IS NOT NULL THEN 'DELETED' WHEN o.request_type NOT IN ({$procModules}) OR o.request_type IS NULL THEN 'UNSUPPORTED' ELSE 'PRESENT' END",
        'ref' => 'o.request_number', 'po' => 'o.po_number', 'purchase' => 'o.purchase_number', 'supplier' => 'o.supplier_name', 'project' => 'o.project_code',
        'date' => "CASE WHEN o.request_type IN ('local_advance_purchase','fx_advance_purchase') THEN COALESCE(o.transaction_date, DATE(o.created_at)) WHEN o.request_type IN ('local_final_purchase','fx_final_purchase') THEN COALESCE(o.purchase_date, DATE(o.created_at)) ELSE NULL END", 'condition' => '1=1',
    ];
    $sources = [$proc];
    $defs = [
        'supplier_fund_request' => ['supplier_fund_request_table', 'o.purchase_number', 'o.po_number', 'o.purchase_number', 'o.suppliers_name', 'o.project_code', documentAuditLegacyDate(['date_received','purchase_date','invoice_date'])],
        'advance_payment_request' => ['advance_payment_request', 'o.po_number', 'o.po_number', 'NULL', 'o.suppliers_name', 'o.site', documentAuditLegacyDate(['date_received'])],
        'fx_fund_request' => ['fx_fund_request_table', 'COALESCE(NULLIF(o.purchase_number,\'\'),o.po_number)', 'o.po_number', 'o.purchase_number', 'o.suppliers_name', 'o.project_code', 'COALESCE(CAST(o.date_received AS DATETIME), CAST(o.purchase_date AS DATETIME), CAST(o.invoice_date AS DATETIME), o.created_at)'],
        'compass_fund_request' => ['compass_fund_request_table', 'COALESCE(NULLIF(o.purchase_number,\'\'),o.po_number,o.invoice_number)', 'o.po_number', 'o.purchase_number', 'o.suppliers_name', 'o.project_code', documentAuditLegacyDate(['date_received','purchase_date','invoice_date'])],
        'payment_batch' => ['account_payment_batches', 'o.batch_reference', 'NULL', 'NULL', 'NULL', 'NULL', 'o.created_at'],
    ];
    foreach ($defs as $module => [$table, $ref, $po, $purchase, $supplier, $project, $date]) {
        $sources[] = ['app'=>'acctlab', 'from'=>"account_documents d LEFT JOIN {$table} o ON o.id = d.entity_id", 'module'=>"'{$module}'",
            'owner'=>'d.entity_id', 'owner_state'=>"CASE WHEN o.id IS NULL THEN 'MISSING' ELSE 'PRESENT' END", 'ref'=>$ref, 'po'=>$po, 'purchase'=>$purchase, 'supplier'=>$supplier, 'project'=>$project, 'date'=>$date, 'condition'=>"d.entity_type = '{$module}'"];
    }
    $sources[] = ['app'=>'acctlab','from'=>'account_documents d','module'=>"'unresolved_account'",'owner'=>'d.entity_id','owner_state'=>"'UNSUPPORTED'", 'ref'=>'NULL','po'=>'NULL','purchase'=>'NULL','supplier'=>'NULL','project'=>'NULL','date'=>'NULL','condition'=>"(d.entity_type NOT IN ({$accountModules}) OR d.entity_type IS NULL)"];
    return $sources;
}

function documentAuditDiscoveryQuery(array $criteria, string $procTimezone, bool $internalStorage = false): array
{
    $parts = []; $params = [];
    foreach (documentAuditSources() as $source) {
        $app = $source['app'];
        if ($criteria['scope'] !== 'both' && $criteria['scope'] !== $app) { continue; }
        $modules = array_values(array_intersect($criteria['modules'], DOCUMENT_AUDIT_MODULES[$app]));
        if (!$modules) { continue; }
        // Account branches each cover one type; don't query unrelated owner tables.
        if ($app === 'acctlab' && !in_array(trim($source['module'], "'"), $modules, true)) { continue; }
        $fields = [ 'application'=>"'{$app}'", 'module'=>$source['module'], 'owner_state'=>$source['owner_state'],
            'reference'=>$source['ref'], 'po_number'=>$source['po'], 'purchase_number'=>$source['purchase'], 'supplier'=>$source['supplier'], 'project_code'=>$source['project'],
            'document_type'=>'d.document_type', 'original_filename'=>'d.original_filename', 'mime_type'=>'d.mime_type', 'status'=>'d.status', 'uploaded_by_email'=>'d.uploaded_by_email', 'document_group_uuid'=>'d.document_group_uuid'];
        // Internal export only: never enable this flag in a preview response.
        if ($internalStorage) {
            $fields['storage_key'] = 'd.storage_key';
            $fields['etag'] = 'd.etag';
            // Freeze the provider and identifiers in the private snapshot, not the active setting.
            $fields['storage_provider'] = 'd.storage_provider';
            $fields['storage_drive_id'] = 'd.storage_drive_id';
            $fields['storage_item_id'] = 'd.storage_item_id';
        }
        $select = [];
        foreach ($fields as $alias => $expr) { $select[] = documentAuditText($expr) . " AS `{$alias}`"; }
        $select[] = 'd.id AS document_id'; $select[] = $source['owner'] . ' AS owner_id';
        $select[] = 'd.version_number'; $select[] = 'd.file_size'; $select[] = 'd.uploaded_by_user_id';
        $select[] = 'd.uploaded_at'; $select[] = 'DATE(' . $source['date'] . ') AS transaction_date';
        $where = [$source['condition'], $criteria['include_history'] ? "d.status IN ('ACTIVE','SUPERSEDED')" : "d.status = 'ACTIVE'", 'd.uploaded_at IS NOT NULL'];
        $where[] = $source['module'] . ' IN (' . implode(',', array_fill(0, count($modules), '?')) . ')';
        array_push($params, ...$modules);
        if ($criteria['date_basis'] === 'upload') {
            $where[] = 'd.uploaded_at >= ? AND d.uploaded_at < ?';
            array_push($params, ...documentAuditBounds($criteria, $app === 'acctlab' ? 'UTC' : $procTimezone));
        } else {
            $where[] = '(' . $source['date'] . ') >= ? AND (' . $source['date'] . ') < ?';
            $params[] = $criteria['start_date']; $params[] = documentAuditDate($criteria['end_date'])->modify('+1 day')->format('Y-m-d');
        }
        foreach (['supplier'=>'supplier','project_code'=>'project'] as $filter => $field) {
            if ($criteria[$filter] !== '') { $where[] = $source[$field] . ' = ?'; $params[] = $criteria[$filter]; }
        }
        $parts[] = 'SELECT ' . implode(', ', $select) . ' FROM ' . $source['from'] . ' WHERE ' . implode(' AND ', $where);
    }
    if (!$parts) { throw new RuntimeException('Select at least one document module.', 422); }
    return [implode(' UNION ALL ', $parts), $params];
}

function documentAuditExecute(mysqli $conn, string $sql, array $params, string $types = ''): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if ($params) { $stmt->bind_param($types ?: str_repeat('s', count($params)), ...$params); }
    $stmt->execute();
    return $stmt;
}

/** Filter choices use the same document scope and dates as preview, before optional filters. */
function documentAuditLookupQuery(array $criteria, string $procTimezone): array
{
    $criteria['supplier'] = '';
    $criteria['project_code'] = '';
    [$sql, $params] = documentAuditDiscoveryQuery($criteria, $procTimezone);
    // Distinct pairs, not individual documents; never include storage keys or uploader data.
    return ["SELECT DISTINCT supplier, project_code FROM ({$sql}) q WHERE supplier IS NOT NULL OR project_code IS NOT NULL", $params];
}

function documentAuditLookupOptions(mysqli $conn, array $criteria, string $source, int $actorId): array
{
    documentAuditAuthorize($conn, $actorId, $source, $criteria['scope']);
    $zone = $criteria['scope'] === 'acctlab' ? '+01:00' : documentAuditProcurementTimezone();
    [$sql, $params] = documentAuditLookupQuery($criteria, $zone);
    $stmt = documentAuditExecute($conn, $sql, $params);
    try {
        $result = $stmt->get_result();
        $suppliers = []; $projects = [];
        while ($row = $result->fetch_assoc()) {
            $supplier = trim((string) ($row['supplier'] ?? ''));
            $project = trim((string) ($row['project_code'] ?? ''));
            if ($supplier !== '' && strlen($supplier) <= 255) { $suppliers[$supplier] = $supplier; }
            if ($project !== '' && strlen($project) <= 255) { $projects[$project] = $project; }
        }
        $suppliers = array_values($suppliers); $projects = array_values($projects);
        sort($suppliers, SORT_NATURAL | SORT_FLAG_CASE);
        sort($projects, SORT_NATURAL | SORT_FLAG_CASE);
        return ['suppliers' => $suppliers, 'projects' => $projects];
    } finally { $stmt->close(); }
}

function documentAuditPreview(mysqli $conn, array $criteria, string $source, int $actorId): array
{
    documentAuditAuthorize($conn, $actorId, $source, $criteria['scope']);
    $zone = $criteria['scope'] === 'acctlab' ? '+01:00' : documentAuditProcurementTimezone();
    [$sql, $params] = documentAuditDiscoveryQuery($criteria, $zone);
    // Consistent preview counts and page, without changing any source records.
    $conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $conn->begin_transaction(MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        $stmt = documentAuditExecute($conn, "SELECT application, module, COUNT(*) AS document_count, COALESCE(SUM(file_size),0) AS total_bytes, SUM(owner_state <> 'PRESENT') AS unresolved_owners FROM ({$sql}) q GROUP BY application,module ORDER BY application,module", $params);
        $summary = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        $total = 0; $bytes = 0;
        foreach ($summary as &$row) {
            foreach (['document_count','total_bytes','unresolved_owners'] as $field) { $row[$field] = (int) $row[$field]; }
            $total += $row['document_count']; $bytes += $row['total_bytes'];
        }
        unset($row);
        $stmt = documentAuditExecute($conn, "SELECT * FROM ({$sql}) q ORDER BY application,module,document_id LIMIT ? OFFSET ?", [...$params, $criteria['page_size'], ($criteria['page']-1)*$criteria['page_size']], str_repeat('s', count($params)) . 'ii');
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        foreach ($rows as &$row) {
            $tz = $row['application'] === 'acctlab' ? 'UTC' : $zone;
            $row['uploaded_at'] = (new DateTimeImmutable($row['uploaded_at'], new DateTimeZone($tz)))->setTimezone(new DateTimeZone('Africa/Lagos'))->format(DATE_ATOM);
            foreach (['document_id','owner_id','version_number','file_size','uploaded_by_user_id'] as $field) { $row[$field] = (int) $row[$field]; }
        }
        unset($row);
        $conn->commit();
    } catch (Throwable $error) { $conn->rollback(); throw $error; }
    // Fail closed if the audit-log migration is not applied or logging fails.
    $json = json_encode($criteria, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $stmt = documentAuditExecute($conn, 'INSERT INTO document_audit_preview_log (actor_user_id,source_app,export_scope,criteria_json,matched_documents,matched_bytes,created_at_utc) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())', [$actorId,$source,$criteria['scope'],$json,$total,$bytes], 'isssii');
    $stmt->close();
    return ['criteria'=>$criteria,'timezone'=>'Africa/Lagos','total_documents'=>$total,'total_bytes'=>$bytes,'summary'=>$summary,'documents'=>$rows,'storage_verified'=>false];
}
