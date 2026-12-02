<?php

require 'vendor/autoload.php';
require_once 'includes/connection.php';
require_once 'includes/authMiddleware.php';

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
        throw new Exception("Route not found", 400);
    }

    // Authenticate user
    $userData = authenticateUser();
    $loggedInUserId = $userData['id'];
    $userEmail = $userData['email'];
    $userIntegrity = $userData['integrity'];

    if (!in_array($userIntegrity, ['Admin', 'Super_Admin'])) {
        throw new Exception("Unauthorized: Only Admins can update suppliers", 401);
    }

    // Decode request body
    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        throw new Exception("Invalid input format. Expected JSON object.", 400);
    }

    /**
     * Required fields
     */
    $requiredFields = ['id', 'supplier_name', 'supplier_number', 'wht_status'];
    foreach ($requiredFields as $field) {
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            throw new Exception("Field '{$field}' is required.", 400);
        }
    }

    $id = (int) $data['id'];
    if ($id <= 0) {
        throw new Exception("Invalid supplier ID provided.", 400);
    }

    // Clean inputs
    $supplier_name   = trim((string) $data['supplier_name']);
    $supplier_number = trim((string) $data['supplier_number']);
    $wht_status      = trim((string) $data['wht_status']);

    if (!preg_match('/^\d+$/', $supplier_number)) {
        throw new Exception("Supplier number must contain digits only.", 400);
    }

    // Compare decimal strings to avoid integer overflow on very long input.
    $digits = ltrim($supplier_number, '0');
    if (strlen($digits) > 10 || (strlen($digits) === 10 && strcmp($digits, '2147483647') > 0)) {
        throw new Exception("Supplier number must not exceed 2147483647.", 400);
    }

    if (!in_array($wht_status, ['0.00%', '2.00%', '5.00%', '7.50%'], true)) {
        throw new Exception("Invalid VAT / WHT status. Select a supported status.", 400);
    }

    /**
     * Check if record exists
     */
    $checkStmt = $conn->prepare("
        SELECT id 
        FROM suppliers_table 
        WHERE id = ?
    ");
    $checkStmt->bind_param("i", $id);
    $checkStmt->execute();
    $checkResult = $checkStmt->get_result();

    if ($checkResult->num_rows === 0) {
        throw new Exception("Supplier with ID {$id} not found.", 404);
    }
    $checkStmt->close();

    /**
     * Duplicate check (exclude current record)
     * supplier_name + supplier_number must be unique
     */
    $dupStmt = $conn->prepare("
        SELECT id
        FROM suppliers_table
        WHERE supplier_name = ? 
          AND supplier_number = ?
          AND id != ?
        LIMIT 1
    ");
    $dupStmt->bind_param("ssi", $supplier_name, $supplier_number, $id);
    $dupStmt->execute();
    $dupResult = $dupStmt->get_result();

    if ($dupResult->num_rows > 0) {
        throw new Exception(
            "Duplicate supplier detected: Supplier name and number already exist.",
            400
        );
    }
    $dupStmt->close();

    /**
     * Update supplier record
     */
    $updateStmt = $conn->prepare("
        UPDATE suppliers_table
        SET supplier_name = ?, supplier_number = ?, wht_status = ?
        WHERE id = ?
    ");
    $updateStmt->bind_param(
        "sssi",
        $supplier_name,
        $supplier_number,
        $wht_status,
        $id
    );

    if (!$updateStmt->execute()) {
        throw new Exception("Update failed: " . $updateStmt->error, 500);
    }
    $updateStmt->close();

    /**
     * Log action
     */
    $logStmt = $conn->prepare("
        INSERT INTO logs (userId, action, created_by)
        VALUES (?, ?, ?)
    ");
    $action = "$userEmail updated supplier ledger ({$supplier_name} - {$supplier_number}) [ID {$id}]";
    $logStmt->bind_param("iss", $loggedInUserId, $action, $userEmail);
    $logStmt->execute();
    $logStmt->close();

    /**
     * Fetch updated record
     */
    $fetchStmt = $conn->prepare("
        SELECT 
            id,
            supplier_name,
            supplier_number,
            wht_status,
            created_at
        FROM suppliers_table
        WHERE id = ?
    ");
    $fetchStmt->bind_param("i", $id);
    $fetchStmt->execute();
    $updatedData = $fetchStmt->get_result()->fetch_assoc();
    $fetchStmt->close();

    echo json_encode([
        "status" => "Success",
        "message" => "Supplier ledger updated successfully",
        "data" => $updatedData
    ]);

} catch (Exception $e) {
    error_log("Error: " . $e->getMessage());
    http_response_code($e->getCode() ?: 500);
    echo json_encode([
        "status" => "Failed",
        "message" => $e->getMessage()
    ]);
}
