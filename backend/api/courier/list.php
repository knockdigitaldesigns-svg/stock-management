<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, "Method not allowed", [], [], 405);
}

$currentUser = authenticate();
ensurePermissionDefinitions([
    'courier.view', 'courier.add', 'courier.edit', 'courier.delete', 'courier.approve'
]);

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, "Database connection failed", [], [], 500);
}

require_once __DIR__ . '/setup_table.php';

$userId = (int)($currentUser['user_id'] ?? 0);
$currentUserDetails = getCurrentUserDetails($userId);
$currentRole = preg_replace('/[^a-z0-9]/i', '', strtolower((string) (
    $currentUserDetails['role_name']
    ?? $currentUserDetails['role']
    ?? $currentUser['role_name']
    ?? $currentUser['role']
    ?? ''
)));
$isEmployeeRequest = in_array($currentRole, ['employee', 'tl'], true);

if (!userHasPermission($userId, 'courier.view')) {
    sendResponse(false, "Unauthorized access", [], [], 403);
}

$canApprove = userHasPermission($userId, 'courier.approve');
$where = [];
$params = [];
$types = '';
if ($isEmployeeRequest) {
    $where[] = 'cr.requested_by_user_id = ?';
    $params[] = $userId;
    $types .= 'i';
}

if (($requestId = filter_input(INPUT_GET, 'request_id', FILTER_VALIDATE_INT)) !== false && $requestId) {
    $where[] = 'cr.id = ?';
    $params[] = $requestId;
    $types .= 'i';
}

// Search filter
if (($search = trim((string)($_GET['search'] ?? ''))) !== '') {
    $where[] = '(
        dl.dealer_name LIKE ? OR 
        tech.technician_name LIKE ? OR 
        d.imei_no LIKE ? OR 
        s.sim_no LIKE ? OR 
        cr.tracking_id LIKE ? OR 
        cr.courier_send_via LIKE ? OR 
        cr.software LIKE ? OR 
        cr.requested_by_name LIKE ? OR
        dt.device_type LIKE ? OR
        cr.sim_type LIKE ? OR
        c.username LIKE ? OR
        cr.delivery_recipient_name LIKE ? OR
        CASE WHEN JSON_VALID(cr.new_customer_data)
            THEN JSON_UNQUOTE(JSON_EXTRACT(cr.new_customer_data, \'$.step1.username\'))
            ELSE NULL
        END LIKE ?
    )';
    $like = "%$search%";
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    $types .= 'sssssssssssss';
}

// Approval status filter (Pending Approval, Approved, Rejected)
$approvalStatus = trim((string)($_GET['approval_status'] ?? ''));
if ($approvalStatus === 'Pending Approval') {
    if (!$canApprove) {
        sendResponse(false, "Unauthorized: You do not have permission to access pending courier approvals.", [], [], 403);
    }
    $where[] = 'cr.approval_status = ?';
    $params[] = $approvalStatus;
    $types .= 's';
} else if ($approvalStatus !== '') {
    $where[] = 'cr.approval_status = ?';
    $params[] = $approvalStatus;
    $types .= 's';
} else if (!$canApprove) {
    $where[] = "cr.approval_status != 'Pending Approval'";
}

// Courier status filter (Reached, Not Reached)
if (($courierStatus = trim((string)($_GET['courier_status'] ?? ''))) !== '') {
    $where[] = 'cr.courier_status = ?';
    $params[] = $courierStatus;
    $types .= 's';
}

// Courier To Person filter (Dealer, Technician, Customer)
if (($courierTo = trim((string)($_GET['courier_to_person'] ?? ''))) !== '') {
    $where[] = 'cr.courier_to_person = ?';
    $params[] = $courierTo;
    $types .= 's';
}

if (($assetType = strtolower(trim((string) ($_GET['asset_type'] ?? '')))) !== '') {
    if (!in_array($assetType, ['device', 'sim', 'both'], true)) {
        $conn->close();
        sendResponse(false, 'Select a valid asset type filter.', [], [], 400);
    }
    $where[] = 'cr.asset_type = ?';
    $params[] = $assetType;
    $types .= 's';
}

if (filter_var($_GET['activate_later'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    $where[] = "cr.courier_to_person = 'Customer'
        AND cr.is_new_customer = 1
        AND cr.courier_status = 'Reached'
        AND JSON_UNQUOTE(JSON_EXTRACT(cr.new_customer_data, '$.activate_later')) = 'true'
        AND JSON_EXTRACT(cr.new_customer_data, '$._verification.submission_id') IS NULL";
}

// Dealer filter
if (($dealerId = filter_input(INPUT_GET, 'dealer_id', FILTER_VALIDATE_INT)) !== false && $dealerId) {
    $where[] = 'cr.dealer_id = ?';
    $params[] = $dealerId;
    $types .= 'i';
}

// Technician filter
if (($technicianId = filter_input(INPUT_GET, 'technician_id', FILTER_VALIDATE_INT)) !== false && $technicianId) {
    $where[] = 'cr.technician_id = ?';
    $params[] = $technicianId;
    $types .= 'i';
}

// Date filters
if (!empty($_GET['date_from'])) {
    $where[] = 'cr.courier_date >= ?';
    $params[] = $_GET['date_from'];
    $types .= 's';
}
if (!empty($_GET['date_to'])) {
    $where[] = 'cr.courier_date <= ?';
    $params[] = $_GET['date_to'];
    $types .= 's';
}

$sql = "
    SELECT 
        cr.id,
        cr.request_code,
        cr.courier_to_person,
        cr.dealer_id,
        cr.technician_id,
        cr.customer_id,
        cr.is_new_customer,
        cr.new_customer_data,
        (
            SELECT ci.installation_date
            FROM customer_installations ci
            WHERE ci.vehicle_id = CAST(JSON_UNQUOTE(JSON_EXTRACT(cr.new_customer_data, '$.step2.vehicle_record_id')) AS UNSIGNED)
              AND ci.customer_id = cr.customer_id
            ORDER BY ci.created_at DESC, ci.id DESC
            LIMIT 1
        ) AS replacement_installation_date,
        dl.dealer_name,
        dl.installation_status AS dealer_status,
        tech.technician_name,
        c.username AS customer_name,
        c.status AS customer_status,
        CASE 
            WHEN cr.is_new_customer = 1 THEN COALESCE(
                NULLIF(c.username, ''),
                NULLIF(JSON_UNQUOTE(JSON_EXTRACT(cr.new_customer_data, '$.step1.username')), ''),
                'New Customer'
            )
            WHEN cr.courier_to_person = 'Technician' THEN tech.technician_name 
            WHEN cr.courier_to_person = 'Customer' THEN c.username
            ELSE dl.dealer_name 
        END AS recipient_name,
        CASE 
            WHEN cr.is_new_customer = 1 THEN 'New Customer'
            WHEN cr.courier_to_person = 'Technician' THEN 'Technician' 
            WHEN cr.courier_to_person = 'Customer' THEN c.status
            ELSE dl.installation_status 
        END AS recipient_status,
        cr.asset_type,
        cr.device_model_id,
        dt.device_type AS device_model,
        cr.device_id,
        d.imei_no,
        cr.sim_type,
        cr.sim_id,
        s.sim_no,
        cr.software,
        cr.request_date,
        cr.notes,
        cr.delivery_recipient_name,
        cr.delivery_mobile_no,
        cr.delivery_address_line1,
        cr.delivery_address_line2,
        cr.delivery_city,
        cr.delivery_district,
        cr.delivery_state,
        cr.delivery_pincode,
        cr.delivery_notes,
        cr.payment_amount,
        cr.payment_status,
        cr.payment_method,
        cr.payment_transaction_id,
        cr.payment_date,
        cr.payment_notes,
        cr.courier_date,
        cr.tracking_id,
        cr.courier_send_via,
        cr.device_count,
        cr.sim_count,
        device_assignment.vehicle_index AS device_vehicle_index,
        sim_assignment.vehicle_index AS sim_vehicle_index,
        cr.courier_status,
        cr.courier_reason,
        cr.recipient_verification_status,
        cr.recipient_verified_at,
        cr.approval_status,
        cr.requested_by_user_id,
        COALESCE(cr.requested_by_name, u.employee_name, u.username, 'Admin') AS requested_by_name,
        cr.created_at,
        cr.updated_at
    FROM courier_requests cr
    LEFT JOIN dealers dl ON dl.id = cr.dealer_id
    LEFT JOIN technicians tech ON tech.id = cr.technician_id
    LEFT JOIN customers c ON c.id = cr.customer_id
    LEFT JOIN device_types dt ON dt.id = cr.device_model_id
    LEFT JOIN devices d ON d.id = cr.device_id
    LEFT JOIN sims s ON s.id = cr.sim_id
    LEFT JOIN courier_request_asset_assignments device_assignment
        ON device_assignment.request_id = cr.id AND device_assignment.asset_type = 'device'
    LEFT JOIN courier_request_asset_assignments sim_assignment
        ON sim_assignment.request_id = cr.id AND sim_assignment.asset_type = 'sim'
    LEFT JOIN users u ON u.id = cr.requested_by_user_id
";

if (!empty($where)) {
    $whereSql = ' WHERE ' . implode(' AND ', $where);
    $sql .= $whereSql;
} else {
    $whereSql = '';
}

$sql .= ' ORDER BY cr.created_at DESC, cr.id DESC';
$paginated = true;
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$pagination = null;
$pendingCount = 0;

if ($paginated) {
    $countSql = "
        SELECT COUNT(*) AS total
        FROM courier_requests cr
        LEFT JOIN dealers dl ON dl.id = cr.dealer_id
        LEFT JOIN technicians tech ON tech.id = cr.technician_id
        LEFT JOIN customers c ON c.id = cr.customer_id
        LEFT JOIN device_types dt ON dt.id = cr.device_model_id
        LEFT JOIN devices d ON d.id = cr.device_id
        LEFT JOIN sims s ON s.id = cr.sim_id
        LEFT JOIN courier_request_asset_assignments device_assignment
            ON device_assignment.request_id = cr.id AND device_assignment.asset_type = 'device'
        LEFT JOIN courier_request_asset_assignments sim_assignment
            ON sim_assignment.request_id = cr.id AND sim_assignment.asset_type = 'sim'
        LEFT JOIN users u ON u.id = cr.requested_by_user_id
        $whereSql
    ";
    $countStmt = $conn->prepare($countSql);
    if (!$countStmt) {
        $conn->close();
        sendResponse(false, 'Failed to prepare courier count query: ' . $conn->error, [], [], 500);
    }
    if ($params) $countStmt->bind_param($types, ...$params);
    if (!$countStmt->execute()) {
        $countStmt->close();
        $conn->close();
        sendResponse(false, 'Failed to count courier requests.', [], [], 500);
    }
    $pagination = [
        'total' => (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0),
        'page' => $page,
        'page_size' => $pageSize
    ];
    $pagination['total_pages'] = max(1, (int) ceil($pagination['total'] / $pageSize));
    $countStmt->close();

    if ($canApprove) {
        $pendingResult = $conn->query("SELECT COUNT(*) AS total FROM courier_requests WHERE approval_status = 'Pending Approval'");
        if (!$pendingResult) {
            $conn->close();
            sendResponse(false, 'Failed to count pending courier approvals.', [], [], 500);
        }
        $pendingCount = (int) ($pendingResult->fetch_assoc()['total'] ?? 0);
    }

    $sql .= ' LIMIT ? OFFSET ?';
    $params[] = $pageSize;
    $params[] = ($page - 1) * $pageSize;
    $types .= 'ii';
}

$stmt = $conn->prepare($sql);
if (!$stmt) {
    $conn->close();
    sendResponse(false, 'Failed to prepare courier request query: ' . $conn->error, [], [], 500);
}

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

if (!$stmt->execute()) {
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Failed to fetch courier requests.', [], [], 500);
}
$result = $stmt->get_result();

$requests = [];
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $row['request_code'] = 'CR-' . str_pad((string)$row['id'], 4, '0', STR_PAD_LEFT);
        $workflowData = json_decode((string) ($row['new_customer_data'] ?? ''), true);
        $row['requires_customer_verification'] = !empty($workflowData['_verification']['submission_id']);
        $row['activate_later'] = !empty($workflowData['activate_later'])
            && ($row['courier_status'] ?? '') === 'Reached'
            && !$row['requires_customer_verification'];
        $requests[] = $row;
    }
}

$stmt->close();
$conn->close();

sendResponse(true, "Courier requests fetched successfully", [
    "requests" => $requests,
    "can_approve" => $canApprove,
    ...($paginated ? ['pagination' => $pagination, 'pending_count' => $pendingCount] : [])
]);
?>
