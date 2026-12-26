<?php

require_once __DIR__ . '/common.php';
handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
requireAnyPermission([
    'transaction_ids.lookup',
    'customer_renewals.renew',
    'customer_renewals.edit'
]);
$transactionId = normalizeTransactionId($_GET['transaction_id'] ?? '');
$customerId = (int) ($_GET['customer_id'] ?? 0);
if ($transactionId === '' || $customerId <= 0) {
    sendResponse(false, 'A transaction ID and customer are required.', [], [], 400);
}

$conn = (new Database())->getConnection();
try {
    ensureRenewalTables($conn);
    $customerStmt = $conn->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
    if (!$customerStmt) {
        throw new RuntimeException('Unable to prepare renewal customer validation.');
    }
    $customerStmt->bind_param('i', $customerId);
    if (!$customerStmt->execute()) {
        $customerStmt->close();
        throw new RuntimeException('Unable to validate the selected renewal customer.');
    }
    $customerExists = $customerStmt->get_result()->num_rows > 0;
    $customerStmt->close();
    if (!$customerExists) {
        sendResponse(false, 'A valid renewal customer is required.', [], [], 400);
    }

    $transaction = renewalSharedTransactionDetails($conn, $transactionId);
    if (!$transaction) {
        sendResponse(false, 'This transaction is not available for reuse.', [], [], 404);
    }
    $allocatedCents = renewalSharedTransactionBalance($conn, $transaction['id']);
    $originalCents = renewalPaymentAmountToCents(
        $transaction['original_amount'],
        'Original transaction amount'
    );
    $conn->close();
    sendResponse(true, 'Shared renewal transaction found.', [
        'transaction_id' => $transaction['transaction_id'],
        'original_amount' => $transaction['original_amount'],
        'payment_mode' => $transaction['payment_mode'],
        'already_allocated' => $allocatedCents / 100,
        'available_balance' => max(0, $originalCents - $allocatedCents) / 100
    ]);
} catch (Throwable $error) {
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
