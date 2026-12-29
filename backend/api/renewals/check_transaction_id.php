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
if ($transactionId === '') {
    sendResponse(false, 'Enter a 6-digit Transaction ID.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    ensureRenewalTables($conn);
    if (!$conn->query("CREATE TABLE IF NOT EXISTS transaction_id_registry (
        transaction_id CHAR(6) NOT NULL PRIMARY KEY,
        source_type VARCHAR(64) NOT NULL,
        source_id VARCHAR(64) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_transaction_registry_source (source_type, source_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")) {
        throw new RuntimeException('Unable to prepare Transaction ID registry.');
    }
    $stmt = $conn->prepare(
        'SELECT 1 FROM transaction_id_registry WHERE transaction_id = ? LIMIT 1'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare Transaction ID availability check.');
    }
    $stmt->bind_param('s', $transactionId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to check Transaction ID availability: ' . $error);
    }
    $availableInRegistry = $stmt->get_result()->num_rows === 0;
    $stmt->close();
    $existingSharedTransaction = renewalSharedTransactionDetails($conn, $transactionId);
    $available = $availableInRegistry && $existingSharedTransaction === null;
    $message = $existingSharedTransaction
        ? 'This transaction ID already exists. Select Existing Transaction to allocate its remaining balance.'
        : ($available ? 'Transaction ID is available.' : 'Transaction ID is already in use.');
    $conn->close();

    sendResponse(
        $available,
        $message,
        ['available' => $available]
    );
} catch (Throwable $error) {
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}

?>
