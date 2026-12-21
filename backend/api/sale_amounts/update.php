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

requirePermission('sale_amounts.edit');
$currentUser = authenticate();

$data = json_decode(file_get_contents('php://input'));

if (!$data) {
    sendResponse(false, 'Invalid payload', [], [], 400);
}

$id = (int) ($data->id ?? 0);

$saleAmount = $data->sale_amount ?? null;

$status = trim(
    (string) ($data->status ?? 'Active')
);
try {
    $deviceTypeIds = normalizeSaleAmountDeviceTypeIds($data->device_type_ids ?? []);
} catch (InvalidArgumentException $e) {
    sendResponse(false, $e->getMessage(), [], [], 400);
}

if ($id <= 0) {
    sendResponse(
        false,
        'Invalid sale amount ID.',
        [],
        [],
        400
    );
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
 * Exclude current record
 */
$check = $conn->prepare(
    'SELECT id
     FROM sale_amounts
     WHERE sale_amount = ?
       AND id != ?
     LIMIT 1'
);

$check->bind_param(
    'di',
    $saleAmount,
    $id
);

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

/*
 * Check record exists
 */
$exists = $conn->prepare(
    'SELECT *
     FROM sale_amounts
     WHERE id = ?
     LIMIT 1'
);

$exists->bind_param('i', $id);
$exists->execute();

$oldSaleAmount = $exists->get_result()->fetch_assoc();
if (!$oldSaleAmount) {
    $exists->close();
    $conn->close();

    sendResponse(
        false,
        'Sale amount not found.',
        [],
        [],
        404
    );
}

$exists->close();

if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin sale amount update: ' . $error, [], [], 500);
}
try {
    $stmt = $conn->prepare(
        'UPDATE sale_amounts SET sale_amount = ?, status = ? WHERE id = ?'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare sale amount update: ' . $conn->error);
    }
    $stmt->bind_param('dsi', $saleAmount, $status, $id);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Failed to update sale amount: ' . $error);
    }
    $stmt->close();
    replaceSaleAmountDeviceTypeMappings($conn, $id, $deviceTypeIds);
    writeChangedFields($conn, $id, 'Sale Amount', $oldSaleAmount, [
        'sale_amount' => $saleAmount,
        'status' => $status
    ], $currentUser);
    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit sale amount update: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, 'Sale amount updated successfully.');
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