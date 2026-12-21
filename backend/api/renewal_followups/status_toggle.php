<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/audit.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
renewalFollowupRequireStatusPermission('renewal_followup_statuses.activate');
$currentUser = authenticate();
$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid renewal status payload.', [], [], 400);
}
$id = filter_var($data->id ?? null, FILTER_VALIDATE_INT);
$status = trim((string) ($data->status ?? ''));
if ($id === false || $id <= 0 || !in_array($status, ['Active', 'Inactive'], true)) {
    sendResponse(false, 'Select a valid renewal status and state.', [], [], 400);
}
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$oldStmt = $conn->prepare('SELECT * FROM renewal_followup_statuses WHERE id = ? LIMIT 1');
$oldStmt->bind_param('i', $id);
$oldStmt->execute();
$oldStatus = $oldStmt->get_result()->fetch_assoc();
$oldStmt->close();
if (!$oldStatus) {
    $writeFields = [
        'status_name' => $oldStatus['status_name'],
        'status_type' => $oldStatus['status_type'],
        'color' => $oldStatus['color'],
        'display_order' => $oldStatus['display_order'],
        'status' => $status
    ];
    writeChangedFields($conn, $id, 'Renewal Follow-up Status', $oldStatus, $writeFields, $currentUser);
    $conn->close();
    sendResponse(false, 'Renewal follow-up status not found.', [], [], 404);
}
$stmt = $conn->prepare(
    'UPDATE renewal_followup_statuses SET status = ?, updated_at = NOW() WHERE id = ?'
);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal status update: ' . $error, [], [], 500);
}
$stmt->bind_param('si', $status, $id);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to update renewal status: ' . $error, [], [], 500);
}
$affected = $stmt->affected_rows;
$stmt->close();
if ($affected === 0) {
    $check = $conn->prepare('SELECT id FROM renewal_followup_statuses WHERE id = ? LIMIT 1');
    if (!$check) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to verify renewal status: ' . $error, [], [], 500);
    }
    $check->bind_param('i', $id);
    if (!$check->execute()) {
        $error = $check->error;
        $check->close();
        $conn->close();
        sendResponse(false, 'Unable to verify renewal status: ' . $error, [], [], 500);
    }
    $exists = $check->get_result()->num_rows > 0;
    $check->close();
    if (!$exists) {
        $conn->close();
        sendResponse(false, 'Renewal follow-up status not found.', [], [], 404);
    }
}
$conn->close();
sendResponse(true, 'Renewal follow-up status updated successfully.');

?>
