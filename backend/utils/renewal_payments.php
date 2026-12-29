<?php

require_once __DIR__ . '/transaction_ids.php';

function ensureRenewalPaymentTables(mysqli $conn): void
{
    if (!$conn->query("CREATE TABLE IF NOT EXISTS renewal_shared_transactions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        transaction_id CHAR(6) NOT NULL,
        original_amount DECIMAL(12,2) NOT NULL,
        payment_mode VARCHAR(50) NOT NULL,
        customer_id INT DEFAULT NULL,
        created_by INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_renewal_shared_transaction_id (transaction_id),
        KEY idx_renewal_shared_transaction_customer (customer_id, id),
        CONSTRAINT fk_renewal_shared_transaction_customer
            FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
        CONSTRAINT fk_renewal_shared_transaction_user
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")) {
        throw new RuntimeException('Unable to create shared renewal transaction storage: ' . $conn->error);
    }

    $customerColumn = $conn->query("SHOW COLUMNS FROM renewal_shared_transactions LIKE 'customer_id'");
    if (!$customerColumn) {
        throw new RuntimeException('Unable to inspect shared renewal transaction schema: ' . $conn->error);
    }
    if ($customerColumn->num_rows === 0
        && !$conn->query('ALTER TABLE renewal_shared_transactions ADD COLUMN customer_id INT DEFAULT NULL AFTER payment_mode')) {
        throw new RuntimeException('Unable to add shared renewal transaction customer scope: ' . $conn->error);
    }

    $customerIndex = $conn->query("SHOW INDEX FROM renewal_shared_transactions WHERE Key_name = 'idx_renewal_shared_transaction_customer'");
    if (!$customerIndex) {
        throw new RuntimeException('Unable to inspect shared renewal transaction indexes: ' . $conn->error);
    }
    if ($customerIndex->num_rows === 0
        && !$conn->query('ALTER TABLE renewal_shared_transactions ADD KEY idx_renewal_shared_transaction_customer (customer_id, id)')) {
        throw new RuntimeException('Unable to index shared renewal transaction customer scope: ' . $conn->error);
    }

    $customerForeignKey = $conn->query(
        "SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'renewal_shared_transactions'
           AND COLUMN_NAME = 'customer_id'
           AND REFERENCED_TABLE_NAME = 'customers'
         LIMIT 1"
    );
    if (!$customerForeignKey) {
        throw new RuntimeException('Unable to inspect shared renewal transaction constraints: ' . $conn->error);
    }
    if ($customerForeignKey->num_rows === 0
        && !$conn->query(
            'ALTER TABLE renewal_shared_transactions
             ADD CONSTRAINT fk_renewal_shared_transaction_customer
             FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT'
        )) {
        throw new RuntimeException('Unable to constrain shared renewal transaction customer scope: ' . $conn->error);
    }

    $historyIdColumn = $conn->query("SHOW COLUMNS FROM renewal_history LIKE 'id'");
    if (!$historyIdColumn || !$historyIdColumn->num_rows) {
        throw new RuntimeException('Unable to inspect renewal history ID schema: ' . $conn->error);
    }
    $historyIdType = strtolower((string) $historyIdColumn->fetch_assoc()['Type']);
    if (!preg_match('/^int(?:\\(\\d+\\))?( unsigned)?$/', $historyIdType)) {
        throw new RuntimeException('The renewal history ID must be an integer to create renewal payment entries.');
    }
    if (!$conn->query("CREATE TABLE IF NOT EXISTS renewal_payment_entries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        history_id $historyIdType NOT NULL,
        shared_transaction_id BIGINT UNSIGNED DEFAULT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        amount DECIMAL(12,2) NOT NULL,
        payment_mode VARCHAR(50) NOT NULL,
        payment_date DATE NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_renewal_payment_entries_history (history_id, id),
        KEY idx_renewal_payment_entries_shared (shared_transaction_id, id),
        CONSTRAINT fk_renewal_payment_entry_history
            FOREIGN KEY (history_id) REFERENCES renewal_history(id) ON DELETE CASCADE,
        CONSTRAINT fk_renewal_payment_entry_shared
            FOREIGN KEY (shared_transaction_id) REFERENCES renewal_shared_transactions(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")) {
        throw new RuntimeException('Unable to create renewal payment entry storage: ' . $conn->error);
    }
}

function renewalPaymentAmountToCents($value, string $label, bool $allowZero = false): int
{
    if (!is_numeric($value)) {
        throw new InvalidArgumentException("$label must be a valid amount.");
    }
    $amount = (float) $value;
    if (!is_finite($amount) || $amount < 0 || (!$allowZero && $amount <= 0)) {
        throw new InvalidArgumentException($allowZero ? "$label cannot be negative." : "$label must be greater than zero.");
    }
    $scaled = $amount * 100;
    $rounded = (int) round($scaled);
    if (abs($scaled - $rounded) > 0.00001 || $rounded > 999999999999) {
        throw new InvalidArgumentException("$label must have at most two decimal places.");
    }
    return $rounded;
}

function renewalSharedTransactionBalance(mysqli $conn, int $sharedTransactionId, bool $forUpdate = false): int
{
    $undoFilter = renewalUndoSchemaReady($conn) ? 'AND history.undone_at IS NULL' : '';
    $sql = "SELECT entry.amount
            FROM renewal_payment_entries entry
            INNER JOIN renewal_history history ON history.id = entry.history_id
            WHERE entry.shared_transaction_id = ? $undoFilter";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare renewal transaction balance lookup.');
    }
    $stmt->bind_param('i', $sharedTransactionId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to calculate the remaining shared transaction balance.');
    }
    $allocatedCents = 0;
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $allocatedCents += renewalPaymentAmountToCents(
            $row['amount'],
            'Allocated transaction amount'
        );
    }
    $stmt->close();
    return $allocatedCents;
}

function renewalSharedTransactionDetails(mysqli $conn, string $transactionId, bool $forUpdate = false): ?array
{
    $sql = 'SELECT id, transaction_id, original_amount, payment_mode, customer_id
            FROM renewal_shared_transactions
            WHERE transaction_id = ?
            LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare shared renewal transaction lookup.');
    }
    $stmt->bind_param('s', $transactionId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load shared renewal transaction details.');
    }
    $transaction = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$transaction) {
        return null;
    }

    $transaction['id'] = (int) $transaction['id'];
    $transaction['original_amount'] = (float) $transaction['original_amount'];
    return $transaction;
}

function saveRenewalPaymentEntries(mysqli $conn, int $historyId, array $entries, int $userId, int $customerId): void
{
    foreach ($entries as $entry) {
        $transactionType = (string) $entry['transaction_type'];
        $transactionId = normalizeTransactionId($entry['transaction_id'] ?? '');
        $amount = (float) $entry['amount'];
        $paymentMode = (string) $entry['payment_mode'];
        $paymentDate = (string) $entry['payment_date'];
        $sharedTransactionId = null;

        if ($transactionType === 'shared_new') {
            if (renewalSharedTransactionDetails($conn, $transactionId, true)) {
                throw new InvalidArgumentException(
                    'This transaction ID already exists. Select Existing Transaction to allocate its remaining balance.'
                );
            }
            $originalAmount = renewalPaymentAmountToCents(
                $entry['original_transaction_amount'] ?? null,
                'Original transaction amount'
            );
            $allocatedAmount = renewalPaymentAmountToCents($amount, 'Allocated transaction amount');
            if ($allocatedAmount > $originalAmount) {
                throw new InvalidArgumentException('The allocated amount cannot exceed the original transaction amount.');
            }
            $create = $conn->prepare(
                'INSERT INTO renewal_shared_transactions
                    (transaction_id, original_amount, payment_mode, customer_id, created_by)
                 VALUES (?, ?, ?, ?, ?)'
            );
            if (!$create) {
                throw new RuntimeException('Unable to prepare shared renewal transaction creation.');
            }
            $originalAmountValue = $originalAmount / 100;
            $create->bind_param('sdsii', $transactionId, $originalAmountValue, $paymentMode, $customerId, $userId);
            if (!$create->execute()) {
                $errorCode = $create->errno;
                $error = $create->error;
                $create->close();
                if ($errorCode === 1062) {
                    throw new InvalidArgumentException('Transaction ID is already in use.');
                }
                throw new RuntimeException('Unable to create shared renewal transaction: ' . $error);
            }
            $sharedTransactionId = (int) $create->insert_id;
            $create->close();
            reserveTransactionId($conn, $transactionId, 'renewal_shared_transactions', $sharedTransactionId);
        } elseif ($transactionType === 'shared_existing') {
            $shared = renewalSharedTransactionDetails($conn, $transactionId, true);
            if (!$shared) {
                throw new InvalidArgumentException('This transaction is not available for reuse.');
            }
            if ($shared['payment_mode'] !== $paymentMode) {
                throw new InvalidArgumentException('The payment mode must match the shared transaction.');
            }
            $originalAmount = renewalPaymentAmountToCents(
                $shared['original_amount'],
                'Original transaction amount'
            );
            $allocatedAmount = renewalSharedTransactionBalance($conn, $shared['id'], true);
            $requestedAmount = renewalPaymentAmountToCents($amount, 'Allocated transaction amount');
            if ($requestedAmount > $originalAmount - $allocatedAmount) {
                throw new InvalidArgumentException(
                    'The allocation exceeds the remaining transaction balance of ₹' .
                    number_format(max(0, $originalAmount - $allocatedAmount) / 100, 2) . '.'
                );
            }
            $sharedTransactionId = $shared['id'];
        }

        $storedTransactionId = in_array($transactionType, ['shared_new', 'shared_existing'], true)
            ? null
            : ($transactionId !== '' ? $transactionId : null);
        $insert = $conn->prepare(
            'INSERT INTO renewal_payment_entries
                (history_id, shared_transaction_id, transaction_id, amount, payment_mode, payment_date)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        if (!$insert) {
            throw new RuntimeException('Unable to prepare renewal payment entry.');
        }
        $insert->bind_param(
            'iisdss',
            $historyId,
            $sharedTransactionId,
            $storedTransactionId,
            $amount,
            $paymentMode,
            $paymentDate
        );
        if (!$insert->execute()) {
            $errorCode = $insert->errno;
            $error = $insert->error;
            $insert->close();
            if ($errorCode === 1062) {
                throw new InvalidArgumentException('Transaction ID is already in use.');
            }
            throw new RuntimeException('Unable to save renewal payment entry: ' . $error);
        }
        $entryId = (string) $insert->insert_id;
        $insert->close();

        if ($storedTransactionId !== null) {
            reserveTransactionId($conn, $storedTransactionId, 'renewal_payment_entries', $entryId);
        }
    }
}
