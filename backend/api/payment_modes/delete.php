<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

$currentUser = authenticate();
requirePermission('payment_modes.delete');

$data = json_decode(file_get_contents('php://input'));
$id = (int) ($data->id ?? 0);
if ($id <= 0) {
    sendResponse(false, 'Payment mode ID is required.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$check = $conn->prepare('SELECT mode_name, status FROM payment_modes WHERE id = ? LIMIT 1');
if (!$check) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to prepare payment mode lookup: ' . $error, [], [], 500);
}
$check->bind_param('i', $id);
if (!$check->execute()) {
    $error = $check->error;
    $check->close();
    $conn->close();
    sendResponse(false, 'Failed to look up payment mode: ' . $error, [], [], 500);
}
$paymentMode = $check->get_result()->fetch_assoc();
$check->close();
if (!$paymentMode) {
    $conn->close();
    sendResponse(false, 'Payment mode not found.', [], [], 404);
}

$conn->begin_transaction();
try {
    writeDeleteSnapshot($conn, $id, 'Payment Mode', $paymentMode, $currentUser);
    $stmt = $conn->prepare('DELETE FROM payment_modes WHERE id = ?');
    if (!$stmt) {
        throw new RuntimeException('Failed to prepare payment mode delete: ' . $conn->error);
    }
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) {
        throw new RuntimeException('Failed to delete payment mode: ' . $stmt->error);
    }
    $stmt->close();
    $conn->commit();
    $conn->close();
    sendResponse(true, 'Payment mode deleted successfully.');
} catch (Throwable $error) {
    $conn->rollback();
    if (isset($stmt) && $stmt instanceof mysqli_stmt) {
        $stmt->close();
    }
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 500);
}
