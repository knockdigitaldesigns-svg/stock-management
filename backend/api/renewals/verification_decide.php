<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/customer_payment_verification.php';
handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed.', [], [], 405);
$reviewer = requireRenewalVerificationReviewer();
requirePermission('renewal_verification.reject');
$reviewerId = (int)($reviewer['user_id'] ?? 0);
$payload = json_decode(file_get_contents('php://input'), true) ?: [];
$requestId = (int)($payload['request_id'] ?? 0);
$action = trim((string)($payload['action'] ?? ''));
$reason = trim((string)($payload['reason'] ?? ''));
if ($requestId <= 0 || $action !== 'reject') {
    sendResponse(false, 'A valid renewal verification request and rejection decision are required.', [], [], 400);
}
if ($reason === '' || strlen($reason) > 500) {
    sendResponse(false, 'A rejection reason of up to 500 characters is required.', [], [], 400);
}
$conn = (new Database())->getConnection();
if (!$conn) sendResponse(false, 'Database connection failed.', [], [], 500);
try {
    ensureRenewalTables($conn);
    $conn->begin_transaction();
    $stmt = $conn->prepare(
        "UPDATE renewal_action_verification_requests
         SET status = 'Rejected', reviewer_user_id = ?, decided_at = CURRENT_TIMESTAMP,
             rejection_reason = ?
         WHERE id = ? AND status = 'Pending Verification'"
    );
    if (!$stmt) throw new RuntimeException('Unable to prepare renewal verification rejection.');
    $stmt->bind_param('isi', $reviewerId, $reason, $requestId);
    if (!$stmt->execute() || $stmt->affected_rows !== 1) {
        $stmt->close();
        throw new RuntimeException('This renewal request is no longer pending verification.');
    }
    $stmt->close();
    $conn->commit();
    $conn->close();
    sendResponse(true, 'Renewal action request rejected.', ['request_id' => $requestId, 'status' => 'Rejected']);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
?>
