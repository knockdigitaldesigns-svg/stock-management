<?php

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);


require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';
require_once __DIR__ . '/../crm_leads/access.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') sendResponse(false, 'Method not allowed', [], [], 405);
$currentUser = authenticate();
requirePermission('history.view');

$conn = (new Database())->getConnection();
if (!$conn) sendResponse(false, 'Database connection failed.', [], [], 500);
$userId = (int) ($currentUser['user_id'] ?? 0);
$canViewAllLeads = crmLeadsCanViewAll($userId, $conn);
$activeLeadCondition = crmLeadsHasSoftDeleteSchema($conn)
    ? ' AND workflow_lead.deleted_at IS NULL'
    : '';

function historyLookup(mysqli $conn, string $table, string $idColumn, string $nameColumn): array
{
    $values = [];
    $result = $conn->query("SELECT {$idColumn} AS lookup_id, {$nameColumn} AS lookup_name FROM {$table}");
    while ($result && ($row = $result->fetch_assoc())) {
        $values[(string) $row['lookup_id']] = $row['lookup_name'];
    }
    return $values;
}

function historyDisplayValue($value, string $field, array $lookups, ?string $ownerType = null): ?string
{
    if ($value === null || $value === '') return null;
    $raw = (string) $value;
    $parsed = json_decode($raw, true);
    if ($field === 'record_snapshot' && is_array($parsed)) {
        return json_encode(historyDisplaySnapshot($parsed, $lookups), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (is_array($parsed) && str_ends_with($field, '_id')) return $raw;
    if ($field === 'role_id') return $lookups['roles'][$raw] ?? $raw;
    if ($field === 'platform_id') return $lookups['platforms'][$raw] ?? $raw;
    if ($field === 'vehicle_type_id') return $lookups['vehicle_types'][$raw] ?? $raw;
    if ($field === 'device_model_id') return $lookups['device_types'][$raw] ?? $raw;
    if ($field === 'lead_closure_id') return $lookups['lead_closures'][$raw] ?? $raw;
    if ($field === 'lead_closure_by_user_id') return $lookups['users'][$raw] ?? $raw;
    if ($field === 'lead_closure_by_technician_id') return $lookups['technicians'][$raw] ?? $raw;
    if (in_array($field, ['is_relay', 'is_mines'], true)) {
        return in_array($raw, ['1', 'true', 'yes'], true) ? 'Yes' : 'No';
    }
    if ($field === 'customer_id') return $lookups['customers'][$raw] ?? $raw;
    if ($field === 'device_id') return $lookups['devices'][$raw] ?? $raw;
    if ($field === 'sim_id') return $lookups['sims'][$raw] ?? $raw;
    if (in_array($field, ['assigned_to_user_id', 'created_by_user_id', 'closed_by_user_id'], true)) return $lookups['users'][$raw] ?? $raw;
    if (in_array($field, ['owner_id', 'installation_person_id'], true)) {
        if (strtolower((string) $ownerType) === 'technician') return $lookups['technicians'][$raw] ?? $raw;
        if (strtolower((string) $ownerType) === 'dealer') return $lookups['dealers'][$raw] ?? $raw;
        return $lookups['dealers'][$raw] ?? $lookups['technicians'][$raw] ?? $raw;
    }
    if ($field === 'permissions') {
        $permissions = is_array($parsed) ? $parsed : [$raw];
        return json_encode(array_map(static fn($permission) => $lookups['permissions'][$permission] ?? $permission, $permissions), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return $raw;
}

function historyDisplaySnapshot(array $snapshot, array $lookups): array
{
    if (array_is_list($snapshot)) {
        return array_map(static fn($item) => is_array($item) ? historyDisplaySnapshot($item, $lookups) : $item, $snapshot);
    }
    $ownerType = $snapshot['owner_type'] ?? $snapshot['installation_person_type'] ?? null;
    $display = [];
    $vehicleNo = isset($snapshot['vehicle_no']) ? (string) $snapshot['vehicle_no'] : '';
    if ($vehicleNo !== '') {
        if (!empty($snapshot['is_relay'])) {
            $vehicleNo .= '-R';
        }
        if (!empty($snapshot['is_mines'])) {
            $vehicleNo .= '-M';
        }
    }
    foreach ($snapshot as $field => $value) {
        if ($field === 'id') continue;
        if (is_array($value)) {
            $display[$field] = historyDisplaySnapshot($value, $lookups);
            continue;
        }
        if (str_ends_with($field, '_id')) {
            $displayField = [
                'owner_id' => 'owner',
                'role_id' => 'role',
                'platform_id' => 'platform',
                'vehicle_type_id' => 'vehicle_type',
                'device_model_id' => 'device_model',
                'lead_closure_id' => 'lead_closure',
                'lead_closure_by_user_id' => 'lead_closure_by_user',
                'lead_closure_by_technician_id' => 'lead_closure_by_technician',
                'customer_id' => 'customer',
                'device_id' => 'device',
                'sim_id' => 'sim',
                'assigned_to_user_id' => 'assigned_to',
                'created_by_user_id' => 'created_by',
                'closed_by_user_id' => 'closed_by',
                'installation_person_id' => 'installation_person'
            ][$field] ?? null;
            if ($displayField === null) continue;
            $display[$displayField] = historyDisplayValue($value, $field, $lookups, $ownerType);
            continue;
        }
        $display[$field] = $field === 'vehicle_no'
            ? $vehicleNo
            : historyDisplayValue($value, $field, $lookups, $ownerType);
    }
    return $display;
}

$lookups = [
    'roles' => historyLookup($conn, 'roles', 'id', 'role_name'),
    'platforms' => historyLookup($conn, 'platforms', 'id', 'platform_name'),
    'vehicle_types' => historyLookup($conn, 'vehicle_types', 'id', 'vehicle_type'),
    'device_types' => historyLookup($conn, 'device_types', 'id', 'device_type'),
    'lead_closures' => historyLookup($conn, 'lead_closures', 'id', 'lead_closure_name'),
    'dealers' => historyLookup($conn, 'dealers', 'id', 'dealer_name'),
    'technicians' => historyLookup($conn, 'technicians', 'id', 'technician_name'),
    'customers' => historyLookup($conn, 'customers', 'id', 'username'),
    'devices' => historyLookup($conn, 'devices', 'id', 'imei_no'),
    'sims' => historyLookup($conn, 'sims', 'id', 'sim_no'),
    'users' => historyLookup($conn, 'users', 'id', "COALESCE(employee_name, username)"),
    'permissions' => historyLookup($conn, 'permissions', 'permission_key', 'permission_name')
];

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$where = [];
$params = [];
$types = '';

$search = trim((string) ($_GET['search'] ?? ''));
if ($search !== '') {
    $where[] = '(h.module LIKE ? OR h.action LIKE ? OR h.field_changed LIKE ? OR h.old_value LIKE ? OR h.new_value LIKE ? OR h.changed_by_name LIKE ? OR u.username LIKE ?)';
    $like = "%{$search}%";
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
    $types .= 'sssssss';
}
foreach (['module', 'action'] as $filter) {
    if (trim((string) ($_GET[$filter] ?? '')) !== '') {
        $value = trim((string) $_GET[$filter]);
        if ($filter === 'module') {
            $moduleAliases = [
                'Renewals' => ['Renewal'],
                'Renewal Follow-ups' => ['Renewal Follow-up'],
                'Renewal Statuses' => ['Renewal Follow-up Status'],
                'Customer Details' => ['Customer', 'Customer Vehicle Details', 'Customer Installation', 'Customer Payment', 'Customer Cash Collection'],
                'Stock Management' => ['Stock Allocation', 'Stock Allocation Payment'],
                'Dealer' => ['Dealer'],
                'Technician' => ['Technician'],
                'User' => ['User'],
                'Users' => ['User'],
                'Roles' => ['Role', 'Role Permissions'],
                'Settings' => ['Platform', 'Payment Mode', 'Device Type', 'Device Alert', 'Vehicle Type', 'SIM Type', 'SIM Validity', 'Sale Amount', 'Lead Closure', 'Attendance Settings'],
                'Payment Modes' => ['Payment Mode'],
                'Platform' => ['Platform'],
                'Device Types' => ['Device Type'],
                'Vehicle Types' => ['Vehicle Type'],
                'SIM Validities' => ['SIM Validity'],
                'Lead Closures' => ['Lead Closure'],
                'Sale Amounts' => ['Sale Amount'],
                'Support' => ['Support Ticket', 'Support Question'],
                'CRM' => ['CRM Lead', 'CRM Lead Follow-up', 'CRM Lead Workflow', 'CRM Lead Closure', 'CRM Lead Status', 'CRM Lead Stage', 'CRM Pipeline', 'CRM Campaign', 'CRM Installation'],
                'History' => ['History'],
                'Attendance' => ['Attendance Settings']
            ];
            $matchedModules = $moduleAliases[$value] ?? [$value];
            $placeholders = implode(', ', array_fill(0, count($matchedModules), '?'));
            $where[] = "h.module IN ({$placeholders})";
            foreach ($matchedModules as $matchedModule) {
                $params[] = $matchedModule;
                $types .= 's';
            }
        } else {
            $where[] = "h.{$filter} = ?";
            $params[] = $value;
            $types .= 's';
        }
    }
}
if (!empty($_GET['date_from'])) {
    $where[] = 'DATE(h.changed_at) >= ?'; $params[] = $_GET['date_from']; $types .= 's';
}
if (!empty($_GET['date_to'])) {
    $where[] = 'DATE(h.changed_at) <= ?'; $params[] = $_GET['date_to']; $types .= 's';
}
if (!empty($_GET['changed_by'])) {
    $where[] = 'h.changed_by_user_id = ?'; $params[] = (int) $_GET['changed_by']; $types .= 'i';
}
if (!$canViewAllLeads) {
    $where[] = "(
        h.module <> 'CRM Lead Workflow'
        OR EXISTS (
            SELECT 1
            FROM crm_leads workflow_lead
            WHERE workflow_lead.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(h.new_value, '$.lead_id')) AS UNSIGNED)
              AND workflow_lead.assigned_user_id = ?{$activeLeadCondition}
        )
    )";
    $params[] = $userId;
    $types .= 'i';
}

$condition = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$from = ' FROM history h
          LEFT JOIN users u ON u.id = h.changed_by_user_id
          LEFT JOIN users represented_user ON represented_user.id = h.represented_by_user_id
          LEFT JOIN customers c ON c.id = CASE h.module
              WHEN \'Customer Vehicle Details\' THEN (SELECT cv.customer_id FROM customer_vehicle_details cv WHERE cv.id = h.customer_id LIMIT 1)
              WHEN \'Customer Installation\' THEN (SELECT ci.customer_id FROM customer_installations ci WHERE ci.id = h.customer_id LIMIT 1)
              WHEN \'Customer Payment\' THEN (SELECT cp.customer_id FROM customer_payments cp WHERE cp.id = h.customer_id LIMIT 1)
              WHEN \'Customer Cash Collection\' THEN (SELECT cc.customer_id FROM customer_cash_collections cc WHERE cc.id = h.customer_id LIMIT 1)
              WHEN \'Support Ticket\' THEN (SELECT st.customer_id FROM support_tickets st WHERE st.id = h.customer_id LIMIT 1)
              ELSE h.customer_id
          END';

/*
 * Paginate history GROUPS in SQL instead of loading all 70k+ history rows
 * into PHP memory. A group is identified using the same fields as the UI:
 * changed_at, module, action, customer_id, and changed_by_user_id.
 */
$groupBaseSql = 'SELECT h.changed_at, h.module, h.action, h.customer_id, h.changed_by_user_id, h.represented_by_user_id'
    . $from . $condition
    . ' GROUP BY h.changed_at, h.module, h.action, h.customer_id, h.changed_by_user_id, h.represented_by_user_id';

$countSql = 'SELECT COUNT(*) AS total FROM (' . $groupBaseSql . ') AS history_groups';
$countStmt = $conn->prepare($countSql);
if (!$countStmt) {
    error_log('History API count query prepare failed: ' . $conn->error);
    sendResponse(false, 'Unable to load history.', [], [], 500);
}
if ($types !== '') $countStmt->bind_param($types, ...$params);
$countStmt->execute();
$countResult = $countStmt->get_result();
$total = (int) (($countResult->fetch_assoc()['total'] ?? 0));
$countStmt->close();

$totalPages = max(1, (int) ceil($total / $pageSize));
$page = min($page, $totalPages);
$offset = ($page - 1) * $pageSize;
$pageGroupsSql = 'SELECT h.changed_at, h.module, h.action, h.customer_id, h.changed_by_user_id, h.represented_by_user_id, MAX(h.id) AS latest_id'
    . $from . $condition
    . ' GROUP BY h.changed_at, h.module, h.action, h.customer_id, h.changed_by_user_id, h.represented_by_user_id'
    . ' ORDER BY h.changed_at DESC, latest_id DESC LIMIT ? OFFSET ?';
$pageGroupsStmt = $conn->prepare($pageGroupsSql);
if (!$pageGroupsStmt) {
    error_log('History API page query prepare failed: ' . $conn->error);
    sendResponse(false, 'Unable to load history.', [], [], 500);
}
$pageParams = $params;
$pageParams[] = $pageSize;
$pageParams[] = $offset;
$pageTypes = $types . 'ii';
$pageGroupsStmt->bind_param($pageTypes, ...$pageParams);
$pageGroupsStmt->execute();
$pageGroupsResult = $pageGroupsStmt->get_result();
$selectedGroups = [];
while ($groupRow = $pageGroupsResult->fetch_assoc()) {
    $selectedGroups[] = $groupRow;
}
$pageGroupsStmt->close();

$groups = [];
if ($selectedGroups) {
    // Fetch every field-change row belonging to only the selected page groups.
    $groupConditions = [];
    $groupParams = [];
    $groupTypes = '';
    foreach ($selectedGroups as $selectedGroup) {
        $groupConditions[] = '(h.changed_at = ? AND h.module = ? AND h.action = ? AND h.customer_id <=> ? AND h.changed_by_user_id <=> ? AND h.represented_by_user_id <=> ?)';
        $groupParams[] = $selectedGroup['changed_at'];
        $groupParams[] = $selectedGroup['module'];
        $groupParams[] = $selectedGroup['action'];
        $groupParams[] = $selectedGroup['customer_id'];
        $groupParams[] = $selectedGroup['changed_by_user_id'];
        $groupParams[] = $selectedGroup['represented_by_user_id'];
        $groupTypes .= 'ssssss';
    }
    if (!$canViewAllLeads) {
        $groupParams[] = $userId;
        $groupTypes .= 'i';
    }

    $recordsSql = 'SELECT h.id, h.customer_id, h.module, h.action, h.field_changed, h.old_value, h.new_value, h.changed_by_user_id, h.represented_by_user_id, h.changed_by_name, u.username AS changed_by_username, COALESCE(NULLIF(represented_user.employee_name, \'\'), represented_user.username) AS represented_by_username, c.username AS customer_name, h.changed_at'
        . $from . ' WHERE (' . implode(' OR ', $groupConditions) . ')'
        . (!$canViewAllLeads
            ? " AND (
                h.module <> 'CRM Lead Workflow'
                OR EXISTS (
                    SELECT 1
                    FROM crm_leads workflow_lead
                    WHERE workflow_lead.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(h.new_value, '$.lead_id')) AS UNSIGNED)
                      AND workflow_lead.assigned_user_id = ?{$activeLeadCondition}
                )
            )"
            : '')
        . ' ORDER BY h.changed_at DESC, h.id DESC';
    $stmt = $conn->prepare($recordsSql);
    if (!$stmt) {
        error_log('History API records query prepare failed: ' . $conn->error);
        sendResponse(false, 'Unable to load history.', [], [], 500);
    }
    $stmt->bind_param($groupTypes, ...$groupParams);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $key = implode('|', [
            $row['changed_at'],
            $row['module'],
            $row['action'],
            $row['customer_id'] ?? '',
            $row['changed_by_user_id'] ?? '',
            $row['represented_by_user_id'] ?? ''
        ]);
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'id' => $row['id'],
                'customer_id' => $row['customer_id'],
                'customer_name' => $row['customer_name'] ?? '',
                'module' => $row['module'],
                'action' => $row['action'],
                'changed_by_user_id' => $row['changed_by_user_id'],
                'represented_by_user_id' => $row['represented_by_user_id'],
                'represented_by_username' => $row['represented_by_username'],
                'changed_by_name' => $row['changed_by_name'],
                'changed_by_username' => $row['changed_by_username'],
                'changed_at' => $row['changed_at'],
                'records' => []
            ];
        }
        if (!empty($row['customer_name'])) {
            $groups[$key]['customer_name'] = $row['customer_name'];
        }
        $ownerType = null;
        if ($row['field_changed'] === 'owner_id' || $row['field_changed'] === 'installation_person_id') {
            $ownerType = $row['field_changed'] === 'owner_id' ? null : 'dealer';
        }
        $row['old_display_value'] = historyDisplayValue($row['old_value'], $row['field_changed'], $lookups, $ownerType);
        $row['new_display_value'] = historyDisplayValue($row['new_value'], $row['field_changed'], $lookups, $ownerType);
        if ($row['field_changed'] === 'record_snapshot') {
            $oldSnapshot = json_decode((string) $row['old_value'], true);
            $newSnapshot = json_decode((string) $row['new_value'], true);
            $row['old_display_snapshot'] = is_array($oldSnapshot) ? historyDisplaySnapshot($oldSnapshot, $lookups) : null;
            $row['new_display_snapshot'] = is_array($newSnapshot) ? historyDisplaySnapshot($newSnapshot, $lookups) : null;
        }
        $groups[$key]['records'][] = $row;
    }
    $stmt->close();
}

$ownerTypeGroups = [];
foreach ($groups as $groupKey => $group) {
    $ownerType = null;
    foreach ($group['records'] as $record) {
        if ($record['field_changed'] === 'owner_type' || $record['field_changed'] === 'installation_person_type') {
            $ownerType = $record['new_value'] ?: $record['old_value'];
            break;
        }
        $snapshot = json_decode((string) $record['old_value'], true);
        if (is_array($snapshot) && !empty($snapshot['owner_type'])) {
            $ownerType = $snapshot['owner_type'];
            break;
        }
    }
    foreach ($group['records'] as &$record) {
        if (in_array($record['field_changed'], ['owner_id', 'installation_person_id'], true)) {
            $record['old_display_value'] = historyDisplayValue($record['old_value'], $record['field_changed'], $lookups, $ownerType);
            $record['new_display_value'] = historyDisplayValue($record['new_value'], $record['field_changed'], $lookups, $ownerType);
        }
    }
    unset($record);
    $groups[$groupKey] = $group;
}
$history = array_values($groups);

$modules = [];
$moduleResult = $conn->query('SELECT DISTINCT module FROM history ORDER BY module');
while ($moduleResult && ($row = $moduleResult->fetch_assoc())) $modules[] = $row['module'];
$softwareModules = [
    'Dashboard',
    'Device Maintenance',
    'SIM Maintenance',
    'Inward Reports',
    'Dealer',
    'Dealer SIM Activation',
    'Technician',
    'Outward Reports',
    'Installation Persons',
    'Stock Management',
    'Stock Transfer',
    'Device Alert',
    'Courier',
    'Customer Details',
    'Customer Vehicle Details',
    'Customer Installation',
    'Customer Payment',
    'Customer Cash Collection',
    'Customer Reports',
    'Renewals',
    'Renewal',
    'Renewal Follow-ups',
    'Renewal Follow-up',
    'Renewal Follow-up Status',
    'Renewal Statuses',
    'SIM Lifecycle',
    'Verification',
    'Renewal Verification',
    'My Verification Requests',
    'CRM',
    'CRM Lead',
    'CRM Lead Follow-up',
    'CRM Lead Workflow',
    'CRM Lead Closure',
    'CRM Lead Status',
    'CRM Lead Stage',
    'CRM Pipeline',
    'CRM Campaign',
    'Support',
    'Support Ticket',
    'Support Question',
    'Attendance',
    'Employee Working Reports',
    'History',
    'Settings',
    'Users',
    'Roles',
    'Role Permissions',
    'Payment Modes',
    'Platform',
    'Device Types',
    'Vehicle Types',
    'SIM Validities',
    'Lead Closures',
    'Sale Amounts',
    'Transaction ID Lookup',
    'Attendance Settings'
];
$moduleSet = [];
foreach (array_merge($softwareModules, $modules) as $module) {
    $module = trim((string) $module);
    if ($module === '') continue;
    $moduleSet[$module] = true;
}
ksort($moduleSet, SORT_NATURAL | SORT_FLAG_CASE);
$modules = array_keys($moduleSet);
$users = [];
$userResult = $conn->query("SELECT id, username FROM users WHERE status = 'active' ORDER BY username ASC");
while ($userResult && ($row = $userResult->fetch_assoc())) $users[] = ['id' => (int) $row['id'], 'username' => $row['username']];
$conn->close();

sendResponse(true, 'History fetched successfully.', [
    'history' => $history,
    'pagination' => [
        'page' => $page,
        'page_size' => $pageSize,
        'total' => $total,
        'total_pages' => $totalPages
    ],
    'modules' => $modules,
    'users' => $users
]);
?>