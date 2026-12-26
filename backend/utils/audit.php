<?php

function canonicalHistoryModule(string $module): string
{
    $aliases = [
        'Customer' => 'Customer Details',
        'Customer Vehicle Details' => 'Customer Details',
        'Customer Installation' => 'Customer Details',
        'Customer Payment' => 'Customer Details',
        'Customer Cash Collection' => 'Customer Details',
        'Customer Reports' => 'Customer Details',
        'Renewal' => 'Renewals',
        'Renewals' => 'Renewals',
        'Renewal Follow-up' => 'Renewal Follow-ups',
        'Renewal Follow-ups' => 'Renewal Follow-ups',
        'Renewal Follow-up Status' => 'Renewal Statuses',
        'Renewal Statuses' => 'Renewal Statuses',
        'Dealer SIM Activation' => 'Dealer SIM Activation',
        'Stock Allocation Payment' => 'Stock Management',
        'Stock Allocation SIM Lifecycle' => 'SIM Maintenance',
        'Stock Allocation' => 'Stock Management',
        'Device' => 'Device Maintenance',
        'SIM' => 'SIM Maintenance',
        'Role' => 'Roles & Permissions',
        'Role Permissions' => 'Roles & Permissions',
        'Roles' => 'Roles & Permissions',
        'User' => 'Add User',
        'Users' => 'Add User',
        'Payment Mode' => 'Payment Modes',
        'Payment Modes' => 'Payment Modes',
        'Platform' => 'Settings',
        'Device Type' => 'Device Types',
        'Device Types' => 'Device Types',
        'Vehicle Type' => 'Vehicle Types',
        'Vehicle Types' => 'Vehicle Types',
        'Lead Closure' => 'Lead Closure',
        'Sale Amount' => 'Sale Amount',
        'SIM Validity' => 'SIM Validity',
        'Attendance Settings' => 'Attendance Settings',
        'CRM Lead Status' => 'Lead Status Master',
        'CRM Lead Stage' => 'Lead Stage Master',
        'CRM Pipeline' => 'Pipeline Management',
        'CRM Campaign' => 'Campaign Management',
        'CRM Lead Workflow' => 'All Leads',
        'CRM Lead Follow-up' => 'Follow-ups',
        'CRM Lead Closure' => 'Form Approval',
        'CRM Lead' => 'All Leads',
        'CRM' => 'CRM',
        'Support Ticket' => 'Support',
        'Support Question' => 'Support',
        'Verification' => 'Verification',
        'Renewal Verification' => 'Renewal Verification',
        'My Verification Requests' => 'My Verification Requests',
        'Transaction ID Lookup' => 'Transaction ID Lookup',
        'Employee Working Reports' => 'Employee Working Reports'
    ];
    $module = trim($module);
    return $aliases[$module] ?? $module;
}

function auditActor(array $user): array
{
    $actorId = (int) ($user['auth_user_id'] ?? $user['user_id'] ?? 0);
    return [
        'id' => $actorId,
        'name' => (string) ($user['username'] ?? 'Unknown user')
    ];
}

function auditValue($value): ?string
{
    if ($value === null) {
        return null;
    }

    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    if (is_array($value) || is_object($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return (string) $value;
}

function auditSanitize(array $data): array
{
    foreach (['password', 'password_hash', 'token', 'jwt', 'access_token', 'refresh_token'] as $sensitive) {
        unset($data[$sensitive]);
    }
    return $data;
}

function customerAuditSnapshot(mysqli $conn, int $customerId): array
{
    $snapshot = [];
    $stmt = $conn->prepare('SELECT c.*, p.platform_name FROM customers c LEFT JOIN platforms p ON p.id = c.platform_id WHERE c.id = ? LIMIT 1');
    $stmt->bind_param('i', $customerId);
    $stmt->execute();
    $snapshot['customer'] = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    $fetch = static function (mysqli $conn, string $sql, int $customerId): array {
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $customerId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    };
    $snapshot['vehicles'] = $fetch($conn, 'SELECT cv.*, vt.vehicle_type, dt.device_type AS device_model FROM customer_vehicle_details cv LEFT JOIN vehicle_types vt ON vt.id = cv.vehicle_type_id LEFT JOIN device_types dt ON dt.id = cv.device_model_id WHERE cv.customer_id = ? ORDER BY cv.id', $customerId);
    $snapshot['installations'] = $fetch($conn, "SELECT ci.*, COALESCE(t.technician_name, d.dealer_name) AS installation_person, lc.lead_closure_name, COALESCE(NULLIF(TRIM(closure_user.employee_name), ''), NULLIF(TRIM(closure_user.username), '')) AS lead_closure_by_user, closure_technician.technician_name AS lead_closure_by_technician FROM customer_installations ci LEFT JOIN technicians t ON t.id = ci.installation_person_id AND ci.installation_person_type = 'Technician' LEFT JOIN dealers d ON d.id = ci.installation_person_id AND ci.installation_person_type = 'Dealer' LEFT JOIN lead_closures lc ON lc.id = ci.lead_closure_id LEFT JOIN users closure_user ON closure_user.id = ci.lead_closure_by_user_id LEFT JOIN technicians closure_technician ON closure_technician.id = ci.lead_closure_by_technician_id WHERE ci.customer_id = ? ORDER BY ci.id", $customerId);
    $snapshot['payments'] = $fetch($conn, 'SELECT * FROM customer_payments WHERE customer_id = ? ORDER BY id', $customerId);
    $snapshot['cash_collections'] = $fetch($conn, 'SELECT * FROM customer_cash_collections WHERE customer_id = ? ORDER BY id', $customerId);
    return auditSanitize($snapshot);
}

function writeAuditSnapshot(mysqli $conn, int $recordId, string $module, string $action, ?array $old, ?array $new, array $user): void
{
    writeAudit($conn, $recordId, $module, $action, 'record_snapshot', $old, $new, $user);
}

function writeAudit(mysqli $conn, int $recordId, string $module, string $action, ?string $field, $oldValue, $newValue, array $user): void
{
    $module = canonicalHistoryModule($module);
    $actor = auditActor($user);
    if ($actor['id'] > 0) {
        $actorStmt = $conn->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
        if ($actorStmt) {
            $actorStmt->bind_param('i', $actor['id']);
            $actorStmt->execute();
            $actorRow = $actorStmt->get_result()->fetch_assoc();
            $actorStmt->close();
            if (!empty($actorRow['username'])) {
                $actor['name'] = $actorRow['username'];
            }
        }
    }
    $old = auditValue($oldValue);
    $new = auditValue($newValue);
    $representedUserId = !empty($user['impersonating'])
        ? (int) ($user['represented_user_id'] ?? $user['user_id'] ?? 0)
        : null;
    $stmt = $conn->prepare('INSERT INTO history (customer_id, module, action, field_changed, old_value, new_value, changed_by_user_id, represented_by_user_id, changed_by_name, changed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare audit history insert: ' . $conn->error);
    }
    $stmt->bind_param('isssssiis', $recordId, $module, $action, $field, $old, $new, $actor['id'], $representedUserId, $actor['name']);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to write audit history: ' . $error);
    }
    $stmt->close();
}

function writeChangedFields(mysqli $conn, int $recordId, string $module, array $old, array $new, array $user): void
{
    writeAuditSnapshot($conn, $recordId, $module, 'Edit', auditSanitize($old), auditSanitize($new), $user);
    foreach ($new as $field => $newValue) {
        $oldValue = $old[$field] ?? null;
        if ((string) ($oldValue ?? '') === (string) ($newValue ?? '')) {
            continue;
        }
        writeAudit($conn, $recordId, $module, 'Edit', $field, $oldValue, $newValue, $user);
    }
}

function writeDeleteSnapshot(mysqli $conn, int $recordId, string $module, array $old, array $user): void
{
    writeAuditSnapshot($conn, $recordId, $module, 'Delete', auditSanitize($old), null, $user);
}

function writeCreatedFields(mysqli $conn, int $recordId, string $module, array $created, array $user): void
{
    writeAuditSnapshot($conn, $recordId, $module, 'Create', null, auditSanitize($created), $user);
    foreach ($created as $field => $value) {
        writeAudit($conn, $recordId, $module, 'Create', $field, null, $value, $user);
    }
}