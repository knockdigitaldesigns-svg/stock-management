<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';
require_once '../../utils/customer_shared_payment_allocations.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

authenticate();
requireAnyPermission(['courier.add', 'courier.edit', 'courier.approve']);

$transactionId = trim((string)($_GET['transaction_id'] ?? ''));
if (!preg_match('/^\d{6}$/', $transactionId)) {
    sendResponse(false, 'Transaction ID must contain exactly 6 digits.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    $transaction = getCustomerSharedTransactionPreview($conn, $transactionId);
    if ($transaction['available_balance'] <= 0) {
        throw new DomainException('Insufficient transaction balance: no amount remains to allocate.');
    }
    sendResponse(true, 'Transaction balance loaded.', $transaction);
} catch (Throwable $error) {
    error_log('Courier shared transaction lookup error: ' . $error->getMessage());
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
