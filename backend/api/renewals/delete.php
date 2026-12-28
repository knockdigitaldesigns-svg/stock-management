<?php
require_once __DIR__ . '/common.php';
handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'DELETE' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
requirePermission('customer_renewals.edit');
$payload = json_decode(file_get_contents('php://input'), true) ?: [];
$renewalId = (int)($_GET['id'] ?? $_GET['renewal_id'] ?? $payload['id'] ?? $payload['renewal_id'] ?? 0);
if ($renewalId <= 0) sendResponse(false, 'Renewal ID is required.', [], [], 400);
$user = authenticate();
$userId = (int)($user['user_id'] ?? 0);
$conn = (new Database())->getConnection();
if (!$conn) sendResponse(false, 'Database connection failed.', [], [], 500);
try {
    ensureRenewalTables($conn);
    requireRenewalAssignmentAccess($conn, $renewalId, $user);
    $requestId = submitRenewalVerificationRequest(
        $conn,
        $renewalId,
        $userId,
        'delete',
        'Delete Renewal',
        ['renewal_id' => $renewalId, 'action_type' => 'Delete Renewal'],
        $user
    );
    $conn->close();
    sendResponse(true, 'Renewal deletion submitted for Super Admin verification.', [
        'request_id' => $requestId,
        'status' => 'Pending Verification'
    ], [], 202);
} catch (Throwable $error) {
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
?>
