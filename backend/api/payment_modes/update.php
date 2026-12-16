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
requirePermission('payment_modes.edit');

$data = json_decode(file_get_contents('php://input'));
$id = (int) ($data->id ?? 0);
$modeName = trim((string) ($data->mode_name ?? ''));
$status = trim((string) ($data->status ?? 'Active'));
if ($id <= 0) {
    sendResponse(false, 'Payment mode ID is required.', [], [], 400);
}
if ($modeName === '' || mb_strlen($modeName) > 50) {
    sendResponse(false, 'Payment mode must contain between 1 and 50 characters.', [], [], 400);
}
if (!in_array($status, ['Active', 'Inactive'], true)) {
    sendResponse(false, 'Invalid payment mode status.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$exists = $conn->prepare('SELECT mode_name, status FROM payment_modes WHERE id = ? LIMIT 1');
if (!$exists) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to prepare payment mode lookup: ' . $error, [], [], 500);
}
$exists->bind_param('i', $id);
if (!$exists->execute()) {
    $error = $exists->error;
    $exists->close();
    $conn->close();
    sendResponse(false, 'Failed to look up payment mode: ' . $error, [], [], 500);
}
$oldMode = $exists->get_result()->fetch_assoc();
$exists->close();
if (!$oldMode) {
    $conn->close();
    sendResponse(false, 'Payment mode not found.', [], [], 404);
}

$check = $conn->prepare('SELECT id FROM payment_modes WHERE LOWER(mode_name) = LOWER(?) AND id != ? LIMIT 1');
if (!$check) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to prepare payment mode duplicate check: ' . $error, [], [], 500);
}
$check->bind_param('si', $modeName, $id);
if (!$check->execute()) {
    $error = $check->error;
    $check->close();
    $conn->close();
    sendResponse(false, 'Failed to check payment mode: ' . $error, [], [], 500);
}
if ($check->get_result()->num_rows > 0) {
    $check->close();
    $conn->close();
    sendResponse(false, 'Payment mode already exists.', [], [], 409);
}
$check->close();

$stmt = $conn->prepare('UPDATE payment_modes SET mode_name = ?, status = ? WHERE id = ?');
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to prepare payment mode update: ' . $error, [], [], 500);
}
$stmt->bind_param('ssi', $modeName, $status, $id);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Failed to update payment mode: ' . $error, [], [], 500);
}
$stmt->close();
writeChangedFields($conn, $id, 'Payment Mode', $oldMode, ['mode_name' => $modeName, 'status' => $status], $currentUser);
$conn->close();

sendResponse(true, 'Payment mode updated successfully.');
