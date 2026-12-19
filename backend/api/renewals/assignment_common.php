<?php

require_once __DIR__ . '/common.php';

function requireRenewalDistributionAccess($conn) {
    requirePermission('customer_renewals.edit');
    $user = authenticate();
    $userId = (int) ($user['user_id'] ?? 0);
    if ($userId <= 0) {
        sendResponse(false, 'Invalid authenticated user.', [], [], 401);
    }
    if (!isSuperAdminUser($userId)) {
        sendResponse(false, 'Only Super Admin can assign or transfer renewals.', [], [], 403);
    }
    return $userId;
}

function renewalDistributionEligibleUserCondition() {
    return "LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(r.role_name, ''), u.role, '')), ' ', ''), '_', ''), '-', '')) NOT IN ('dealer', 'technician')
        AND NOT EXISTS (SELECT 1 FROM dealers d WHERE d.user_id = u.id)
        AND NOT EXISTS (SELECT 1 FROM technicians t WHERE t.user_id = u.id)";
}

function getRenewalDistributionEmployees($conn) {
    $eligibleUserCondition = renewalDistributionEligibleUserCondition();
    $stmt = $conn->prepare(
        "SELECT u.id,
                COALESCE(NULLIF(u.employee_name, ''), u.username) AS employee_name,
                COALESCE(NULLIF(r.role_name, ''), u.role) AS role_name
         FROM users u
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE {$eligibleUserCondition}
         ORDER BY employee_name ASC, role_name ASC, u.id ASC"
    );
    if (!$stmt) {
        sendResponse(false, 'Unable to prepare employee list: ' . $conn->error, [], [], 500);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        sendResponse(false, 'Unable to load employees: ' . $error, [], [], 500);
    }
    $result = $stmt->get_result();
    $employees = [];
    while ($row = $result->fetch_assoc()) {
        $employees[] = $row;
    }
    $stmt->close();
    return $employees;
}

?>
