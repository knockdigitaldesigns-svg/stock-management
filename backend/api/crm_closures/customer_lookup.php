<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
$canConvertClosures = userHasPermission($userId, 'crm_closures.add');
$canViewInstallations = userHasPermission($userId, 'crm_installations.view');
if (!$canConvertClosures && !$canViewInstallations) {
    sendResponse(false, 'You do not have permission to look up customer usernames.', [], [], 403);
}
$closureId = filter_var($_GET['closure_id'] ?? null, FILTER_VALIDATE_INT);
$platformId = filter_var($_GET['platform_id'] ?? null, FILTER_VALIDATE_INT);
$username = trim((string) ($_GET['username'] ?? ''));
$mobile = trim((string) ($_GET['mobile_no'] ?? ''));
if ($platformId === false || $platformId <= 0) {
    sendResponse(false, 'Select a valid platform.', [], [], 400);
}
if ($username === '' && $mobile === '') {
    sendResponse(true, 'No customer details were provided for lookup.', [
        'customer_found' => false,
        'username' => null,
        'usernames' => [],
        'conflict' => false,
        'message' => ''
    ]);
}
if (mb_strlen($username) > 100 || ($mobile !== '' && !preg_match('/^\d{10}$/', $mobile))) {
    sendResponse(false, 'Enter a valid username and 10-digit mobile number.', [], [], 400);
}
if (!$canConvertClosures && ($closureId === false || $closureId <= 0)) {
    sendResponse(false, 'A valid assigned installation is required for this lookup.', [], [], 403);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$platformStmt = $conn->prepare("SELECT id FROM platforms WHERE id = ? AND status = 'Active' LIMIT 1");
if (!$platformStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare platform validation: ' . $error, [], [], 500);
}
$platformStmt->bind_param('i', $platformId);
if (!$platformStmt->execute()) {
    $error = $platformStmt->error;
    $platformStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to validate platform: ' . $error, [], [], 500);
}
if ($platformStmt->get_result()->num_rows === 0) {
    $platformStmt->close();
    $conn->close();
    sendResponse(false, 'Select an active platform.', [], [], 400);
}
$platformStmt->close();

if (!$canConvertClosures) {
    $assignmentStmt = $conn->prepare(
        "SELECT id
         FROM crm_lead_closure_forms
         WHERE id = ?
           AND platform_id = ?
           AND installation_person_user_id = ?
           AND submission_status = 'Installation In Progress'
         LIMIT 1"
    );
    if (!$assignmentStmt) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to verify assigned installation access: ' . $error, [], [], 500);
    }
    $assignmentStmt->bind_param('iii', $closureId, $platformId, $userId);
    if (!$assignmentStmt->execute()) {
        $error = $assignmentStmt->error;
        $assignmentStmt->close();
        $conn->close();
        sendResponse(false, 'Unable to verify assigned installation access: ' . $error, [], [], 500);
    }
    $hasAssignedInstallation = $assignmentStmt->get_result()->num_rows > 0;
    $assignmentStmt->close();
    if (!$hasAssignedInstallation) {
        $conn->close();
        sendResponse(false, 'This customer lookup is not linked to an active installation assigned to you.', [], [], 403);
    }
}

try {
    $match = crmClosureFindCustomerMatch($conn, (int) $platformId, $username, $mobile);
} catch (Throwable $error) {
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 500);
}
$conn->close();

sendResponse(true, 'Customer lookup completed.', [
    'customer_found' => (bool) ($match['customer'] || $match['conflict'] || $match['usernames']),
    'username' => $match['suggested_username'],
    'usernames' => $match['usernames'],
    'conflict' => (bool) $match['conflict'],
    'message' => $match['message']
]);

?>
