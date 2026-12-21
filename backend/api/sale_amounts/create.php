<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';
require_once '../../utils/sale_amount_device_types.php';
require_once '../../utils/audit.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

requirePermission('sale_amounts.add');
$currentUser = authenticate();

$data = json_decode(file_get_contents('php://input'));

if (!$data) {
    sendResponse(false, 'Invalid payload', [], [], 400);
}

$saleAmount = $data->sale_amount ?? null;
$status = trim((string) ($data->status ?? 'Active'));
try {
    $deviceTypeIds = normalizeSaleAmountDeviceTypeIds($data->device_type_ids ?? []);
} catch (InvalidArgumentException $e) {
    sendResponse(false, $e->getMessage(), [], [], 400);
}

if ($saleAmount === null || $saleAmount === '') {
    sendResponse(
        false,
        'Sale amount is required.',
        [],
        [],
        400
    );
}

if (!is_numeric($saleAmount)) {
    sendResponse(
        false,
        'Sale amount must be a valid number.',
        [],
        [],
        400
    );
}

$saleAmount = round((float) $saleAmount, 2);

if ($saleAmount <= 0) {
    sendResponse(
        false,
        'Sale amount must be greater than 0.',
        [],
        [],
        400
    );
}

if (!in_array($status, ['Active', 'Inactive'], true)) {
    sendResponse(
        false,
        'Invalid status.',
        [],
        [],
        400
    );
}

$conn = (new Database())->getConnection();

if (!$conn) {
    sendResponse(
        false,
        'Database connection failed.',
        [],
        [],
        500
    );
}
requireSaleAmountDeviceTypeMappingSchema($conn);

/*
 * Duplicate amount check
 */
$check = $conn->prepare(
    'SELECT id
     FROM sale_amounts
     WHERE sale_amount = ?
     LIMIT 1'
);

$check->bind_param('d', $saleAmount);
$check->execute();

if ($check->get_result()->num_rows > 0) {
    $check->close();
    $conn->close();

    sendResponse(
        false,
        'Sale amount already exists.',
        [],
        [],
        409
    );
}

$check->close();

if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin sale amount save: ' . $error, [], [], 500);
}
try {
    $stmt = $conn->prepare(
        'INSERT INTO sale_amounts (sale_amount, status) VALUES (?, ?)'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare sale amount save: ' . $conn->error);
    }
    $stmt->bind_param('ds', $saleAmount, $status);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Failed to add sale amount: ' . $error);
    }
    $id = (int) $conn->insert_id;
    $stmt->close();
    replaceSaleAmountDeviceTypeMappings($conn, $id, $deviceTypeIds);
    writeCreatedFields($conn, $id, 'Sale Amount', [
        'sale_amount' => $saleAmount,
        'status' => $status
    ], $currentUser);
    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit sale amount save: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, 'Sale amount added successfully.', ['id' => $id]);
} catch (InvalidArgumentException $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 400);
} catch (Throwable $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>