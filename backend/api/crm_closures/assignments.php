<?php

require_once __DIR__ . '/common.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requireAnyPermission(['crm_installations.assign', 'crm_installations.manage']);
crmClosureRequireAdminRole((int) ($currentUser['user_id'] ?? 0));
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireInstallationAssignmentSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$search = trim((string) ($_GET['search'] ?? ''));
$searchLike = '%' . $search . '%';
$searchCondition = " AND (? = '' OR CONCAT_WS(
        ' ',
        cf.username,
        cf.customer_number,
        l.lead_name,
        l.mobile_no,
        cf.vehicle_number,
        cf.location,
        cf.device_type
    ) LIKE ?)";
$countStmt = $conn->prepare(
    "SELECT COUNT(*) AS total
     FROM crm_lead_closure_forms cf
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     WHERE cf.submission_status IN ('Approved', 'Installation In Progress')
       AND (cf.submission_status = 'Installation In Progress' OR cf.customer_id IS NULL)
       AND cf.installation_person_user_id IS NOT NULL
       $searchCondition"
);
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to count installation assignments: ' . $error, [], [], 500);
}
if (!$countStmt->bind_param('ss', $search, $searchLike) || !$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count installation assignments: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();
$offset = ($page - 1) * $pageSize;
$stmt = $conn->prepare(
    "SELECT cf.id AS closure_id, cf.lead_id, cf.customer_id, cf.customer_number, cf.username,
            cf.vehicle_type, cf.vehicle_number, cf.commitment_date, cf.location,
            cf.pincode, cf.device_type, cf.device_count, cf.amount, cf.amount_status, cf.amount_paid,
            cf.installation_person_type, cf.installation_person_id,
            cf.installation_person_user_id, cf.installation_assigned_at,
            cf.installation_priority, cf.installation_due_at,
            cf.installation_assignment_notes,
            l.lead_name, l.mobile_no AS lead_mobile,
            cf.username AS customer_name, l.mobile_no AS primary_mobile_no,
            cf.submission_status AS installation_status
     FROM crm_lead_closure_forms cf
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     WHERE cf.submission_status IN ('Approved', 'Installation In Progress')
       AND (cf.submission_status = 'Installation In Progress' OR cf.customer_id IS NULL)
       AND cf.installation_person_user_id IS NOT NULL
       $searchCondition
     ORDER BY cf.installation_assigned_at DESC, cf.id DESC
     LIMIT ? OFFSET ?"
);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare installation assignments: ' . $error, [], [], 500);
}
if (!$stmt->bind_param('ssii', $search, $searchLike, $pageSize, $offset) || !$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load assigned installations: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$assignments = [];
while ($row = $result->fetch_assoc()) {
    $row['device_assignments'] = [];
    $assignments[] = $row;
}
$stmt->close();
$closureIds = array_values(array_filter(array_map(
    static fn (array $assignment): int => (int) $assignment['closure_id'],
    $assignments
)));
if ($closureIds) {
    $closureIdList = implode(',', $closureIds);
    $deviceResult = $conn->query(
        "SELECT item.closure_id, item.device_sequence, item.vehicle_number,
                vt.vehicle_type, item.validity_months, dt.device_type, item.sale_amount
         FROM crm_closure_installation_devices item
         LEFT JOIN vehicle_types vt ON vt.id = item.vehicle_type_id
         LEFT JOIN device_types dt ON dt.id = item.device_model_id
         WHERE item.closure_id IN ({$closureIdList})
         ORDER BY item.closure_id ASC, item.device_sequence ASC"
    );
    if (!$deviceResult) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to load assigned vehicle device details: ' . $error, [], [], 500);
    }
    $devicesByClosure = [];
    while ($device = $deviceResult->fetch_assoc()) {
        $devicesByClosure[(int) $device['closure_id']][] = [
            'device_sequence' => (int) $device['device_sequence'],
            'vehicle_number' => $device['vehicle_number'] ?? '',
            'vehicle_type' => $device['vehicle_type'] ?? '',
            'validity_months' => $device['validity_months'] !== null ? (int) $device['validity_months'] : null,
            'device_type' => $device['device_type'] ?? '',
            'sale_amount' => $device['sale_amount'] !== null ? (float) $device['sale_amount'] : null
        ];
    }
    $deviceResult->free();
    foreach ($assignments as &$assignment) {
        $assignment['device_assignments'] = $devicesByClosure[(int) $assignment['closure_id']] ?? [];
    }
    unset($assignment);
}
$conn->close();
sendResponse(true, 'Installation assignments loaded successfully.', [
    'assignments' => $assignments,
    'total' => $total,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>
