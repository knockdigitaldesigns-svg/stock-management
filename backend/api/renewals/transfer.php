<?php
require_once __DIR__ . '/assignment_common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$data = json_decode(file_get_contents('php://input'));
if (!is_object($data) || !isset($data->renewal_ids) || !is_array($data->renewal_ids)) {
    sendResponse(false, 'A list of renewal IDs and a receiving employee are required.', [], [], 400);
}
$targetEmployeeId = filter_var($data->employee_id ?? null, FILTER_VALIDATE_INT);
if ($targetEmployeeId === false || $targetEmployeeId <= 0) {
    sendResponse(false, 'Select an eligible employee to receive the renewals.', [], [], 400);
}
$renewalIds = [];
foreach ($data->renewal_ids as $renewalId) {
    $validatedId = filter_var($renewalId, FILTER_VALIDATE_INT);
    if ($validatedId === false || $validatedId <= 0) {
        sendResponse(false, 'Renewal IDs must be positive integers.', [], [], 400);
    }
    $renewalIds[] = $validatedId;
}
$renewalIds = array_values(array_unique($renewalIds));
if (!$renewalIds) {
    sendResponse(false, 'Select at least one renewal to transfer.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$transferredByUserId = requireRenewalDistributionAccess($conn, ['customer_renewals.transfer']);
$auditUser = authenticate();
ensureRenewalTables($conn);
$eligibleUserCondition = renewalDistributionEligibleUserCondition();
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to start renewal transfer: ' . $error, [], [], 500);
}

$employeeStmt = $conn->prepare(
    "SELECT u.id FROM users u
     LEFT JOIN roles r ON r.id = u.role_id
     WHERE u.id = ? AND {$eligibleUserCondition}
     LIMIT 1 FOR UPDATE"
);
if (!$employeeStmt) {
    $error = $conn->error;
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to validate receiving employee: ' . $error, [], [], 500);
}
$employeeStmt->bind_param('i', $targetEmployeeId);
if (!$employeeStmt->execute()) {
    $error = $employeeStmt->error;
    $employeeStmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to validate receiving employee: ' . $error, [], [], 500);
}
if ($employeeStmt->get_result()->num_rows === 0) {
    $employeeStmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'The receiving user is not eligible to receive renewals.', [], [], 400);
}
$employeeStmt->close();

$renewalStmt = $conn->prepare('SELECT customer_id, assigned_user_id FROM customer_renewals WHERE id = ? FOR UPDATE');
$updateStmt = $conn->prepare(
    'UPDATE customer_renewals
     SET assigned_user_id = ?, assigned_by_user_id = ?, assigned_at = NOW(),
         followup_assignment_after_id = COALESCE(
             (SELECT MAX(id) FROM customer_renewal_followups WHERE renewal_id = ?),
             0
         )
     WHERE id = ? AND assigned_user_id = ?'
);
if (!$renewalStmt || !$updateStmt) {
    $error = $conn->error;
    if ($renewalStmt) $renewalStmt->close();
    if ($updateStmt) $updateStmt->close();
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal transfer: ' . $error, [], [], 500);
}

$transferred = 0;
$unchanged = 0;
foreach ($renewalIds as $renewalId) {
    $renewalStmt->bind_param('i', $renewalId);
    if (!$renewalStmt->execute()) {
        $error = $renewalStmt->error;
        $renewalStmt->close();
        $updateStmt->close();
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to validate selected renewals: ' . $error, [], [], 500);
    }
    $renewal = $renewalStmt->get_result()->fetch_assoc();
    if (!$renewal || (int) ($renewal['assigned_user_id'] ?? 0) <= 0) {
        $renewalStmt->close();
        $updateStmt->close();
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'One or more selected renewals are not assigned. No transfers were applied.', [], [], 409);
    }
    $previousEmployeeId = (int) $renewal['assigned_user_id'];
    if ($previousEmployeeId === $targetEmployeeId) {
        $unchanged++;
        continue;
    }
    $updateStmt->bind_param('iiiii', $targetEmployeeId, $transferredByUserId, $renewalId, $renewalId, $previousEmployeeId);
    if (!$updateStmt->execute() || $updateStmt->affected_rows !== 1) {
        $error = $updateStmt->error ?: 'The renewal transfer did not update exactly one record.';
        $renewalStmt->close();
        $updateStmt->close();
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to transfer selected renewals: ' . $error, [], [], 500);
    }
    writeAuditSnapshot(
        $conn,
        (int) $renewal['customer_id'],
        'Renewal',
        'Transfer',
        ['assigned_user_id' => $previousEmployeeId],
        ['assigned_user_id' => $targetEmployeeId],
        $auditUser
    );
    $transferred++;
}
$renewalStmt->close();
$updateStmt->close();
if (!$conn->commit()) {
    $error = $conn->error;
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Unable to commit renewal transfer: ' . $error, [], [], 500);
}
$conn->close();

sendResponse(true, 'Renewals transferred successfully.', [
    'transferred' => $transferred,
    'unchanged' => $unchanged,
    'total' => count($renewalIds)
]);
?>
