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
requirePermission('payment_modes.add');

$data = json_decode(file_get_contents('php://input'));
$modeName = trim((string) ($data->mode_name ?? ''));
$status = trim((string) ($data->status ?? 'Active'));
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

$check = $conn->prepare('SELECT id FROM payment_modes WHERE LOWER(mode_name) = LOWER(?) LIMIT 1');
if (!$check) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to prepare payment mode check: ' . $error, [], [], 500);
}
$check->bind_param('s', $modeName);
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

$stmt = $conn->prepare('INSERT INTO payment_modes (mode_name, status) VALUES (?, ?)');
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to prepare payment mode insert: ' . $error, [], [], 500);
}
$stmt->bind_param('ss', $modeName, $status);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Failed to add payment mode: ' . $error, [], [], 500);
}
$id = $stmt->insert_id;
$stmt->close();
writeCreatedFields($conn, $id, 'Payment Mode', ['mode_name' => $modeName, 'status' => $status], $currentUser);
$conn->close();

sendResponse(true, 'Payment mode added successfully.', ['id' => $id]);
