<?php

declare(strict_types=1);
require_once __DIR__ . '/../includes/gapsScheduleCorrectionService.php';
$checks = [];
function rejects(callable $call): bool {
    try { $call(); return false; } catch (RuntimeException $e) { return $e->getCode() === 400; }
}
$payload = ['supplier_name' => 'Corrected supplier', 'suppliers_id' => '00125', 'payment_amount' => '1,025.7',
    'payment_date' => '2026-12-14', 'batch' => 2, 'bank_name' => 'Bank', 'account_number' => '0012345678',
    'account_name' => 'Corrected beneficiary', 'sort_code' => '012345', 'invoice_numbers' => 'INV-001',
    'po_numbers' => 'PO-002', 'percentages' => '25.5', 'remark' => 'Corrected schedule narration'];
foreach (['supplier','advance','expense'] as $kind) {
    $row = gapsCorrectionValues($kind, $payload);
    $config = gapsCorrectionConfig($kind);
    $checks[$kind.'_amount_exact'] = $row['payment_amount'] === '1025.70';
    $checks[$kind.'_supplier_editable'] = $row[$config['supplier']] === '00125' && $row['suppliers_name'] === 'Corrected supplier';
    $checks[$kind.'_bank_zeroes'] = $row['account_number'] === '0012345678' && $row['sort_code'] === '012345';
    $checks[$kind.'_date_and_batch'] = $row['payment_date'] === '2026-12-14' && $row['batch'] === 2;
    $checks[$kind.'_custom_remark'] = $row['remark'] === 'Corrected schedule narration';
    $checks[$kind.'_no_status_or_source_mutation'] = !array_intersect(array_keys($row), ['payment_status','payment_operation_id','userId','id','request_id','amount_paid']);
    $checks[$kind.'_negative_amount_rejected'] = rejects(fn() => gapsCorrectionValues($kind, array_replace($payload, ['payment_amount'=>'-20'])));
    $checks[$kind.'_invalid_date_rejected'] = rejects(fn() => gapsCorrectionValues($kind, array_replace($payload, ['payment_date'=>'2026-02-30'])));
    $checks[$kind.'_invalid_batch_rejected'] = rejects(fn() => gapsCorrectionValues($kind, array_replace($payload, ['batch'=>11])));
}
$checks['supplier_invoice_and_po'] = isset(gapsCorrectionValues('supplier',$payload)['invoice_numbers'],gapsCorrectionValues('supplier',$payload)['po_numbers']);
$checks['advance_percentages'] = gapsCorrectionValues('advance',$payload)['percentages'] === '25.5';
$checks['advance_no_invoice_column'] = !isset(gapsCorrectionValues('advance',$payload)['invoice_numbers']);
$checks['expense_no_po_column'] = !isset(gapsCorrectionValues('expense',$payload)['po_numbers']);
$checks['advance_invalid_percent_rejected'] = rejects(fn() => gapsCorrectionValues('advance', array_replace($payload, ['percentages'=>'101'])));
$checks['empty_description_generates_default'] = gapsCorrectionValues('expense',array_replace($payload,['remark'=>'']))['remark'] === 'INV-001';
$checks['blank_reason_rejected'] = rejects(fn() => gapsCorrectionReason('  '));
$checks['long_reason_rejected'] = rejects(fn() => gapsCorrectionReason(str_repeat('a',256)));
$checks['reason_trimmed'] = gapsCorrectionReason('  Corrected reference  ') === 'Corrected reference';
$checks['ids_sorted_deduplicated'] = gapsCorrectionIds([3,'1',3,2]) === [1,2,3];
$checks['invalid_id_rejected'] = rejects(fn() => gapsCorrectionIds([1,'1 OR 1=1']));
$checks['empty_selection_rejected'] = rejects(fn() => gapsCorrectionIds([]));
$checks['over_limit_rejected'] = rejects(fn() => gapsCorrectionIds(range(1,101)));
$checks['distinct_kind_mapping'] = count(array_unique(array_map(fn($kind)=>gapsCorrectionConfig($kind)['table'],['supplier','advance','expense']))) === 3;
$checks['canonical_types_distinct'] = gapsCorrectionConfig('supplier')['type'] === 'local_final_purchase' && gapsCorrectionConfig('advance')['type'] === 'local_advance_purchase' && gapsCorrectionConfig('expense')['type'] === null;
$checks['marker_unique'] = gapsCorrectionMarker(1) !== gapsCorrectionMarker(2);
$service = file_get_contents(__DIR__.'/../includes/gapsScheduleCorrectionService.php');
$checks['authorization_preserved'] = str_contains($service,"['Admin','Super_Admin']") && str_contains($service,'authenticateUser()');
$checks['no_hard_delete_of_original_schedule'] = !preg_match('/DELETE FROM (payment_schedule_tab|advance_payment_schedule_tab|other_payment_schedule|\{\$table\})/i',$service);
$checks['no_payment_or_request_updates'] = !preg_match('/UPDATE (account_payment_batches|account_payment_batch_items|supplier_fund_request_table|advance_payment_request|expense_fund_request_table|procurement_requests)/i',$service);
$checks['artifact_only_removal_and_restore'] = str_contains($service,"artifact_status = 'Removed'") && str_contains($service,"artifact_status = 'Active'") && str_contains($service,'AND removal_reason = ?');
$checks['transaction_and_rollback'] = str_contains($service,'begin_transaction()') && str_contains($service,'commit()') && str_contains($service,'rollback()');
$checks['row_locks_and_stale_guard'] = str_contains($service,'FOR UPDATE') && str_contains($service,'This schedule has changed since you opened it');
$checks['full_audit_before_after'] = str_contains($service,'before_json,after_json,links_json') && str_contains($service,'gapsCorrectionJson($before)') && str_contains($service,'gapsCorrectionJson($after)');
foreach (['supplier','advance','expense'] as $kind) {
    foreach (glob(__DIR__.'/../routes/gaps/'.$kind.'/*.php') as $file) {
        if (preg_match('/^(get|report)/',basename($file))) $checks[$kind.'_'.basename($file).'_filters_removed'] = str_contains(file_get_contents($file),'NOT EXISTS (SELECT 1 FROM gaps_schedule_archive');
    }
}
foreach (['routes/analytics/paymentSummary.php','routes/search/global.php','includes/accountScumlReportService.php'] as $path) {
    $checks[$path.'_filters_removed'] = str_contains(file_get_contents(__DIR__.'/../'.$path),'NOT EXISTS (SELECT 1 FROM gaps_schedule_archive');
}
$failed = array_keys(array_filter($checks,fn($ok)=>!$ok));
echo json_encode(['healthy'=>!$failed,'checks'=>count($checks),'passed'=>count($checks)-count($failed),'failed'=>$failed],JSON_PRETTY_PRINT).PHP_EOL;
exit($failed ? 1 : 0);
