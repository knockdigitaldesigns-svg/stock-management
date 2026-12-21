<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/audit.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid renewal status payload.', [], [], 400);
}
$currentUser = authenticate();
$id = isset($data->id) ? filter_var($data->id, FILTER_VALIDATE_INT) : null;
$userId = renewalFollowupRequireStatusPermission(
    $id === null ? 'renewal_followup_statuses.add' : 'renewal_followup_statuses.edit'
);
$statusName = trim((string) ($data->status_name ?? ''));
$statusType = trim((string) ($data->status_type ?? ''));
$color = trim((string) ($data->color ?? ''));
$displayOrder = filter_var($data->display_order ?? 0, FILTER_VALIDATE_INT);
$statusTypes = ['Open', 'Active', 'Resolved', 'Lost'];
if ($id === false || ($id !== null && $id <= 0)) {
    sendResponse(false, 'A valid renewal status ID is required.', [], [], 400);
}
if ($statusName === '' || mb_strlen($statusName) > 100) {
    sendResponse(false, 'Status name is required and must be 100 characters or fewer.', [], [], 400);
}
if (!in_array($statusType, $statusTypes, true)) {
    sendResponse(false, 'Select a valid renewal status type.', [], [], 400);
}
if (!preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color)) {
    sendResponse(false, 'Color must be a valid 3- or 6-digit hex color.', [], [], 400);
}
if ($displayOrder === false || $displayOrder < 0) {
    sendResponse(false, 'Display order must be a whole number greater than or equal to zero.', [], [], 400);
}
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
if ($id !== null) {
    $existing = $conn->prepare('SELECT * FROM renewal_followup_statuses WHERE id = ? LIMIT 1');
    if (!$existing) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to validate renewal status: ' . $error, [], [], 500);
    }
    $existing->bind_param('i', $id);
    if (!$existing->execute()) {
        $error = $existing->error;
        $existing->close();
        $conn->close();
        sendResponse(false, 'Unable to validate renewal status: ' . $error, [], [], 500);
    }
    $oldStatus = $existing->get_result()->fetch_assoc();
    $exists = $oldStatus !== null;
    $existing->close();
    if (!$exists) {
        $conn->close();
        sendResponse(false, 'Renewal follow-up status not found.', [], [], 404);
    }
}
$duplicate = $conn->prepare(
    'SELECT id FROM renewal_followup_statuses
     WHERE LOWER(TRIM(status_name)) = LOWER(?)' . ($id !== null ? ' AND id <> ?' : '') . '
     LIMIT 1'
);
if (!$duplicate) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to validate status name: ' . $error, [], [], 500);
}
if ($id !== null) {
    $duplicate->bind_param('si', $statusName, $id);
} else {
    $duplicate->bind_param('s', $statusName);
}
if (!$duplicate->execute()) {
    $error = $duplicate->error;
    $duplicate->close();
    $conn->close();
    sendResponse(false, 'Unable to validate status name: ' . $error, [], [], 500);
}
if ($duplicate->get_result()->num_rows > 0) {
    $duplicate->close();
    $conn->close();
    sendResponse(false, 'A renewal follow-up status with this name already exists.', [], [], 409);
}
$duplicate->close();

if ($id === null) {
    $stmt = $conn->prepare(
        'INSERT INTO renewal_followup_statuses
            (status_name, status_type, color, display_order, status, created_by_user_id)
         VALUES (?, ?, ?, ?, \'Active\', ?)'
    );
    if (!$stmt) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to prepare renewal status creation: ' . $error, [], [], 500);
    }
    $stmt->bind_param('sssii', $statusName, $statusType, $color, $displayOrder, $userId);
} else {
    $stmt = $conn->prepare(
        'UPDATE renewal_followup_statuses
         SET status_name = ?, status_type = ?, color = ?, display_order = ?, updated_at = NOW()
         WHERE id = ?'
    );
    if (!$stmt) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to prepare renewal status update: ' . $error, [], [], 500);
    }
    $stmt->bind_param('sssii', $statusName, $statusType, $color, $displayOrder, $id);
}
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to save renewal follow-up status: ' . $error, [], [], 500);
}
$savedId = $id ?? $conn->insert_id;
$stmt->close();
if ($id !== null) {
    writeChangedFields($conn, $savedId, 'Renewal Follow-up Status', $oldStatus, [
        'status_name' => $statusName,
        'status_type' => $statusType,
        'color' => $color,
        'display_order' => $displayOrder
    ], $currentUser);
} else {
    writeCreatedFields($conn, $savedId, 'Renewal Follow-up Status', [
        'status_name' => $statusName,
        'status_type' => $statusType,
        'color' => $color,
        'display_order' => $displayOrder,
        'status' => 'Active'
    ], $currentUser);
}
$conn->close();
sendResponse(true, 'Renewal follow-up status saved successfully.', ['id' => $savedId]);

?>
