<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$user = authenticate();
requirePermission('renewal_followups.view');
$userId = (int) ($user['user_id'] ?? 0);
if ($userId <= 0) {
    sendResponse(false, 'Invalid authenticated user.', [], [], 401);
}

$search = trim((string) ($_GET['search'] ?? ''));
$statusId = trim((string) ($_GET['status_id'] ?? ''));
$view = trim((string) ($_GET['view'] ?? 'Today'));
$views = ['Today', 'Upcoming', 'Overdue', 'Completed'];
if (!in_array($view, $views, true)) {
    sendResponse(false, 'Select a valid renewal follow-up view.', [], [], 400);
}
if ($statusId !== '' && (!ctype_digit($statusId) || (int) $statusId <= 0)) {
    sendResponse(false, 'Select a valid renewal follow-up status.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
ensureRenewalTables($conn);
$assigneeId = renewalEmployeeAssigneeIdForUser($conn, $userId);
$scopeWhere = [];
$params = [];
$types = '';
if ($assigneeId !== null) {
    $scopeWhere[] = 'cr.assigned_user_id = ?';
    $params[] = $assigneeId;
    $types .= 'i';
}
if ($statusId !== '') {
    $scopeWhere[] = 'latest.renewal_status_id = ?';
    $params[] = (int) $statusId;
    $types .= 'i';
}
if ($search !== '') {
    $scopeWhere[] = '(c.username LIKE ? OR c.primary_mobile_no LIKE ? OR cv.vehicle_no LIKE ? OR cv.imei_no LIKE ? OR cv.sim_no_1 LIKE ? OR cv.sim_no_2 LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
    $types .= 'ssssss';
}
$scopeSql = count($scopeWhere) > 0
    ? ' WHERE ' . implode(' AND ', $scopeWhere)
    : '';
$joins = "
    FROM customer_renewals cr
    INNER JOIN customers c ON c.id = cr.customer_id
    INNER JOIN customer_vehicle_details cv ON cv.id = cr.vehicle_id AND cv.customer_id = c.id
    LEFT JOIN users assigned_user ON assigned_user.id = cr.assigned_user_id
    LEFT JOIN customer_renewal_followups latest ON latest.id = (
        SELECT history.id
        FROM customer_renewal_followups history
        WHERE history.renewal_id = cr.id
          AND history.id > cr.followup_assignment_after_id
        ORDER BY history.id DESC
        LIMIT 1
    )
    LEFT JOIN renewal_followup_statuses followup_status ON followup_status.id = latest.renewal_status_id
    LEFT JOIN users followup_user ON followup_user.id = latest.recorded_by_user_id
";

$viewConditions = [
    'Today' => "(latest.id IS NULL OR (
        COALESCE(followup_status.status_type, '') <> 'Resolved'
        AND (latest.next_followup_date IS NULL OR latest.next_followup_date = CURDATE())
    ))",
    'Upcoming' => "latest.next_followup_date > CURDATE()
        AND COALESCE(followup_status.status_type, '') <> 'Resolved'",
    'Overdue' => "latest.next_followup_date < CURDATE()
        AND COALESCE(followup_status.status_type, '') <> 'Resolved'",
    'Completed' => "followup_status.status_type = 'Resolved'"
];
$whereSql = $scopeSql !== ''
    ? $scopeSql . ' AND ' . $viewConditions[$view]
    : ' WHERE ' . $viewConditions[$view];

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$countStmt = $conn->prepare('SELECT COUNT(*) AS total' . $joins . $whereSql);
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal follow-up count: ' . $error, [], [], 500);
}
renewalFollowupBind($countStmt, $types, $params);
if (!$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count renewal follow-ups: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();

$summaryStmt = $conn->prepare(
    "SELECT
        SUM(CASE WHEN latest.id IS NULL OR (
            COALESCE(followup_status.status_type, '') <> 'Resolved'
            AND (latest.next_followup_date IS NULL OR latest.next_followup_date = CURDATE())
        ) THEN 1 ELSE 0 END) AS today,
        SUM(CASE WHEN latest.next_followup_date > CURDATE()
            AND COALESCE(followup_status.status_type, '') <> 'Resolved'
            THEN 1 ELSE 0 END) AS upcoming,
        SUM(CASE WHEN latest.next_followup_date < CURDATE()
            AND COALESCE(followup_status.status_type, '') <> 'Resolved'
            THEN 1 ELSE 0 END) AS overdue,
        SUM(CASE WHEN followup_status.status_type = 'Resolved'
            THEN 1 ELSE 0 END) AS completed
     {$joins}
     {$scopeSql}"
);
if (!$summaryStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal follow-up summary: ' . $error, [], [], 500);
}
renewalFollowupBind($summaryStmt, $types, $params);
if (!$summaryStmt->execute()) {
    $error = $summaryStmt->error;
    $summaryStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load renewal follow-up summary: ' . $error, [], [], 500);
}
$summary = $summaryStmt->get_result()->fetch_assoc() ?: [];
$summaryStmt->close();

$offset = ($page - 1) * $pageSize;
$dataSql = "
    SELECT cr.id AS renewal_id, cr.next_renewal_date, cr.sim_status,
           cr.validity_months, c.username, c.primary_mobile_no, cv.vehicle_no,
           cv.imei_no, cv.sim_no_1, cv.sim_no_2,
           cr.assigned_user_id,
           COALESCE(NULLIF(assigned_user.employee_name, ''), assigned_user.username) AS assigned_employee,
           latest.id AS latest_followup_id, latest.renewal_status_id,
           followup_status.status_name AS renewal_followup_status,
           followup_status.status_type AS renewal_followup_status_type,
           followup_status.color AS renewal_followup_status_color,
           followup_status.status AS renewal_followup_status_state,
           latest.remarks, latest.next_followup_date, latest.next_followup_time,
           latest.created_at AS last_followup_at,
           COALESCE(NULLIF(followup_user.employee_name, ''), followup_user.username) AS last_followup_by
    {$joins}
    {$whereSql}
    ORDER BY (latest.next_followup_date IS NULL) ASC,
             latest.next_followup_date ASC, cr.next_renewal_date ASC, cr.id DESC
    LIMIT ? OFFSET ?
";
$stmt = $conn->prepare($dataSql);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal follow-up list: ' . $error, [], [], 500);
}
$dataParams = $params;
$dataParams[] = $pageSize;
$dataParams[] = $offset;
renewalFollowupBind($stmt, $types . 'ii', $dataParams);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load renewal follow-ups: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$renewals = [];
while ($row = $result->fetch_assoc()) {
    $renewals[] = $row;
}
$stmt->close();
$conn->close();

sendResponse(true, 'Renewal follow-ups loaded successfully.', [
    'renewals' => $renewals,
    'summary' => [
        'today' => (int) ($summary['today'] ?? 0),
        'upcoming' => (int) ($summary['upcoming'] ?? 0),
        'overdue' => (int) ($summary['overdue'] ?? 0),
        'completed' => (int) ($summary['completed'] ?? 0)
    ],
    'view' => $view,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);

?>
