<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/audit.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$user = authenticate();
requirePermission('renewal_followups.add');
$userId = (int) ($user['user_id'] ?? 0);
$data = json_decode(file_get_contents('php://input'));
if ($userId <= 0 || !is_object($data)) {
    sendResponse(false, 'Invalid follow-up request.', [], [], 400);
}
$renewalId = filter_var($data->renewal_id ?? null, FILTER_VALIDATE_INT);
$statusId = filter_var($data->renewal_status_id ?? null, FILTER_VALIDATE_INT);
$remarks = trim((string) ($data->remarks ?? ''));
$dateValue = trim((string) ($data->next_followup_date ?? ''));
$timeValue = trim((string) ($data->next_followup_time ?? ''));
if ($renewalId === false || $renewalId <= 0 || $statusId === false || $statusId <= 0) {
    sendResponse(false, 'Select a renewal and an active renewal follow-up status.', [], [], 400);
}
if ($remarks === '' || mb_strlen($remarks) > 5000) {
    sendResponse(false, 'Remarks are required and must be 5,000 characters or fewer.', [], [], 400);
}
if ($dateValue !== '' &&
    (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateValue) ||
        !checkdate((int) substr($dateValue, 5, 2), (int) substr($dateValue, 8, 2), (int) substr($dateValue, 0, 4)))) {
    sendResponse(false, 'Enter a valid next follow-up date.', [], [], 400);
}
if ($timeValue !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $timeValue)) {
    sendResponse(false, 'Enter a valid next follow-up time.', [], [], 400);
}
if ($dateValue === '' && $timeValue !== '') {
    sendResponse(false, 'A next follow-up time requires a date.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
ensureRenewalTables($conn);
$assigneeId = renewalEmployeeAssigneeIdForUser($conn, $userId);
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to start follow-up transaction: ' . $error, [], [], 500);
}

$renewalStmt = $conn->prepare('SELECT assigned_user_id FROM customer_renewals WHERE id = ? LIMIT 1 FOR UPDATE');
if (!$renewalStmt) {
    $error = $conn->error;
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to validate assigned renewal: ' . $error, [], [], 500);
}
$renewalStmt->bind_param('i', $renewalId);
if (!$renewalStmt->execute()) {
    $error = $renewalStmt->error;
    $renewalStmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to validate assigned renewal: ' . $error, [], [], 500);
}
$renewal = $renewalStmt->get_result()->fetch_assoc();
$renewalStmt->close();
if (!$renewal || (int) ($renewal['assigned_user_id'] ?? 0) <= 0 ||
    ($assigneeId !== null && (int) $renewal['assigned_user_id'] !== $assigneeId)) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Renewal not found.', [], [], 404);
}

$statusStmt = $conn->prepare(
    "SELECT id, status_type FROM renewal_followup_statuses
     WHERE id = ? AND status = 'Active'
     LIMIT 1 FOR UPDATE"
);
if (!$statusStmt) {
    $error = $conn->error;
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to validate follow-up status: ' . $error, [], [], 500);
}
$statusStmt->bind_param('i', $statusId);
if (!$statusStmt->execute()) {
    $error = $statusStmt->error;
    $statusStmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to validate follow-up status: ' . $error, [], [], 500);
}
$selectedStatus = $statusStmt->get_result()->fetch_assoc();
if (!$selectedStatus) {
    $statusStmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Select an active renewal follow-up status.', [], [], 400);
}
$statusStmt->close();
if ($selectedStatus['status_type'] === 'Resolved' && ($dateValue !== '' || $timeValue !== '')) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Resolved renewals cannot have another scheduled follow-up.', [], [], 400);
}

$nullableDate = $dateValue === '' ? null : $dateValue;
$nullableTime = $timeValue === '' ? null : $timeValue;
$stmt = $conn->prepare(
    'INSERT INTO customer_renewal_followups
        (renewal_id, renewal_status_id, remarks, next_followup_date, next_followup_time, recorded_by_user_id)
     VALUES (?, ?, ?, ?, ?, ?)'
);
if (!$stmt) {
    $error = $conn->error;
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal follow-up: ' . $error, [], [], 500);
}
$stmt->bind_param('iisssi', $renewalId, $statusId, $remarks, $nullableDate, $nullableTime, $userId);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to save renewal follow-up: ' . $error, [], [], 500);
}
$followupId = $conn->insert_id;
$stmt->close();
writeCreatedFields($conn, $followupId, 'Renewal Follow-up', [
    'renewal_id' => $renewalId,
    'renewal_status_id' => $statusId,
    'remarks' => $remarks,
    'next_followup_date' => $nullableDate,
    'next_followup_time' => $nullableTime
], $user);
if (!$conn->commit()) {
    $error = $conn->error;
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to commit renewal follow-up: ' . $error, [], [], 500);
}
$conn->close();

sendResponse(true, 'Renewal follow-up saved successfully.', ['id' => $followupId]);

?>
