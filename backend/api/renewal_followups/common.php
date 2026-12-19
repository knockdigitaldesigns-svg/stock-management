<?php

require_once __DIR__ . '/../renewals/common.php';

function renewalFollowupRequireStatusPermission($permission) {
    $user = authenticate();
    requirePermission($permission);
    $userId = (int) ($user['user_id'] ?? 0);
    if ($userId <= 0) {
        sendResponse(false, 'Invalid authenticated user.', [], [], 401);
    }
    return $userId;
}

function renewalFollowupRequireAccess($conn, $renewalId, $userId) {
    $assigneeId = renewalEmployeeAssigneeIdForUser($conn, $userId);
    $stmt = $conn->prepare('SELECT assigned_user_id FROM customer_renewals WHERE id = ? LIMIT 1');
    if (!$stmt) {
        sendResponse(false, 'Unable to validate renewal access: ' . $conn->error, [], [], 500);
    }
    $stmt->bind_param('i', $renewalId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        sendResponse(false, 'Unable to validate renewal access: ' . $error, [], [], 500);
    }
    $renewal = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$renewal || (int) ($renewal['assigned_user_id'] ?? 0) <= 0 ||
        ($assigneeId !== null && (int) $renewal['assigned_user_id'] !== $assigneeId)) {
        sendResponse(false, 'Renewal not found.', [], [], 404);
    }
}

function renewalFollowupBind($stmt, $types, $values) {
    if ($types === '') {
        return;
    }
    $bindings = [$types];
    foreach ($values as $key => $value) {
        $bindings[] = &$values[$key];
    }
    call_user_func_array([$stmt, 'bind_param'], $bindings);
}

?>
