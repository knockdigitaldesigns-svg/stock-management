<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
authenticate();
requirePermission('renewal_followups.view');

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$result = $conn->query(
    "SELECT id, status_name, status_type, color, display_order
     FROM renewal_followup_statuses
     WHERE status = 'Active'
     ORDER BY display_order ASC, status_name ASC, id ASC"
);
if (!$result) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to load renewal follow-up statuses: ' . $error, [], [], 500);
}
$statuses = [];
while ($row = $result->fetch_assoc()) {
    $statuses[] = $row;
}
$conn->close();
sendResponse(true, 'Renewal follow-up statuses loaded successfully.', ['statuses' => $statuses]);

?>
