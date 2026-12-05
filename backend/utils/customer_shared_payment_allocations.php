<?php

require_once __DIR__ . '/transaction_ids.php';

function customerSharedPaymentErrorStatus(Throwable $error): int
{
    if ($error instanceof InvalidArgumentException) {
        return 400;
    }
    if ($error instanceof DomainException) {
        return 409;
    }
    if ($error instanceof mysqli_sql_exception && (int) $error->getCode() === 1062) {
        return 409;
    }
    return 500;
}

function customerSharedPaymentAmountToCents($value, string $label, bool $allowZero = false): int
{
    if (!is_numeric($value)) {
        throw new InvalidArgumentException("$label must be a valid amount.");
    }
    $amount = (float) $value;
    if (!is_finite($amount) || $amount < 0 || (!$allowZero && $amount <= 0)) {
        throw new InvalidArgumentException("$label must be greater than zero.");
    }
    $scaled = $amount * 100;
    $rounded = (int) round($scaled);
    if (abs($scaled - $rounded) > 0.00001 || $rounded > 999999999999) {
        throw new InvalidArgumentException("$label must have at most two decimal places.");
    }
    return $rounded;
}

function sumCustomerPaymentEntryAmounts(array $entries): int
{
    $totalCents = 0;
    foreach ($entries as $entry) {
        if (!is_array($entry) || !array_key_exists('amount', $entry)) {
            throw new InvalidArgumentException('Each transaction entry must have a valid amount.');
        }
        $totalCents += customerSharedPaymentAmountToCents(
            $entry['amount'],
            'Transaction entry amount'
        );
    }
    return $totalCents;
}

function getActiveCustomerPaymentAllocation(
    mysqli $conn,
    int $paymentId,
    bool $forUpdate = false
): ?array {
    $sql = "SELECT id, shared_transaction_id, payment_id, customer_id, vehicle_id, allocated_amount
            FROM customer_payment_allocations
            WHERE active_payment_id = ?
            LIMIT 1";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare active vehicle payment allocation lookup.');
    }
    $stmt->bind_param('i', $paymentId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load the active vehicle payment allocation.');
    }
    $allocation = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$allocation) {
        return null;
    }
    $allocation['id'] = (int) $allocation['id'];
    $allocation['shared_transaction_id'] = (int) $allocation['shared_transaction_id'];
    $allocation['payment_id'] = (int) $allocation['payment_id'];
    $allocation['customer_id'] = (int) $allocation['customer_id'];
    $allocation['vehicle_id'] = $allocation['vehicle_id'] === null ? null : (int) $allocation['vehicle_id'];
    $allocation['allocated_amount'] = (float) $allocation['allocated_amount'];
    return $allocation;
}

function loadSharedTransaction(mysqli $conn, string $transactionId, bool $forUpdate = false): ?array
{
    $sql = 'SELECT id, transaction_id, original_amount, payment_mode
            FROM customer_shared_payment_transactions
            WHERE transaction_id = ?
            LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare shared transaction lookup.');
    }
    $stmt->bind_param('s', $transactionId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load shared transaction details.');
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

function customerSharedTransactionAvailableAmount(
    mysqli $conn,
    int $sharedTransactionId,
    int $excludingPaymentId = 0,
    bool $forUpdate = false
): int {
    $allocatedCents = 0;
    $allocationTables = ['customer_payment_allocations'];
    if (transactionIdTableExists($conn, 'customer_payment_transaction_allocations')) {
        $allocationTables[] = 'customer_payment_transaction_allocations';
    }

    foreach ($allocationTables as $table) {
        $sql = "SELECT allocated_amount
                FROM {$table}
                WHERE shared_transaction_id = ?
                  AND status = 'Active'
                  AND payment_id <> ?";
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare shared transaction balance lookup.');
        }
        $stmt->bind_param('ii', $sharedTransactionId, $excludingPaymentId);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Unable to calculate the shared transaction balance.');
        }
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $allocatedCents += customerSharedPaymentAmountToCents(
                $row['allocated_amount'],
                'Allocated transaction amount',
                true
            );
        }
        $stmt->close();
    }

    return $allocatedCents;
}

function getCustomerSharedTransactionPreview(mysqli $conn, string $transactionId): array
{
    $transactionId = normalizeTransactionId($transactionId);
    if ($transactionId === '') {
        throw new InvalidArgumentException('A valid transaction ID is required.');
    }
    $transaction = loadSharedTransaction($conn, $transactionId);
    if (!$transaction) {
        throw new DomainException('This transaction is not available for reuse.');
    }

    $allocatedCents = customerSharedTransactionAvailableAmount(
        $conn,
        (int) $transaction['id']
    );
    $originalCents = customerSharedPaymentAmountToCents(
        $transaction['original_amount'],
        'Original transaction amount'
    );
    return [
        'id' => (int) $transaction['id'],
        'transaction_id' => (string) $transaction['transaction_id'],
        'original_amount' => (float) $transaction['original_amount'],
        'payment_mode' => (string) $transaction['payment_mode'],
        'already_allocated' => $allocatedCents / 100,
        'available_balance' => max(0, $originalCents - $allocatedCents) / 100,
        'current_allocation' => 0.0,
        'ownership_pending' => true
    ];
}

function getCustomerSharedTransactionDetails(
    mysqli $conn,
    string $transactionId,
    int $targetCustomerId,
    int $paymentId = 0
): array {
    $transactionId = normalizeTransactionId($transactionId);
    if ($transactionId === '' || $targetCustomerId <= 0) {
        throw new InvalidArgumentException('A valid transaction ID and customer are required.');
    }
    $transaction = loadSharedTransaction($conn, $transactionId);
    if (!$transaction) {
        throw new DomainException('This transaction is not available for reuse.');
    }

    $customerStmt = $conn->prepare('SELECT id FROM customers WHERE id = ? LIMIT 1');
    if (!$customerStmt) {
        throw new RuntimeException('Unable to prepare transaction customer validation.');
    }
    $customerStmt->bind_param('i', $targetCustomerId);
    if (!$customerStmt->execute()) {
        $customerStmt->close();
        throw new RuntimeException('Unable to validate the selected customer record.');
    }
    $customerExists = $customerStmt->get_result()->num_rows > 0;
    $customerStmt->close();
    if (!$customerExists) {
        throw new InvalidArgumentException('A valid customer record is required.');
    }

    $currentAllocation = null;
    if ($paymentId > 0) {
        $paymentStmt = $conn->prepare(
            'SELECT id FROM customer_payments WHERE id = ? AND customer_id = ? LIMIT 1'
        );
        if (!$paymentStmt) {
            throw new RuntimeException('Unable to prepare vehicle payment ownership check.');
        }
        $paymentStmt->bind_param('ii', $paymentId, $targetCustomerId);
        if (!$paymentStmt->execute()) {
            $paymentStmt->close();
            throw new RuntimeException('Unable to validate the selected vehicle payment.');
        }
        $paymentExists = $paymentStmt->get_result()->num_rows > 0;
        $paymentStmt->close();
        if (!$paymentExists) {
            throw new InvalidArgumentException('Selected payment record does not belong to this customer.');
        }

        $currentAllocation = getActiveCustomerPaymentAllocation($conn, $paymentId);
    }

    $allocatedCents = customerSharedTransactionAvailableAmount(
        $conn,
        (int) $transaction['id'],
        $paymentId
    );
    $originalCents = customerSharedPaymentAmountToCents(
        $transaction['original_amount'],
        'Original transaction amount'
    );
    $currentAllocationAmount = $currentAllocation
        && (int) $currentAllocation['shared_transaction_id'] === (int) $transaction['id']
        ? (float) $currentAllocation['allocated_amount']
        : 0.0;

    return [
        'id' => (int) $transaction['id'],
        'transaction_id' => (string) $transaction['transaction_id'],
        'original_amount' => (float) $transaction['original_amount'],
        'payment_mode' => (string) $transaction['payment_mode'],
        'already_allocated' => $allocatedCents / 100,
        'available_balance' => max(0, $originalCents - $allocatedCents) / 100,
        'current_allocation' => $currentAllocationAmount
    ];
}

function releaseCustomerPaymentAllocation(
    mysqli $conn,
    array $allocation,
    int $actorUserId
): void {
    $masterStmt = $conn->prepare(
        'SELECT id FROM customer_shared_payment_transactions WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    if (!$masterStmt) {
        throw new RuntimeException('Unable to prepare shared transaction release lock.');
    }
    $sharedTransactionId = (int) $allocation['shared_transaction_id'];
    $masterStmt->bind_param('i', $sharedTransactionId);
    if (!$masterStmt->execute()) {
        $masterStmt->close();
        throw new RuntimeException('Unable to lock the transaction being released.');
    }
    $masterExists = $masterStmt->get_result()->num_rows > 0;
    $masterStmt->close();
    if (!$masterExists) {
        throw new RuntimeException('The transaction being released no longer exists.');
    }

    $releaseStmt = $conn->prepare(
        "UPDATE customer_payment_allocations
         SET status = 'Released',
             released_by_user_id = NULLIF(?, 0),
             released_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = 'Active'"
    );
    if (!$releaseStmt) {
        throw new RuntimeException('Unable to prepare vehicle payment allocation release.');
    }
    $allocationId = (int) $allocation['id'];
    $releaseStmt->bind_param('ii', $actorUserId, $allocationId);
    if (!$releaseStmt->execute()) {
        $releaseStmt->close();
        throw new RuntimeException('Unable to release the previous vehicle payment allocation.');
    }
    $releaseStmt->close();
}

function insertCustomerPaymentAllocation(
    mysqli $conn,
    int $sharedTransactionId,
    int $paymentId,
    int $customerId,
    int $vehicleId,
    int $allocatedCents,
    int $actorUserId
): void {
    $stmt = $conn->prepare(
        'INSERT INTO customer_payment_allocations
            (shared_transaction_id, payment_id, customer_id, vehicle_id, allocated_amount, created_by_user_id)
         VALUES (?, ?, ?, NULLIF(?, 0), ?, NULLIF(?, 0))'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare vehicle payment allocation.');
    }
    $allocatedAmount = $allocatedCents / 100;
    $stmt->bind_param(
        'iiiidi',
        $sharedTransactionId,
        $paymentId,
        $customerId,
        $vehicleId,
        $allocatedAmount,
        $actorUserId
    );
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to create vehicle payment allocation.');
    }
    $stmt->close();
}

function saveCustomerSharedPaymentAllocation(
    mysqli $conn,
    int $paymentId,
    int $customerId,
    int $vehicleId,
    string $transactionType,
    string $transactionId,
    $originalAmount,
    $allocatedAmount,
    ?string $paymentMode,
    int $actorUserId
): ?array {
    $transactionType = strtolower(trim($transactionType));
    if (!in_array($transactionType, ['new', 'existing'], true)) {
        throw new InvalidArgumentException('Invalid shared transaction type.');
    }
    $transactionId = normalizeTransactionId($transactionId);
    $currentAllocation = getActiveCustomerPaymentAllocation($conn, $paymentId, true);
    if ($transactionId === '' && $transactionType === 'new') {
        if ($currentAllocation) {
            releaseCustomerPaymentAllocation($conn, $currentAllocation, $actorUserId);
        }
        return null;
    }
    if ($transactionId === '') {
        throw new InvalidArgumentException('Transaction ID is required for an existing transaction.');
    }

    $paymentStmt = $conn->prepare(
        'SELECT total_sale_amount, vehicle_id
         FROM customer_payments
         WHERE id = ? AND customer_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    if (!$paymentStmt) {
        throw new RuntimeException('Unable to prepare vehicle sale amount validation.');
    }
    $paymentStmt->bind_param('ii', $paymentId, $customerId);
    if (!$paymentStmt->execute()) {
        $paymentStmt->close();
        throw new RuntimeException('Unable to validate the vehicle payment record.');
    }
    $payment = $paymentStmt->get_result()->fetch_assoc();
    $paymentStmt->close();
    if (!$payment) {
        throw new InvalidArgumentException('Selected payment record does not belong to this customer.');
    }
    if ((int) ($payment['vehicle_id'] ?? 0) !== $vehicleId) {
        throw new InvalidArgumentException('Selected payment record does not belong to the current vehicle.');
    }

    $saleCents = customerSharedPaymentAmountToCents(
        $payment['total_sale_amount'],
        'Vehicle sale amount'
    );
    $allocatedCents = customerSharedPaymentAmountToCents($allocatedAmount, 'Vehicle allocation');
    if ($allocatedCents > $saleCents) {
        throw new DomainException('Vehicle allocation cannot exceed this vehicle sale amount.');
    }

    if ($transactionType === 'new') {
        $originalCents = customerSharedPaymentAmountToCents(
            $originalAmount,
            'Original transaction amount'
        );
        if ($allocatedCents > $originalCents) {
            throw new DomainException('Vehicle allocation cannot exceed the original transaction amount.');
        }
        $mode = trim((string) ($paymentMode ?? ''));
        if ($mode === '') {
            throw new InvalidArgumentException('Payment Mode is required for a new transaction.');
        }

        $insertMaster = $conn->prepare(
            'INSERT INTO customer_shared_payment_transactions
                (transaction_id, original_amount, payment_mode, customer_id, created_by_user_id)
             VALUES (?, ?, ?, ?, NULLIF(?, 0))'
        );
        if (!$insertMaster) {
            throw new RuntimeException('Unable to prepare shared transaction record.');
        }
        $originalAmountValue = $originalCents / 100;
        $insertMaster->bind_param(
            'sdsii',
            $transactionId,
            $originalAmountValue,
            $mode,
            $customerId,
            $actorUserId
        );
        if (!$insertMaster->execute()) {
            $errorCode = $insertMaster->errno;
            $insertMaster->close();
            if ($errorCode === 1062) {
                throw new DomainException('This transaction ID is already in use.');
            }
            throw new RuntimeException('Unable to create shared transaction record.');
        }
        $sharedTransactionId = (int) $insertMaster->insert_id;
        $insertMaster->close();
        reserveTransactionId(
            $conn,
            $transactionId,
            'customer_shared_payment_transactions',
            (string) $sharedTransactionId
        );

        if ($currentAllocation) {
            releaseCustomerPaymentAllocation($conn, $currentAllocation, $actorUserId);
        }
        insertCustomerPaymentAllocation(
            $conn,
            $sharedTransactionId,
            $paymentId,
            $customerId,
            $vehicleId,
            $allocatedCents,
            $actorUserId
        );

        return [
            'id' => $sharedTransactionId,
            'transaction_id' => $transactionId,
            'original_amount' => $originalAmountValue,
            'allocated_amount' => $allocatedCents / 100
        ];
    }

    $transaction = loadSharedTransaction($conn, $transactionId, true);
    if (!$transaction) {
        throw new DomainException('This transaction is not available for reuse.');
    }
    if (trim((string) ($paymentMode ?? '')) !== (string) $transaction['payment_mode']) {
        throw new InvalidArgumentException('Payment Mode must match the existing transaction.');
    }
    if ($originalAmount !== null && $originalAmount !== ''
        && customerSharedPaymentAmountToCents($originalAmount, 'Original transaction amount')
            !== customerSharedPaymentAmountToCents($transaction['original_amount'], 'Original transaction amount')) {
        throw new InvalidArgumentException('The original transaction amount cannot be changed.');
    }

    $originalCents = customerSharedPaymentAmountToCents(
        $transaction['original_amount'],
        'Original transaction amount'
    );
    $otherAllocatedCents = customerSharedTransactionAvailableAmount(
        $conn,
        (int) $transaction['id'],
        $paymentId,
        true
    );
    $availableCents = max(0, $originalCents - $otherAllocatedCents);
    if ($allocatedCents > $availableCents) {
        if ($availableCents === 0) {
            throw new DomainException('Insufficient transaction balance: no amount remains to allocate.');
        }
        throw new DomainException('Vehicle allocation exceeds the remaining transaction balance.');
    }

    if ($currentAllocation
        && (int) $currentAllocation['shared_transaction_id'] === (int) $transaction['id']) {
        $updateAllocation = $conn->prepare(
            "UPDATE customer_payment_allocations
             SET allocated_amount = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status = 'Active'"
        );
        if (!$updateAllocation) {
            throw new RuntimeException('Unable to prepare vehicle payment allocation update.');
        }
        $allocationAmountValue = $allocatedCents / 100;
        $currentAllocationId = (int) $currentAllocation['id'];
        $updateAllocation->bind_param('di', $allocationAmountValue, $currentAllocationId);
        if (!$updateAllocation->execute()) {
            $updateAllocation->close();
            throw new RuntimeException('Unable to update vehicle payment allocation.');
        }
        $updateAllocation->close();
    } else {
        if ($currentAllocation) {
            releaseCustomerPaymentAllocation($conn, $currentAllocation, $actorUserId);
        }
        insertCustomerPaymentAllocation(
            $conn,
            (int) $transaction['id'],
            $paymentId,
            $customerId,
            $vehicleId,
            $allocatedCents,
            $actorUserId
        );
    }

    return [
        'id' => (int) $transaction['id'],
        'transaction_id' => $transactionId,
        'original_amount' => (float) $transaction['original_amount'],
        'allocated_amount' => $allocatedCents / 100
    ];
}

function saveCustomerPaymentTransactionAllocation(
    mysqli $conn,
    int $paymentTransactionId,
    int $paymentId,
    int $customerId,
    int $vehicleId,
    string $transactionType,
    string $transactionId,
    $amount,
    ?string $paymentMode,
    int $actorUserId,
    $originalTransactionAmount = null
): ?array {
    if (!transactionIdTableExists($conn, 'customer_payment_transaction_allocations')) {
        throw new RuntimeException(
            'Split transaction allocation is not installed. Apply backend/migrations/customer_payment_transaction_allocations.sql.'
        );
    }
    $transactionType = strtolower(trim($transactionType));
    if (!in_array($transactionType, ['new', 'existing'], true)) {
        throw new InvalidArgumentException('Invalid split transaction type.');
    }
    $transactionId = normalizeTransactionId($transactionId);
    if ($transactionId === '') {
        throw new InvalidArgumentException('Transaction ID is required for a split transaction allocation.');
    }
    $allocatedCents = customerSharedPaymentAmountToCents($amount, 'Transaction allocation');

    $paymentStmt = $conn->prepare(
        'SELECT cp.total_amount, cp.vehicle_id
         FROM customer_payments cp
         WHERE cp.id = ? AND cp.customer_id = ?
         LIMIT 1 FOR UPDATE'
    );
    if (!$paymentStmt) {
        throw new RuntimeException('Unable to prepare split allocation payment validation.');
    }
    $paymentStmt->bind_param('ii', $paymentId, $customerId);
    if (!$paymentStmt->execute()) {
        $paymentStmt->close();
        throw new RuntimeException('Unable to validate the split allocation payment.');
    }
    $payment = $paymentStmt->get_result()->fetch_assoc();
    $paymentStmt->close();
    if (!$payment || (int) ($payment['vehicle_id'] ?? 0) !== $vehicleId) {
        throw new InvalidArgumentException('Selected payment record does not belong to this customer and vehicle.');
    }
    $payableCents = customerSharedPaymentAmountToCents($payment['total_amount'], 'Vehicle payable amount', true);
    if ($allocatedCents > $payableCents) {
        throw new DomainException('Transaction allocation cannot exceed this vehicle payable amount.');
    }

    $historyStmt = $conn->prepare(
        'SELECT id, payment_id, customer_id, transaction_id, amount
         FROM customer_payment_transactions
         WHERE id = ? AND payment_id = ? AND customer_id = ?
         LIMIT 1 FOR UPDATE'
    );
    if (!$historyStmt) {
        throw new RuntimeException('Unable to prepare split transaction history validation.');
    }
    $historyStmt->bind_param('iii', $paymentTransactionId, $paymentId, $customerId);
    if (!$historyStmt->execute()) {
        $historyStmt->close();
        throw new RuntimeException('Unable to validate the split transaction history row.');
    }
    $history = $historyStmt->get_result()->fetch_assoc();
    $historyStmt->close();
    if (!$history || (string) ($history['transaction_id'] ?? '') !== $transactionId
        || customerSharedPaymentAmountToCents($history['amount'], 'Payment history amount') !== $allocatedCents) {
        throw new InvalidArgumentException('Split transaction allocation does not match its payment history row.');
    }

    $existingAllocationStmt = $conn->prepare(
        'SELECT id, shared_transaction_id, allocated_amount
         FROM customer_payment_transaction_allocations
         WHERE payment_transaction_id = ? AND status = \'Active\'
         LIMIT 1 FOR UPDATE'
    );
    if (!$existingAllocationStmt) {
        throw new RuntimeException('Unable to prepare split allocation idempotency check.');
    }
    $existingAllocationStmt->bind_param('i', $paymentTransactionId);
    if (!$existingAllocationStmt->execute()) {
        $existingAllocationStmt->close();
        throw new RuntimeException('Unable to load the existing split allocation.');
    }
    $existingAllocation = $existingAllocationStmt->get_result()->fetch_assoc();
    $existingAllocationStmt->close();

    $primaryAllocation = getActiveCustomerPaymentAllocation($conn, $paymentId, true);
    $mode = trim((string) ($paymentMode ?? ''));
    if ($primaryAllocation) {
        $primaryTransaction = loadSharedTransactionById(
            $conn,
            (int) $primaryAllocation['shared_transaction_id'],
            true
        );
        if ($primaryTransaction && (string) $primaryTransaction['transaction_id'] === $transactionId) {
            if ($existingAllocation) {
                throw new InvalidArgumentException('The Part 1 transaction must not be allocated a second time.');
            }
            if ($originalTransactionAmount !== null
                && customerSharedPaymentAmountToCents(
                    $primaryTransaction['original_amount'],
                    'Original transaction amount'
                ) !== customerSharedPaymentAmountToCents(
                    $originalTransactionAmount,
                    'Original transaction amount'
                )) {
                throw new InvalidArgumentException('The original transaction amount cannot be changed.');
            }
            if ((string) $primaryTransaction['payment_mode'] !== $mode) {
                throw new InvalidArgumentException('Payment Mode must match the Part 1 transaction.');
            }
            if (customerSharedPaymentAmountToCents(
                $primaryAllocation['allocated_amount'],
                'Part 1 vehicle allocation'
            ) !== $allocatedCents) {
                throw new InvalidArgumentException(
                    'The first transaction entry amount must match its Payment Part 1 allocation.'
                );
            }
            return [
                'id' => (int) $primaryTransaction['id'],
                'transaction_id' => $transactionId,
                'allocated_amount' => (float) $primaryAllocation['allocated_amount'],
                'part1_allocation' => true
            ];
        }
    }

    if ($existingAllocation) {
        $transaction = loadSharedTransactionById(
            $conn,
            (int) $existingAllocation['shared_transaction_id'],
            true
        );
        if (!$transaction || (string) $transaction['transaction_id'] !== $transactionId
            || customerSharedPaymentAmountToCents($existingAllocation['allocated_amount'], 'Existing allocation amount') !== $allocatedCents) {
            throw new InvalidArgumentException('The existing split allocation does not match this payment entry.');
        }
        if ($originalTransactionAmount !== null
            && customerSharedPaymentAmountToCents(
                $transaction['original_amount'],
                'Original transaction amount'
            ) !== customerSharedPaymentAmountToCents(
                $originalTransactionAmount,
                'Original transaction amount'
            )) {
            throw new InvalidArgumentException('The original transaction amount cannot be changed.');
        }
        return [
            'id' => (int) $transaction['id'],
            'transaction_id' => $transactionId,
            'allocated_amount' => $allocatedCents / 100
        ];
    }

    if ($mode === '') {
        throw new InvalidArgumentException('Payment Mode is required for each transaction allocation.');
    }

    if ($transactionType === 'new') {
        $insertMaster = $conn->prepare(
            'INSERT INTO customer_shared_payment_transactions
                (transaction_id, original_amount, payment_mode, customer_id, created_by_user_id)
             VALUES (?, ?, ?, ?, NULLIF(?, 0))'
        );
        if (!$insertMaster) {
            throw new RuntimeException('Unable to prepare split transaction record.');
        }
        $originalCents = $originalTransactionAmount === null
            ? $allocatedCents
            : customerSharedPaymentAmountToCents(
                $originalTransactionAmount,
                'Original transaction amount'
            );
        if ($originalCents < $allocatedCents) {
            throw new DomainException('Transaction allocation cannot exceed its original amount.');
        }
        $originalAmount = $originalCents / 100;
        $insertMaster->bind_param('sdsii', $transactionId, $originalAmount, $mode, $customerId, $actorUserId);
        if (!$insertMaster->execute()) {
            $errorCode = $insertMaster->errno;
            $insertMaster->close();
            if ($errorCode === 1062) {
                throw new DomainException('This transaction ID is already in use; select Existing Transaction.');
            }
            throw new RuntimeException('Unable to create split transaction record.');
        }
        $sharedTransactionId = (int) $insertMaster->insert_id;
        $insertMaster->close();
        reserveTransactionId(
            $conn,
            $transactionId,
            'customer_shared_payment_transactions',
            (string) $sharedTransactionId
        );
    } else {
        $transaction = loadSharedTransaction($conn, $transactionId, true);
        if (!$transaction) {
            throw new DomainException('This transaction is not available for reuse.');
        }
        if ((string) $transaction['payment_mode'] !== $mode) {
            throw new InvalidArgumentException('Payment Mode must match the existing transaction.');
        }
        $sharedTransactionId = (int) $transaction['id'];
    }

    $transaction = loadSharedTransactionById($conn, $sharedTransactionId, true);
    if (!$transaction) {
        throw new RuntimeException('The split transaction record could not be loaded.');
    }
    if ((string) $transaction['payment_mode'] !== $mode) {
        throw new InvalidArgumentException('Payment Mode must match the transaction record.');
    }
    if ($originalTransactionAmount !== null
        && customerSharedPaymentAmountToCents(
            $transaction['original_amount'],
            'Original transaction amount'
        ) !== customerSharedPaymentAmountToCents(
            $originalTransactionAmount,
            'Original transaction amount'
        )) {
        throw new InvalidArgumentException('The original transaction amount cannot be changed.');
    }
    $originalCents = customerSharedPaymentAmountToCents(
        $transaction['original_amount'],
        'Original transaction amount'
    );
    $alreadyAllocatedCents = customerSharedTransactionAvailableAmount(
        $conn,
        $sharedTransactionId,
        0,
        true
    );
    if ($allocatedCents > max(0, $originalCents - $alreadyAllocatedCents)) {
        throw new DomainException(
            $alreadyAllocatedCents >= $originalCents
                ? 'Insufficient transaction balance: no amount remains to allocate.'
                : 'Transaction allocation exceeds the remaining transaction balance.'
        );
    }

    $insertAllocation = $conn->prepare(
        'INSERT INTO customer_payment_transaction_allocations
            (payment_transaction_id, shared_transaction_id, payment_id, customer_id,
             vehicle_id, allocated_amount, created_by_user_id)
         VALUES (?, ?, ?, ?, NULLIF(?, 0), ?, NULLIF(?, 0))'
    );
    if (!$insertAllocation) {
        throw new RuntimeException('Unable to prepare split vehicle allocation.');
    }
    $allocatedAmount = $allocatedCents / 100;
    $insertAllocation->bind_param(
        'iiiiidi',
        $paymentTransactionId,
        $sharedTransactionId,
        $paymentId,
        $customerId,
        $vehicleId,
        $allocatedAmount,
        $actorUserId
    );
    if (!$insertAllocation->execute()) {
        $errorCode = $insertAllocation->errno;
        $insertAllocation->close();
        if ($errorCode === 1062) {
            throw new DomainException('This payment entry already has a transaction allocation.');
        }
        throw new RuntimeException('Unable to create split vehicle allocation.');
    }
    $insertAllocation->close();

    return [
        'id' => $sharedTransactionId,
        'transaction_id' => $transactionId,
        'allocated_amount' => $allocatedAmount
    ];
}

function loadSharedTransactionById(mysqli $conn, int $sharedTransactionId, bool $forUpdate = false): ?array
{
    $sql = 'SELECT id, transaction_id, original_amount, payment_mode
            FROM customer_shared_payment_transactions WHERE id = ? LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare shared transaction ID lookup.');
    }
    $stmt->bind_param('i', $sharedTransactionId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load shared transaction by ID.');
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

?>
