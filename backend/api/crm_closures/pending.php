<?php

require_once __DIR__ . '/common.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requirePermission('crm_closures.approve');
$userId = (int) ($currentUser['user_id'] ?? 0);
crmClosureRequireAdminRole($userId);
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireInstallationAssignmentSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$locationFilter = trim((string) ($_GET['location'] ?? ''));
$locationSql = $locationFilter === '' ? '' : ' AND cf.location LIKE ?';
$locationLike = '%' . $locationFilter . '%';
$customerSearch = trim((string) ($_GET['search'] ?? ''));
$customerSearchSql = $customerSearch === ''
    ? ''
    : ' AND (cf.username LIKE ? OR cf.customer_number LIKE ? OR l.lead_name LIKE ? OR l.mobile_no LIKE ?)';
$customerSearchLike = '%' . $customerSearch . '%';
$countStmt = $conn->prepare(
    "SELECT COUNT(*) AS total
     FROM crm_lead_closure_forms cf
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     INNER JOIN crm_lead_status_master s ON s.id = l.lead_status_id
     LEFT JOIN crm_campaigns c ON c.id = l.campaign_id
     LEFT JOIN platforms p ON p.id = cf.platform_id
     LEFT JOIN users submitter ON submitter.id = cf.submitted_by_user_id
     LEFT JOIN users assignee ON assignee.id = l.assigned_user_id
     WHERE cf.submission_status = 'Pending Approval'{$locationSql}{$customerSearchSql}"
);
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare closure approval count: ' . $error, [], [], 500);
}
if ($locationFilter !== '' && $customerSearch !== '') {
    $countStmt->bind_param(
        'sssss',
        $locationLike,
        $customerSearchLike,
        $customerSearchLike,
        $customerSearchLike,
        $customerSearchLike
    );
} elseif ($locationFilter !== '') {
    $countStmt->bind_param('s', $locationLike);
} elseif ($customerSearch !== '') {
    $countStmt->bind_param(
        'ssss',
        $customerSearchLike,
        $customerSearchLike,
        $customerSearchLike,
        $customerSearchLike
    );
}
if (!$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count pending closure submissions: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();
$offset = ($page - 1) * $pageSize;
$locationResult = $conn->query(
    "SELECT DISTINCT cf.location
     FROM crm_lead_closure_forms cf
     WHERE cf.submission_status = 'Pending Approval'
       AND TRIM(COALESCE(cf.location, '')) <> ''
     ORDER BY cf.location ASC"
);
if (!$locationResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to load pending customer locations: ' . $error, [], [], 500);
}
$locations = [];
while ($locationRow = $locationResult->fetch_assoc()) {
    $locations[] = $locationRow['location'];
}

$sql =
    "SELECT cf.id, cf.lead_id, cf.platform_id, cf.customer_number, cf.username,
            cf.vehicle_type, cf.vehicle_number, cf.commitment_date,
            cf.location, cf.pincode, cf.device_type, cf.validity_months, cf.device_count,
            cf.amount, cf.amount_status, cf.amount_paid,
            cf.installation_person_type, cf.installation_person_id,
            cf.installation_person_user_id, cf.installation_assigned_at,
            cf.submission_status, cf.submitted_by_user_id, cf.submitted_at,
            l.lead_name, l.mobile_no, l.email, l.location AS lead_location,
            l.pincode AS lead_pincode, l.campaign_id, l.assigned_user_id,
            s.status_name AS lead_status,
            c.campaign_name, p.platform_name,
            COALESCE(NULLIF(submitter.employee_name, ''), submitter.username, 'Unknown user') AS submitted_by,
            COALESCE(NULLIF(assignee.employee_name, ''), assignee.username, 'Unassigned') AS assigned_employee
     FROM crm_lead_closure_forms cf
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     INNER JOIN crm_lead_status_master s ON s.id = l.lead_status_id
     LEFT JOIN crm_campaigns c ON c.id = l.campaign_id
     LEFT JOIN platforms p ON p.id = cf.platform_id
     LEFT JOIN users submitter ON submitter.id = cf.submitted_by_user_id
     LEFT JOIN users assignee ON assignee.id = l.assigned_user_id
     WHERE cf.submission_status = 'Pending Approval'{$locationSql}{$customerSearchSql}
     ORDER BY cf.submitted_at ASC, cf.id ASC
     LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to load approval queue: ' . $error, [], [], 500);
}
$bindOk = $locationFilter !== '' && $customerSearch !== ''
    ? $stmt->bind_param(
        'sssssii',
        $locationLike,
        $customerSearchLike,
        $customerSearchLike,
        $customerSearchLike,
        $customerSearchLike,
        $pageSize,
        $offset
    )
    : ($locationFilter !== ''
        ? $stmt->bind_param('sii', $locationLike, $pageSize, $offset)
        : ($customerSearch !== ''
            ? $stmt->bind_param(
                'ssssii',
                $customerSearchLike,
                $customerSearchLike,
                $customerSearchLike,
                $customerSearchLike,
                $pageSize,
                $offset
            )
            : $stmt->bind_param('ii', $pageSize, $offset)));
if (!$bindOk) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to bind closure approval pagination: ' . $error, [], [], 500);
}
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load approval queue: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$submissions = [];
while ($row = $result->fetch_assoc()) {
    $row['device_assignments'] = [];
    $submissions[] = $row;
}

$stmt->close();
$closureIds = array_values(array_filter(array_map(
    static fn (array $submission): int => (int) $submission['id'],
    $submissions
)));
if ($closureIds) {
    $closureIdList = implode(',', $closureIds);
    $assignmentResult = $conn->query(
        "SELECT item.closure_id, item.device_sequence, item.vehicle_number,
                vt.vehicle_type, item.validity_months, dt.device_type, item.sale_amount
         FROM crm_closure_installation_devices item
         LEFT JOIN vehicle_types vt ON vt.id = item.vehicle_type_id
         LEFT JOIN device_types dt ON dt.id = item.device_model_id
         WHERE item.closure_id IN ({$closureIdList})
         ORDER BY item.closure_id ASC, item.device_sequence ASC"
    );
    if (!$assignmentResult) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to load pending vehicle device assignments: ' . $error, [], [], 500);
    }
    $assignmentsByClosure = [];
    while ($assignment = $assignmentResult->fetch_assoc()) {
        $assignmentsByClosure[(int) $assignment['closure_id']][] = [
            'device_sequence' => (int) $assignment['device_sequence'],
            'vehicle_number' => $assignment['vehicle_number'] ?? '',
            'vehicle_type' => $assignment['vehicle_type'] ?? '',
            'validity_months' => $assignment['validity_months'] !== null ? (int) $assignment['validity_months'] : null,
            'device_type' => $assignment['device_type'] ?? '',
            'sale_amount' => $assignment['sale_amount'] !== null ? (float) $assignment['sale_amount'] : null
        ];
    }
    $assignmentResult->free();
    foreach ($submissions as &$submission) {
        $submission['device_assignments'] = $assignmentsByClosure[(int) $submission['id']] ?? [];
    }
    unset($submission);
}
$conn->close();
sendResponse(true, 'Pending closure submissions loaded successfully.', [
    'submissions' => $submissions,
    'locations' => $locations,
    'total' => $total,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>
