<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

requirePermission('sale_amounts.view');
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$statusColumn = $conn->query("SHOW COLUMNS FROM device_types LIKE 'status'");
if (!$statusColumn) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to verify device type statuses: ' . $error, [], [], 500);
}
$statusSelect = $statusColumn->num_rows > 0 ? 'status' : 'NULL AS status';
$result = $conn->query(
    "SELECT id, device_type, {$statusSelect}
     FROM device_types ORDER BY device_type ASC, id ASC"
);
if (!$result) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to load device types for sale pricing: ' . $error, [], [], 500);
}
$deviceTypes = [];
while ($row = $result->fetch_assoc()) {
    $deviceTypes[] = $row;
}
$conn->close();
sendResponse(true, 'Device types loaded successfully.', ['device_types' => $deviceTypes]);
?>
