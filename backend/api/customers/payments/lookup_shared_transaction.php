<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../middleware/auth.php';
require_once '../../../utils/customer_shared_payment_allocations.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

requireAnyPermission(['customers.add', 'customers.edit']);

$transactionId = trim((string) ($_GET['transaction_id'] ?? ''));
$customerId = (int) ($_GET['customer_id'] ?? 0);
$paymentId = max(0, (int) ($_GET['payment_id'] ?? 0));
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    $transaction = getCustomerSharedTransactionDetails(
        $conn,
        $transactionId,
        $customerId,
        $paymentId
    );
    sendResponse(true, 'Transaction details loaded successfully.', $transaction);
} catch (Throwable $error) {
    error_log('Shared transaction lookup error: ' . $error->getMessage());
    $status = customerSharedPaymentErrorStatus($error);
    sendResponse(false, $error->getMessage(), [], [], $status);
} finally {
    $conn->close();
}

?>
