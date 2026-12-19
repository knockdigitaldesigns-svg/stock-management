<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$user = authenticate();
requirePermission('renewal_followups.view');
$userId = (int) ($user['user_id'] ?? 0);
$renewalId = filter_var($_GET['renewal_id'] ?? null, FILTER_VALIDATE_INT);
if ($userId <= 0 || $renewalId === false || $renewalId <= 0) {
    sendResponse(false, 'A valid renewal ID is required.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
ensureRenewalTables($conn);
renewalFollowupRequireAccess($conn, $renewalId, $userId);

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM customer_renewal_followups WHERE renewal_id = ?');
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal follow-up history count: ' . $error, [], [], 500);
}
$countStmt->bind_param('i', $renewalId);
if (!$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count renewal follow-up history: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();

$stmt = $conn->prepare(
    "SELECT f.id, f.renewal_status_id, s.status_name, s.status_type, s.color,
            f.remarks,
            f.next_followup_date, f.next_followup_time, f.created_at,
            COALESCE(NULLIF(u.employee_name, ''), u.username) AS recorded_by
     FROM customer_renewal_followups f
     INNER JOIN renewal_followup_statuses s ON s.id = f.renewal_status_id
     LEFT JOIN users u ON u.id = f.recorded_by_user_id
     WHERE f.renewal_id = ?
     ORDER BY f.id DESC
     LIMIT ? OFFSET ?"
);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare renewal follow-up history: ' . $error, [], [], 500);
}
$offset = ($page - 1) * $pageSize;
$stmt->bind_param('iii', $renewalId, $pageSize, $offset);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load renewal follow-up history: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$history = [];
while ($row = $result->fetch_assoc()) {
    $history[] = $row;
}
$stmt->close();
$conn->close();

sendResponse(true, 'Renewal follow-up history loaded successfully.', [
    'history' => $history,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);

?>
