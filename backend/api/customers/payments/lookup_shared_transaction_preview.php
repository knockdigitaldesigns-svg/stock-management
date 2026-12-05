<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../middleware/auth.php';
require_once '../../../utils/customer_shared_payment_allocations.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requireAnyPermission(['customers.add', 'customers.edit']);
$userId = (int) ($currentUser['user_id'] ?? 0);
$submissionId = max(0, (int) ($_GET['submission_id'] ?? 0));
$transactionId = trim((string) ($_GET['transaction_id'] ?? ''));
if ($userId <= 0 || $submissionId <= 0) {
    sendResponse(false, 'A saved customer draft is required to preview this transaction.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    $draftStmt = $conn->prepare(
        "SELECT existing_customer_id, linked_customer_id, linked_payment_id, status
         FROM customer_payment_verification_submissions
         WHERE id = ? AND submitter_user_id = ?
         LIMIT 1"
    );
    if (!$draftStmt) {
        throw new RuntimeException('Unable to prepare customer draft ownership check.');
    }
    $draftStmt->bind_param('ii', $submissionId, $userId);
    if (!$draftStmt->execute()) {
        $draftStmt->close();
        throw new RuntimeException('Unable to verify ownership of the customer draft.');
    }
    $draft = $draftStmt->get_result()->fetch_assoc();
    $draftStmt->close();
    if (!$draft || !in_array($draft['status'], ['Draft', 'Rejected'], true)) {
        throw new DomainException('Only your editable customer draft can preview an existing transaction.');
    }

    $customerId = (int) ($draft['existing_customer_id'] ?? 0);
    if ($customerId <= 0) {
        $customerId = (int) ($draft['linked_customer_id'] ?? 0);
    }
    if ($customerId <= 0) {
        $customerStmt = $conn->prepare(
            'SELECT id FROM customers WHERE verification_submission_id = ? ORDER BY id DESC LIMIT 1'
        );
        if (!$customerStmt) {
            throw new RuntimeException('Unable to prepare customer record lookup for the draft.');
        }
        $customerStmt->bind_param('i', $submissionId);
        if (!$customerStmt->execute()) {
            $customerStmt->close();
            throw new RuntimeException('Unable to resolve the customer record for the draft.');
        }
        $customerId = (int) ($customerStmt->get_result()->fetch_assoc()['id'] ?? 0);
        $customerStmt->close();
    }

    if ($customerId > 0) {
        $transaction = getCustomerSharedTransactionDetails(
            $conn,
            $transactionId,
            $customerId,
            (int) ($draft['linked_payment_id'] ?? 0)
        );
        $transaction['ownership_pending'] = false;
        $message = 'Transaction loaded and customer ownership verified.';
    } else {
        $transaction = getCustomerSharedTransactionPreview($conn, $transactionId);
        $message = 'Transaction preview loaded. Ownership will be verified when the customer record is created.';
    }

    sendResponse(true, $message, $transaction);
} catch (Throwable $error) {
    error_log('Shared transaction draft preview error: ' . $error->getMessage());
    sendResponse(
        false,
        $error->getMessage(),
        [],
        [],
        customerSharedPaymentErrorStatus($error)
    );
} finally {
    $conn->close();
}

?>
