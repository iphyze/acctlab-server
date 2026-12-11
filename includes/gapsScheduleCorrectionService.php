<?php

declare(strict_types=1);

/** Schedule corrections must never update the approved request or payment batch. */
function gapsCorrectionConfig(string $kind): array
{
    return match ($kind) {
        'supplier' => ['table' => 'payment_schedule_tab', 'supplier' => 'supplier_id', 'type' => 'local_final_purchase', 'route' => '/payments/gaps/suppliers'],
        'advance' => ['table' => 'advance_payment_schedule_tab', 'supplier' => 'suppliers_id', 'type' => 'local_advance_purchase', 'route' => '/payments/gaps/advance'],
        'expense' => ['table' => 'other_payment_schedule', 'supplier' => 'suppliers_id', 'type' => null, 'route' => '/payments/gaps/expense'],
        default => throw new InvalidArgumentException('Unknown GAPS schedule kind.'),
    };
}

function gapsCorrectionReason(mixed $value): string
{
    if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > 255) {
        throw new RuntimeException('Enter a correction reason (maximum 255 bytes).', 400);
    }
    return trim($value);
}

function gapsCorrectionIds(mixed $value): array
{
    if (!is_array($value) || $value === [] || count($value) > 100) {
        throw new RuntimeException('Select between 1 and 100 schedule records.', 400);
    }
    $ids = [];
    foreach ($value as $raw) {
        if ((!is_int($raw) && !is_string($raw)) || !preg_match('/^[1-9][0-9]*$/D', (string) $raw)
            || filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new RuntimeException('Invalid schedule ID.', 400);
        }
        $ids[] = (int) $raw;
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_NUMERIC);
    return $ids;
}

function gapsCorrectionText(array $data, string $key): string
{
    $value = $data[$key] ?? null;
    if ((!is_string($value) && !is_numeric($value)) || trim((string) $value) === '') {
        throw new RuntimeException(ucwords(str_replace('_', ' ', $key)) . ' is required.', 400);
    }
    return trim((string) $value);
}

function gapsCorrectionValues(string $kind, array $data): array
{
    $config = gapsCorrectionConfig($kind);
    $amount = str_replace(',', '', gapsCorrectionText($data, 'payment_amount'));
    if (!preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $amount) || (float) $amount <= 0) {
        throw new RuntimeException('Enter a positive payment amount with no more than two decimal places.', 400);
    }
    [$whole, $decimal] = array_pad(explode('.', $amount, 2), 2, '');
    $amount = (ltrim($whole, '0') ?: '0') . '.' . str_pad($decimal, 2, '0');
    $date = gapsCorrectionText($data, 'payment_date');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new RuntimeException('Payment date must be a valid YYYY-MM-DD date.', 400);
    }
    $batch = filter_var($data['batch'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10]]);
    if ($batch === false) {
        throw new RuntimeException('Batch must be between 1 and 10.', 400);
    }
    $values = [
        'payment_amount' => $amount, 'payment_date' => $date, 'batch' => $batch,
        'suppliers_name' => gapsCorrectionText($data, 'supplier_name'),
        $config['supplier'] => gapsCorrectionText($data, 'suppliers_id'),
        'bank_name' => gapsCorrectionText($data, 'bank_name'),
        'account_number' => gapsCorrectionText($data, 'account_number'),
        'account_name' => gapsCorrectionText($data, 'account_name'),
        'sort_code' => gapsCorrectionText($data, 'sort_code'),
    ];
    if ($kind === 'supplier' && (!preg_match('/^[0-9]+$/D', $values['supplier_id']) || (int) $values['supplier_id'] <= 0)) {
        throw new RuntimeException('A valid supplier ID is required.', 400);
    }
    if ($kind !== 'advance') {
        $values['invoice_numbers'] = gapsCorrectionText($data, 'invoice_numbers');
    }
    if ($kind !== 'expense') {
        $values['po_numbers'] = gapsCorrectionText($data, 'po_numbers');
    }
    if ($kind === 'advance') {
        $percentage = gapsCorrectionText($data, 'percentages');
        if (!is_numeric($percentage) || !is_finite((float) $percentage) || (float) $percentage <= 0 || (float) $percentage > 100) {
            throw new RuntimeException('Advance percentage must be greater than zero and at most 100.', 400);
        }
        $values['percentages'] = $percentage;
    }
    $defaultRemark = match ($kind) {
        'supplier' => 'Payment against Inv No ' . $values['invoice_numbers'] . ', Po No ' . $values['po_numbers'],
        'advance' => $values['percentages'] . ' Advance Payment against Po No ' . $values['po_numbers'],
        'expense' => $values['invoice_numbers'],
    };
    $remark = $data['remark'] ?? '';
    if (!is_string($remark)) throw new RuntimeException('Invalid payment description.', 400);
    $values['remark'] = trim($remark) !== '' ? trim($remark) : $defaultRemark;
    return $values;
}

function gapsCorrectionJson(array $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function gapsCorrectionQuery(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_stmt
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt;
}

function gapsCorrectionRows(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = gapsCorrectionQuery($conn, $sql, $types, $params);
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function gapsCorrectionRow(mysqli $conn, string $kind, int $id, bool $lock = false): array
{
    $table = gapsCorrectionConfig($kind)['table'];
    $rows = gapsCorrectionRows($conn, "SELECT * FROM {$table} WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''), 'i', [$id]);
    if (!$rows) {
        throw new RuntimeException('Schedule record not found.', 404);
    }
    return $rows[0];
}

function gapsCorrectionArchiveRow(mysqli $conn, string $kind, int $id): ?array
{
    $rows = gapsCorrectionRows($conn, 'SELECT * FROM gaps_schedule_archive WHERE schedule_kind = ? AND schedule_id = ? FOR UPDATE', 'si', [$kind, $id]);
    return $rows[0] ?? null;
}

/** Canonical links are scoped by kind: supplier and advance IDs can overlap. */
function gapsCorrectionLinks(mysqli $conn, string $kind, array $ids, bool $lock = false): array
{
    $type = gapsCorrectionConfig($kind)['type'];
    if ($type === null || !$ids) return [];
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return gapsCorrectionRows($conn,
        "SELECT a.id AS artifact_link_id, a.artifact_id, a.batch_id AS canonical_batch_id,
                b.legacy_source_id AS payment_operation_id, b.batch_reference AS payment_operation_reference,
                b.processing_reference AS payment_processing_reference, b.processing_method AS payment_processing_method,
                b.status AS payment_operation_status, b.completion_mode AS payment_completion_mode,
                a.request_ids_json, a.artifact_status, a.removed_at, a.removed_by, a.removal_reason
         FROM account_payment_artifacts a
         INNER JOIN account_payment_batches b ON b.id = a.batch_id AND b.request_type = a.request_type
         WHERE a.request_type = ? AND a.artifact_type = 'GAPS Schedule' AND a.artifact_id IN ($placeholders)
         ORDER BY a.artifact_id ASC, a.id DESC" . ($lock ? ' FOR UPDATE' : ''),
        's' . str_repeat('i', count($ids)), array_merge([$type], $ids));
}

/** Only one page of schedule IDs is inspected; count/filters remain schedule-only. */
function gapsCorrectionEnrichPage(mysqli $conn, string $kind, array $rows, bool $includeLinks = true): array
{
    if (!$rows) return $rows;
    $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $links = [];
    if ($includeLinks) {
        foreach (gapsCorrectionLinks($conn, $kind, $ids) as $link) {
            $links[(int) $link['artifact_id']] ??= $link;
        }
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $events = gapsCorrectionRows($conn,
        "SELECT e.schedule_id, e.before_json FROM gaps_schedule_correction_events e
         INNER JOIN (SELECT MIN(id) AS first_edit_id FROM gaps_schedule_correction_events
           WHERE schedule_kind = ? AND action_type = 'edit' AND schedule_id IN ($marks) GROUP BY schedule_id) first_edit
           ON first_edit.first_edit_id = e.id",
        's' . str_repeat('i', count($ids)), array_merge([$kind], $ids));
    $eventIds = array_column($events, 'before_json', 'schedule_id');
    foreach ($rows as &$row) {
        $id = (int) $row['id'];
        $row['schedule_corrected'] = isset($eventIds[$id]);
        if ($row['schedule_corrected']) {
            $snapshot = json_decode($eventIds[$id], true);
            $original = $snapshot['payment_amount'] ?? null;
            $row['schedule_amount_before_correction'] = $original;
            $row['schedule_amount_corrected'] = $original !== null && (float) $original !== (float) ($row['payment_amount'] ?? 0);
        }
        if ($includeLinks) {
            $link = $links[$id] ?? [];
            foreach (['payment_operation_id','payment_operation_reference','payment_processing_reference','payment_processing_method','payment_operation_status','payment_completion_mode'] as $key) {
                $row[$key] = $link[$key] ?? null;
            }
            $row['payment_artifact_removable'] = true;
        }
    }
    unset($row);
    return $rows;
}

function gapsCorrectionEvent(mysqli $conn, string $kind, int $id, string $action, array $actor, string $reason, array $before, array $after, array $links): int
{
    $stmt = gapsCorrectionQuery($conn,
        'INSERT INTO gaps_schedule_correction_events (schedule_kind,schedule_id,action_type,actor_id,actor_email,reason,before_json,after_json,links_json) VALUES (?,?,?,?,?,?,?,?,?)',
        'sisisssss', [$kind, $id, $action, $actor['id'], $actor['email'], $reason, gapsCorrectionJson($before), gapsCorrectionJson($after), gapsCorrectionJson($links)]);
    $event = (int) $stmt->insert_id;
    $stmt->close();
    if ($event <= 0) throw new RuntimeException('Could not record schedule correction.', 500);
    $stmt = gapsCorrectionQuery($conn, 'INSERT INTO logs (userId,action,created_by) VALUES (?,?,?)', 'iss', [
        $actor['id'], $actor['email'] . " {$action} {$kind} GAPS schedule #{$id} (correction #{$event}).", $actor['email'],
    ]);
    $stmt->close();
    return $event;
}

/** Publish existing payment-history events against immutable artifact request IDs, not the edited supplier. */
function gapsCorrectionLinkedHistory(mysqli $conn, string $kind, int $id, string $action, int $event, array $actor, string $reason, array $links, array $changed = []): void
{
    $type = gapsCorrectionConfig($kind)['type'];
    if ($type === null || !$links) return;
    require_once __DIR__ . '/workflowEventCanonicalWriteService.php';
    require_once __DIR__ . '/accountNotificationService.php';
    $seen = [];
    foreach ($links as $link) {
        $requestIds = json_decode((string) ($link['request_ids_json'] ?? ''), true);
        // Older rows may lack a mapping. Do not attribute corrections to unrelated
        // requests in the batch; the exact batch/artefact stays in our audit log.
        if (!is_array($requestIds)) $requestIds = [];
        foreach ($requestIds as $requestId) {
            $requestId = (int) $requestId;
            $batchId = (int) $link['payment_operation_id'];
            $key = "$batchId:$requestId";
            if ($requestId <= 0 || isset($seen[$key])) continue;
            $seen[$key] = true;
            $eventType = match ($action) {
                'edit' => 'payment_artifact_updated',
                'remove' => ($link['payment_operation_status'] ?? '') === 'Completed With Exceptions'
                    ? 'payment_artifact_removed_after_exception' : 'payment_artifact_removed_from_schedule',
                'restore' => 'payment_artifact_restored_to_schedule',
            };
            $details = ['artifact_type' => 'GAPS Schedule', 'artifact_id' => $id, 'schedule_correction_id' => $event,
                'payment_operation_reference' => $link['payment_operation_reference'],
                'processing_reference' => $link['payment_processing_reference'], 'reason' => $reason,
                'changed_fields' => $changed, 'schedule_only' => true];
            workflowEventRecordPayment($conn, $type, $requestId, $batchId, $eventType,
                $actor['id'], $actor['email'], gapsCorrectionJson($details));
            // Keep the established procurement event for supplier edits and exception removals.
            if ($kind === 'supplier') {
                require_once __DIR__ . '/procurementLocalFinalPurchaseService.php';
                $scope = procurementRequestCanonicalLocalFinalScopeSql('p');
                $purchases = gapsCorrectionRows($conn, "SELECT p.legacy_source_id AS purchase_id
                    FROM procurement_requests p INNER JOIN supplier_fund_request_table sfr
                      ON p.account_request_id = sfr.id AND p.legacy_source_id = sfr.procurement_purchase_id
                    WHERE sfr.id = ? AND p.deleted_at IS NULL AND {$scope}", 'i', [$requestId]);
                $procEvent = match ($action) {
                    'edit' => 'account_gaps_schedule_updated',
                    'remove' => ($link['payment_operation_status'] ?? '') === 'Completed With Exceptions'
                        ? 'account_gaps_schedule_removed_after_exception' : 'account_gaps_schedule_removed',
                    'restore' => 'account_gaps_schedule_restored',
                };
                foreach ($purchases as $purchase) {
                    procurementLocalFinalRecordEvent($conn, (int) $purchase['purchase_id'], $procEvent, $actor,
                        ['supplier_fund_request_id' => $requestId, 'schedule_id' => $id, 'schedule_ids' => [$id],
                            'payment_batch_id' => $batchId, 'schedule_correction_id' => $event, 'reason' => $reason,
                            'changed_fields' => array_keys($changed), 'schedule_only' => true]);
                }
            }
        }
    }
    if ($kind === 'supplier' && $action === 'remove') return;
    accountNotificationPublish($conn, [
        'type' => 'gaps_schedule_' . ($action === 'edit' ? 'updated' : ($action === 'remove' ? 'removed' : 'restored')),
        'category' => $kind === 'supplier' ? 'supplier_payment' : 'advance_payment',
        'severity' => 'warning', 'title' => 'GAPS schedule correction',
        'message' => ucfirst($kind) . " GAPS schedule #{$id}: {$action}. The linked payment workflow is unchanged.",
        'actor' => $actor, 'entity_type' => 'gaps_schedule', 'entity_id' => (string) $id,
        'route' => gapsCorrectionConfig($kind)['route'],
        'payload' => ['schedule_id' => $id, 'schedule_correction_id' => $event, 'action' => $action],
    ]);
}

function gapsCorrectionEdit(mysqli $conn, string $kind, array $data, array $actor): array
{
    $id = gapsCorrectionIds([$data['id'] ?? null])[0];
    $reason = gapsCorrectionReason($data['reason'] ?? null);
    $values = gapsCorrectionValues($kind, $data);
    $table = gapsCorrectionConfig($kind)['table'];
    $before = gapsCorrectionRow($conn, $kind, $id, true);
    if (gapsCorrectionArchiveRow($conn, $kind, $id)) {
        throw new RuntimeException('Restore this removed schedule before editing it.', 409);
    }
    if (isset($data['expected'])) {
        if (!is_array($data['expected'])) throw new RuntimeException('Invalid correction snapshot.', 400);
        foreach (array_keys($values) as $field) {
            if (array_key_exists($field, $data['expected'])
                && (string) ($data['expected'][$field] ?? '') !== (string) ($before[$field] ?? '')) {
                throw new RuntimeException('This schedule has changed since you opened it. Refresh before editing.', 409);
            }
        }
    }
    $links = gapsCorrectionLinks($conn, $kind, [$id], true);
    // Amount/beneficiary/date/batch can now change, but never the underlying request.
    $sets = implode(', ', array_map(static fn(string $key): string => "`{$key}` = ?", array_keys($values)));
    $stmt = gapsCorrectionQuery($conn, "UPDATE {$table} SET {$sets} WHERE id = ?",
        str_repeat('s', count($values)) . 'i', array_merge(array_values($values), [$id]));
    $stmt->close();
    $after = gapsCorrectionRow($conn, $kind, $id);
    $changed = [];
    foreach ($values as $key => $_) {
        if ((string) ($before[$key] ?? '') !== (string) ($after[$key] ?? '')) {
            $changed[$key] = ['previous' => $before[$key] ?? null, 'current' => $after[$key] ?? null];
        }
    }
    if ($changed) {
        $event = gapsCorrectionEvent($conn, $kind, $id, 'edit', $actor, $reason, $before, $after, $links);
        gapsCorrectionLinkedHistory($conn, $kind, $id, 'edit', $event, $actor, $reason, $links, $changed);
    }
    return $after;
}

/** A marker distinguishes our removal from any previous exception removal. */
function gapsCorrectionMarker(int $event): string { return 'GAPS schedule correction #' . $event; }

function gapsCorrectionRemove(mysqli $conn, string $kind, array $ids, string $reason, array $actor): array
{
    $removed = [];
    foreach ($ids as $id) {
        $row = gapsCorrectionRow($conn, $kind, $id, true);
        if (gapsCorrectionArchiveRow($conn, $kind, $id)) {
            throw new RuntimeException("Schedule #{$id} has already been removed. Refresh the register.", 409);
        }
        $links = gapsCorrectionLinks($conn, $kind, [$id], true);
        $event = gapsCorrectionEvent($conn, $kind, $id, 'remove', $actor, $reason, $row, ['schedule' => $row, 'removed' => true], $links);
        $stmt = gapsCorrectionQuery($conn, 'INSERT INTO gaps_schedule_archive (schedule_kind,schedule_id,removal_event_id) VALUES (?,?,?)', 'sii', [$kind, $id, $event]);
        $stmt->close();
        // Mark only active artifact links Removed, as the old exception-removal workflow did.
        // The artifact identity, request mapping and payment operation are retained.
        foreach ($links as $link) {
            if ($link['artifact_status'] !== 'Active') continue;
            $stmt = gapsCorrectionQuery($conn, "UPDATE account_payment_artifacts SET artifact_status = 'Removed', removed_at = NOW(), removed_by = ?, removal_reason = ? WHERE id = ? AND artifact_status = 'Active'",
                'isi', [$actor['id'], gapsCorrectionMarker($event), (int) $link['artifact_link_id']]);
            if ($stmt->affected_rows !== 1) throw new RuntimeException('The payment link changed. Refresh and try again.', 409);
            $stmt->close();
        }
        gapsCorrectionLinkedHistory($conn, $kind, $id, 'remove', $event, $actor, $reason, $links);
        $removed[] = $id;
    }
    if ($kind === 'supplier' && $removed) {
        require_once __DIR__ . '/accountNotificationService.php';
        accountNotificationPublish($conn, [
            'type' => 'gaps_schedule_removed', 'action_key' => 'gaps_schedule_removed', 'category' => 'supplier_payment',
            'severity' => 'warning', 'title' => 'GAPS schedule records removed',
            'message' => count($removed) . ' Supplier GAPS schedule record(s) removed. Original payment records are unchanged.',
            'actor' => $actor, 'entity_type' => 'gaps_schedule', 'entity_id' => count($removed) === 1 ? (string) $removed[0] : count($removed) . '-records',
            'route' => gapsCorrectionConfig($kind)['route'], 'payload' => ['schedule_ids' => $removed, 'reason' => $reason],
        ]);
    }
    return $removed;
}

function gapsCorrectionRestore(mysqli $conn, string $kind, int $id, string $reason, array $actor): void
{
    $row = gapsCorrectionRow($conn, $kind, $id, true);
    $archive = gapsCorrectionArchiveRow($conn, $kind, $id);
    if (!$archive) throw new RuntimeException('This schedule is not removed.', 409);
    $eventId = (int) $archive['removal_event_id'];
    $events = gapsCorrectionRows($conn, "SELECT links_json FROM gaps_schedule_correction_events WHERE id = ? AND schedule_kind = ? AND schedule_id = ? AND action_type = 'remove'", 'isi', [$eventId, $kind, $id]);
    if (!$events) throw new RuntimeException('The removal audit record is missing; contact an administrator.', 409);
    $originalLinks = json_decode($events[0]['links_json'], true, 512, JSON_THROW_ON_ERROR);
    $current = gapsCorrectionLinks($conn, $kind, [$id], true);
    $byId = array_column($current, null, 'artifact_link_id');
    if (count($current) !== count($originalLinks)) throw new RuntimeException('Payment links changed after removal; review before restoring.', 409);
    foreach ($originalLinks as $link) {
        $currentLink = $byId[$link['artifact_link_id']] ?? null;
        if (!$currentLink || $currentLink['canonical_batch_id'] != $link['canonical_batch_id'] || $currentLink['request_ids_json'] !== $link['request_ids_json']) {
            throw new RuntimeException('Payment links changed after removal; review before restoring.', 409);
        }
        if ($link['artifact_status'] !== 'Active') {
            if ($currentLink['artifact_status'] !== $link['artifact_status'] || $currentLink['removal_reason'] !== $link['removal_reason']) {
                throw new RuntimeException('Payment links changed after removal; review before restoring.', 409);
            }
            continue;
        }
        $stmt = gapsCorrectionQuery($conn, "UPDATE account_payment_artifacts SET artifact_status = 'Active', removed_at = NULL, removed_by = NULL, removal_reason = NULL WHERE id = ? AND artifact_status = 'Removed' AND removal_reason = ?",
            'is', [(int) $link['artifact_link_id'], gapsCorrectionMarker($eventId)]);
        if ($stmt->affected_rows !== 1) throw new RuntimeException('Payment links changed after removal; review before restoring.', 409);
        $stmt->close();
    }
    $event = gapsCorrectionEvent($conn, $kind, $id, 'restore', $actor, $reason, ['schedule' => $row, 'removed' => true], $row, $current);
    $stmt = gapsCorrectionQuery($conn, 'DELETE FROM gaps_schedule_archive WHERE schedule_kind = ? AND schedule_id = ? AND removal_event_id = ?', 'sii', [$kind, $id, $eventId]);
    if ($stmt->affected_rows !== 1) throw new RuntimeException('The archive changed. Refresh and try again.', 409);
    $stmt->close();
    gapsCorrectionLinkedHistory($conn, $kind, $id, 'restore', $event, $actor, $reason, $current);
}

function gapsCorrectionList(mysqli $conn, string $kind, int $page): array
{
    $table = gapsCorrectionConfig($kind)['table'];
    $limit = 25;
    $offset = ($page - 1) * $limit;
    $total = (int) gapsCorrectionRows($conn, 'SELECT COUNT(*) AS total FROM gaps_schedule_archive WHERE schedule_kind = ?', 's', [$kind])[0]['total'];
    $rows = gapsCorrectionRows($conn, "SELECT a.schedule_id AS id, a.removed_at, e.reason, e.actor_email,
        s.suppliers_name, s.payment_amount, s.payment_date, s.batch
        FROM gaps_schedule_archive a INNER JOIN gaps_schedule_correction_events e ON e.id = a.removal_event_id
        LEFT JOIN {$table} s ON s.id = a.schedule_id WHERE a.schedule_kind = ?
        ORDER BY a.removed_at DESC, a.schedule_id DESC LIMIT ? OFFSET ?", 'sii', [$kind, $limit, $offset]);
    return ['data' => $rows, 'meta' => ['total' => $total, 'page' => $page, 'limit' => $limit]];
}

/** Keep existing route URLs and authentication; no shared router changes. */
function gapsCorrectionHandle(mysqli $conn, string $kind, bool $editRoute): void
{
    $transaction = false;
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, $editRoute ? ['PUT'] : ['GET','DELETE','PUT'], true)) {
            throw new RuntimeException('Route not found.', 405);
        }
        $user = authenticateUser();
        if (!in_array($user['integrity'] ?? '', ['Admin','Super_Admin'], true) || (int) ($user['id'] ?? 0) <= 0) {
            throw new RuntimeException('Only Admins can manage GAPS schedules.', 403);
        }
        $actor = ['id' => (int) $user['id'], 'email' => trim((string) ($user['email'] ?? 'account-user')) ?: 'account-user'];
        if ($method === 'GET') {
            $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
            if ($page === false) throw new RuntimeException('Invalid page.', 400);
            $response = ['status' => 'Success'] + gapsCorrectionList($conn, $kind, $page);
        } else {
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data)) throw new RuntimeException('Invalid input format.', 400);
            $conn->begin_transaction();
            $transaction = true;
            if ($editRoute) {
                $row = gapsCorrectionEdit($conn, $kind, $data, $actor);
                $response = ['status' => 'Success', 'message' => 'Schedule updated. Linked payment and request records are unchanged.', 'data' => $row];
            } elseif ($method === 'DELETE') {
                $ids = gapsCorrectionIds($data['paymentIds'] ?? null);
                $removed = gapsCorrectionRemove($conn, $kind, $ids, gapsCorrectionReason($data['reason'] ?? null), $actor);
                $response = ['status' => 'Success', 'message' => 'Schedules removed. Original records and payment history retained.', 'data' => ['removed_ids' => $removed, 'removed_count' => count($removed)]];
            } else {
                $id = gapsCorrectionIds([$data['id'] ?? null])[0];
                gapsCorrectionRestore($conn, $kind, $id, gapsCorrectionReason($data['reason'] ?? null), $actor);
                $response = ['status' => 'Success', 'message' => 'Schedule restored. No bank payment was initiated.'];
            }
            $conn->commit();
            $transaction = false;
        }
        http_response_code(200);
        echo gapsCorrectionJson($response);
    } catch (Throwable $error) {
        if ($transaction) $conn->rollback();
        $status = (int) $error->getCode();
        // Database exceptions can also have numeric error codes; never expose SQL details.
        if ($error instanceof mysqli_sql_exception || $status < 400 || $status > 599) $status = 500;
        if ($status >= 500) error_log('GAPS schedule correction: ' . $error->getMessage());
        http_response_code($status);
        echo gapsCorrectionJson(['status' => 'Failed', 'message' => $status >= 500 ? 'Unable to complete the schedule correction. No changes were saved. Check the server log.' : $error->getMessage()]);
    }
}
