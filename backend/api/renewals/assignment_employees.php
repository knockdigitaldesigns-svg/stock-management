<?php
require_once __DIR__ . '/assignment_common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
requireRenewalDistributionAccess($conn);
$employees = getRenewalDistributionEmployees($conn);
$conn->close();

sendResponse(true, 'Eligible employees loaded successfully.', ['employees' => $employees]);
?>
