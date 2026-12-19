<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
renewalFollowupRequireStatusPermission('renewal_followup_statuses.view');

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if ($statusFilter !== '' && !in_array($statusFilter, ['Active', 'Inactive'], true)) {
    sendResponse(false, 'Select a valid status filter.', [], [], 400);
}
$where = [];
$params = [];
$types = '';
if ($search !== '') {
    $where[] = '(status_name LIKE ? OR status_type LIKE ? OR color LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like);
    $types .= 'sss';
}
if ($statusFilter !== '') {
    $where[] = 'status = ?';
    $params[] = $statusFilter;
    $types .= 's';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM renewal_followup_statuses' . $whereSql);
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal status count: ' . $error, [], [], 500);
}
renewalFollowupBind($countStmt, $types, $params);
if (!$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count renewal follow-up statuses: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();
$offset = ($page - 1) * $pageSize;
$stmt = $conn->prepare(
    'SELECT id, status_name, status_type, color, display_order, status, created_at, updated_at
     FROM renewal_followup_statuses' . $whereSql . '
     ORDER BY display_order ASC, status_name ASC, id ASC
     LIMIT ? OFFSET ?'
);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal status list: ' . $error, [], [], 500);
}
$dataParams = $params;
$dataParams[] = $pageSize;
$dataParams[] = $offset;
renewalFollowupBind($stmt, $types . 'ii', $dataParams);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load renewal follow-up statuses: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$statuses = [];
while ($row = $result->fetch_assoc()) {
    $statuses[] = $row;
}
$stmt->close();
$conn->close();
sendResponse(true, 'Renewal follow-up statuses loaded successfully.', [
    'statuses' => $statuses,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);

?>
