<?php

require_once __DIR__ . '/../utils/customer_shared_payment_allocations.php';

function assertSharedAllocationTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function createSharedAllocationTestPayment(mysqli $conn, int $customerId, float $saleAmount): int
{
    $vehicle = $conn->prepare('INSERT INTO customer_vehicle_details (customer_id) VALUES (?)');
    if (!$vehicle) {
        throw new RuntimeException('Unable to prepare test vehicle creation.');
    }
    $vehicle->bind_param('i', $customerId);
    if (!$vehicle->execute()) {
        throw new RuntimeException('Unable to create test vehicle.');
    }
    $vehicleId = (int) $vehicle->insert_id;
    $vehicle->close();

    $payment = $conn->prepare(
        'INSERT INTO customer_payments (customer_id, vehicle_id, total_sale_amount, total_amount)
         VALUES (?, ?, ?, ?)'
    );
    if (!$payment) {
        throw new RuntimeException('Unable to prepare test payment creation.');
    }
    $payment->bind_param('iidd', $customerId, $vehicleId, $saleAmount, $saleAmount);
    if (!$payment->execute()) {
        throw new RuntimeException('Unable to create test payment.');
    }
    $paymentId = (int) $payment->insert_id;
    $payment->close();
    return $paymentId;
}

function getSharedAllocationTestVehicleId(mysqli $conn, int $paymentId): int
{
    $stmt = $conn->prepare('SELECT vehicle_id FROM customer_payments WHERE id = ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare test vehicle lookup.');
    }
    $stmt->bind_param('i', $paymentId);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load test vehicle.');
    }
    $vehicleId = (int) ($stmt->get_result()->fetch_assoc()['vehicle_id'] ?? 0);
    $stmt->close();
    return $vehicleId;
}

function saveTestAllocation(
    mysqli $conn,
    int $paymentId,
    int $customerId,
    string $type,
    string $transactionId,
    float $originalAmount,
    float $allocationAmount
): ?array {
    $conn->begin_transaction();
    try {
        $result = saveCustomerSharedPaymentAllocation(
            $conn,
            $paymentId,
            $customerId,
            getSharedAllocationTestVehicleId($conn, $paymentId),
            $type,
            $transactionId,
            $originalAmount,
            $allocationAmount,
            'UPI',
            1
        );
        $conn->commit();
        return $result;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function saveTestSplitAllocation(
    mysqli $conn,
    int $paymentId,
    int $customerId,
    string $transactionType,
    string $transactionId,
    float $amount,
    string $paymentMode,
    string $requestKey,
    $originalTransactionAmount = null
): ?array {
    $conn->begin_transaction();
    try {
        $vehicleId = getSharedAllocationTestVehicleId($conn, $paymentId);
        $history = $conn->prepare(
            'INSERT INTO customer_payment_transactions
                (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
                 payment_date, payment_status)
             VALUES (?, ?, ?, ?, ?, ?, CURDATE(), \'Partially Paid\')'
        );
        if (!$history) {
            throw new RuntimeException('Unable to prepare test split payment history.');
        }
        $history->bind_param('iisdss', $paymentId, $customerId, $requestKey, $amount, $paymentMode, $transactionId);
        if (!$history->execute()) {
            throw new RuntimeException('Unable to create test split payment history.');
        }
        $historyId = (int) $history->insert_id;
        $history->close();
        $result = saveCustomerPaymentTransactionAllocation(
            $conn,
            $historyId,
            $paymentId,
            $customerId,
            $vehicleId,
            $transactionType,
            $transactionId,
            $amount,
            $paymentMode,
            1,
            $originalTransactionAmount
        );
        $conn->commit();
        return $result;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function executeSharedAllocationTestSql(mysqli $conn, string $sql): void
{
    if (!$conn->multi_query($sql)) {
        throw new RuntimeException('Unable to execute test schema SQL: ' . $conn->error);
    }
    do {
        $result = $conn->store_result();
        if ($result) {
            $result->free();
        }
        if (!$conn->more_results()) {
            break;
        }
        if (!$conn->next_result()) {
            throw new RuntimeException('Unable to execute test schema SQL: ' . $conn->error);
        }
    } while (true);
}

$host = getenv('CUSTOMER_SHARED_TRANSACTION_TEST_DB_HOST') ?: 'localhost';
$username = getenv('CUSTOMER_SHARED_TRANSACTION_TEST_DB_USER') ?: 'root';
$password = getenv('CUSTOMER_SHARED_TRANSACTION_TEST_DB_PASSWORD') ?: '';
$admin = new mysqli($host, $username, $password);
if ($admin->connect_error) {
    throw new RuntimeException('Unable to connect to the configured test database server.');
}

$schemaName = 'stock_management_test_alloc_' . bin2hex(random_bytes(5));
$schemaCreated = false;
$conn = null;
$concurrentConn = null;

try {
    if (!$admin->query(
        'CREATE DATABASE `' . $schemaName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    )) {
        throw new RuntimeException('Unable to create a disposable test database: ' . $admin->error);
    }
    $schemaCreated = true;
    $conn = new mysqli($host, $username, $password, $schemaName);
    if ($conn->connect_error) {
        throw new RuntimeException('Unable to connect to the disposable test database.');
    }
    $conn->set_charset('utf8mb4');

    executeSharedAllocationTestSql($conn, "
        CREATE TABLE users (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY
        ) ENGINE=InnoDB;
        CREATE TABLE customers (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(100) NOT NULL DEFAULT '',
            primary_mobile_no VARCHAR(15) NOT NULL DEFAULT '',
            status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
            verification_status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Approved'
        ) ENGINE=InnoDB;
        CREATE TABLE customer_vehicle_details (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL
        ) ENGINE=InnoDB;
        CREATE TABLE customer_payments (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            vehicle_id INT DEFAULT NULL,
            total_sale_amount DECIMAL(12,2) NOT NULL,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
            amount_pending DECIMAL(12,2) NOT NULL DEFAULT 0,
            transaction_id CHAR(6) DEFAULT NULL,
            payment_mode VARCHAR(50) DEFAULT NULL,
            UNIQUE KEY uq_test_payment_vehicle (vehicle_id)
        ) ENGINE=InnoDB;
        CREATE TABLE transaction_id_registry (
            transaction_id CHAR(6) NOT NULL PRIMARY KEY,
            source_type VARCHAR(64) NOT NULL,
            source_id VARCHAR(64) NOT NULL,
            UNIQUE KEY uq_test_transaction_source (source_type, source_id)
        ) ENGINE=InnoDB;
    ");

    $migration = file_get_contents(__DIR__ . '/../migrations/customer_shared_transaction_allocations.sql');
    if ($migration === false) {
        throw new RuntimeException('Unable to read the shared transaction migration.');
    }
    executeSharedAllocationTestSql($conn, $migration);
    executeSharedAllocationTestSql($conn, "
        CREATE TABLE customer_payment_transactions (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            payment_id INT NOT NULL,
            customer_id INT NOT NULL,
            request_key VARCHAR(64) NOT NULL UNIQUE,
            amount DECIMAL(12,2) NOT NULL,
            payment_mode VARCHAR(50) NOT NULL,
            transaction_id CHAR(6) DEFAULT NULL,
            payment_date DATE NOT NULL,
            payment_status VARCHAR(30) NOT NULL,
            notes TEXT DEFAULT NULL,
            created_by_user_id INT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_test_payment_history_payment (payment_id, id),
            CONSTRAINT fk_test_payment_history_payment
                FOREIGN KEY (payment_id) REFERENCES customer_payments(id) ON DELETE CASCADE,
            CONSTRAINT fk_test_payment_history_customer
                FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
        ) ENGINE=InnoDB;
    ");
    $splitMigration = file_get_contents(__DIR__ . '/../migrations/customer_payment_transaction_allocations.sql');
    if ($splitMigration === false) {
        throw new RuntimeException('Unable to read the split transaction allocation migration.');
    }
    executeSharedAllocationTestSql($conn, $splitMigration);

    $conn->query('INSERT INTO users (id) VALUES (1)');
    $conn->query(
        "INSERT INTO customers (id, username, primary_mobile_no)
         VALUES (1, 'Same Name', '9876543210'), (3, 'Same Name', '9876543210')"
    );
    $payment1 = createSharedAllocationTestPayment($conn, 1, 7000);
    $payment2 = createSharedAllocationTestPayment($conn, 1, 7000);
    $payment3 = createSharedAllocationTestPayment($conn, 1, 7000);
    $payment4 = createSharedAllocationTestPayment($conn, 3, 7000);
    $payment5 = createSharedAllocationTestPayment($conn, 3, 7000);
    $payment6 = createSharedAllocationTestPayment($conn, 1, 7000);
    $payment7 = createSharedAllocationTestPayment($conn, 1, 7000);
    $payment8 = createSharedAllocationTestPayment($conn, 3, 7000);
    $payment9 = createSharedAllocationTestPayment($conn, 1, 2000);
    $payment10 = createSharedAllocationTestPayment($conn, 3, 2000);
    $payment11 = createSharedAllocationTestPayment($conn, 1, 2000);
    $payment12 = createSharedAllocationTestPayment($conn, 3, 2000);
    $payment13 = createSharedAllocationTestPayment($conn, 1, 2000);
    $payment14 = createSharedAllocationTestPayment($conn, 3, 2000);
    $payment15 = createSharedAllocationTestPayment($conn, 1, 2000);
    $payment16 = createSharedAllocationTestPayment($conn, 3, 2000);
    $payment17 = createSharedAllocationTestPayment($conn, 1, 2000);

    saveTestAllocation($conn, $payment1, 1, 'new', '982634', 10000, 5000);
    $part1History = $conn->prepare(
        'INSERT INTO customer_payment_transactions
            (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
             payment_date, payment_status)
         VALUES (?, 1, \'part1-history-982634\', 5000, \'UPI\', \'982634\', CURDATE(), \'Partially Paid\')'
    );
    $part1History->bind_param('i', $payment1);
    $part1History->execute();
    $part1HistoryId = (int) $part1History->insert_id;
    $part1History->close();
    $part1Allocation = saveCustomerPaymentTransactionAllocation(
        $conn,
        $part1HistoryId,
        $payment1,
        1,
        getSharedAllocationTestVehicleId($conn, $payment1),
        'existing',
        '982634',
        5000,
        'UPI',
        1
    );
    assertSharedAllocationTest(!empty($part1Allocation['part1_allocation']), 'Part 1 allocation was not recognized as the first transaction entry.');
    assertSharedAllocationTest(
        (int) $conn->query('SELECT COUNT(*) AS count FROM customer_payment_transaction_allocations')->fetch_assoc()['count'] === 0,
        'Part 1 allocation was duplicated in the split allocation table.'
    );
    echo "PASS: Payment Part 1 is recorded as the first entry without duplicating its allocation.\n";
    $firstTransactionCount = (int) $conn->query(
        "SELECT COUNT(*) AS count FROM customer_shared_payment_transactions WHERE transaction_id = '982634'"
    )->fetch_assoc()['count'];
    assertSharedAllocationTest($firstTransactionCount === 1, 'New transaction master was not created exactly once.');
    echo "PASS: First vehicle creates one ₹10,000 transaction and allocates ₹5,000.\n";

    $preview = getCustomerSharedTransactionPreview($conn, '982634');
    assertSharedAllocationTest(
        abs((float) $preview['original_amount'] - 10000) < 0.001
            && abs((float) $preview['already_allocated'] - 5000) < 0.001
            && abs((float) $preview['available_balance'] - 5000) < 0.001
            && $preview['ownership_pending'] === true,
        'Draft preview did not report the transaction balance correctly: ' . json_encode($preview)
    );
    $previewAllocationCount = (int) $conn->query(
        "SELECT COUNT(*) AS count FROM customer_payment_allocations
         WHERE shared_transaction_id = (
             SELECT id FROM customer_shared_payment_transactions WHERE transaction_id = '982634'
         ) AND status = 'Active'"
    )->fetch_assoc()['count'];
    assertSharedAllocationTest($previewAllocationCount === 1, 'Preview created a vehicle allocation.');
    echo "PASS: Draft preview is read-only and reports the remaining transaction balance.\n";

    try {
        saveTestAllocation($conn, $payment3, -90, 'existing', '982634', 10000, 1);
        throw new RuntimeException('A temporary draft ID was accepted as a customer ID.');
    } catch (InvalidArgumentException $error) {
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'does not belong') !== false,
            'A temporary draft ID failed for an unexpected reason.'
        );
    }
    echo "PASS: A temporary negative draft ID cannot authorize a vehicle allocation.\n";

    saveTestAllocation($conn, $payment2, 1, 'existing', '982634', 10000, 5000);
    $allocationCount = (int) $conn->query(
        "SELECT COUNT(*) AS count FROM customer_payment_allocations
         WHERE shared_transaction_id = (
             SELECT id FROM customer_shared_payment_transactions WHERE transaction_id = '982634'
         ) AND status = 'Active'"
    )->fetch_assoc()['count'];
    $transactionCount = (int) $conn->query(
        "SELECT COUNT(*) AS count FROM customer_shared_payment_transactions WHERE transaction_id = '982634'"
    )->fetch_assoc()['count'];
    assertSharedAllocationTest($allocationCount === 2 && $transactionCount === 1, 'Second vehicle duplicated or failed to allocate the transaction.');
    echo "PASS: Second vehicle allocates the remaining ₹5,000 without creating another transaction.\n";

    saveTestSplitAllocation($conn, $payment9, 1, 'new', '982640', 1000, 'UPI', 'split-test-982640');
    saveTestSplitAllocation($conn, $payment9, 1, 'new', '982641', 1000, 'Card', 'split-test-982641');
    $twoNewEntryTotals = $conn->query(
        'SELECT COUNT(*) AS entry_count, SUM(amount) AS paid_total
         FROM customer_payment_transactions WHERE payment_id = ' . (int) $payment9
    )->fetch_assoc();
    $twoNewAllocationCount = (int) $conn->query(
        'SELECT COUNT(*) AS count FROM customer_payment_transaction_allocations WHERE payment_id = ' . (int) $payment9
    )->fetch_assoc()['count'];
    $twoEntryAmounts = [
        ['amount' => 1000],
        ['amount' => 1000]
    ];
    $combinedPaidCents = sumCustomerPaymentEntryAmounts($twoEntryAmounts);
    $combinedPending = max(0, 200000 - $combinedPaidCents) / 100;
    assertSharedAllocationTest(
        (int) $twoNewEntryTotals['entry_count'] === 2
            && abs((float) $twoNewEntryTotals['paid_total'] - 2000) < 0.001
            && $twoNewAllocationCount === 2
            && abs($combinedPaidCents / 100 - 2000) < 0.001
            && abs($combinedPending) < 0.001,
        'Two new transaction entries were not recorded and allocated independently: '
            . json_encode([
                'entries' => $twoNewEntryTotals,
                'allocations' => $twoNewAllocationCount,
                'paid_cents' => $combinedPaidCents,
                'pending' => $combinedPending
            ])
    );
    echo "PASS: One vehicle records two new transaction IDs and two separate allocations totalling ₹2,000.\n";

    saveTestSplitAllocation(
        $conn,
        $payment17,
        1,
        'new',
        '982646',
        1000,
        'UPI',
        'split-original-amount-982646',
        2000
    );
    $partialOriginalTransaction = getCustomerSharedTransactionDetails($conn, '982646', 1);
    assertSharedAllocationTest(
        abs((float) $partialOriginalTransaction['original_amount'] - 2000) < 0.001
            && abs((float) $partialOriginalTransaction['already_allocated'] - 1000) < 0.001
            && abs((float) $partialOriginalTransaction['available_balance'] - 1000) < 0.001,
        'A split allocation did not preserve the larger original transaction amount.'
    );
    echo "PASS: A new split allocation can reserve less than the transaction's original amount.\n";

    saveTestAllocation($conn, $payment11, 1, 'new', '982642', 2000, 500);
    saveTestSplitAllocation($conn, $payment12, 3, 'existing', '982642', 1000, 'UPI', 'split-existing-982642');
    saveTestSplitAllocation($conn, $payment12, 3, 'new', '982643', 1000, 'Card', 'split-new-982643');
    $mixedEntryTotals = $conn->query(
        'SELECT COUNT(*) AS entry_count, SUM(amount) AS paid_total
         FROM customer_payment_transactions WHERE payment_id = ' . (int) $payment12
    )->fetch_assoc();
    assertSharedAllocationTest(
        (int) $mixedEntryTotals['entry_count'] === 2
            && abs((float) $mixedEntryTotals['paid_total'] - 2000) < 0.001
            && abs((float) getCustomerSharedTransactionDetails($conn, '982642', 3)['available_balance'] - 500) < 0.001,
        'Mixed existing/new transaction entries did not preserve the global remaining balance.'
    );
    echo "PASS: One existing and one new transaction entry combine to ₹2,000 while retaining global balance.\n";

    saveTestAllocation($conn, $payment13, 1, 'new', '982644', 1000, 500);
    saveTestSplitAllocation($conn, $payment14, 3, 'existing', '982644', 500, 'UPI', 'split-exhaust-982644');
    try {
        saveTestSplitAllocation($conn, $payment15, 1, 'existing', '982644', 1, 'UPI', 'split-exhausted-982644');
        throw new RuntimeException('A split entry was accepted after transaction balance exhaustion.');
    } catch (DomainException $error) {
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'Insufficient transaction balance') !== false,
            'An exhausted split transaction failed for an unexpected reason.'
        );
    }
    echo "PASS: Split transaction reuse is rejected after its global balance reaches zero.\n";

    try {
        saveTestAllocation($conn, $payment3, 1, 'existing', '982634', 10000, 1);
        throw new RuntimeException('An allocation after the balance reached zero was accepted.');
    } catch (DomainException $error) {
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'Insufficient transaction balance') !== false,
            'The exhausted transaction failed for an unexpected reason.'
        );
    }
    echo "PASS: Third vehicle is rejected after the transaction balance reaches zero.\n";

    saveTestAllocation($conn, $payment6, 1, 'new', '982635', 1000, 500);
    $crossCustomerDetails = getCustomerSharedTransactionDetails($conn, '982635', 3);
    assertSharedAllocationTest(
        abs((float) $crossCustomerDetails['original_amount'] - 1000) < 0.001
            && abs((float) $crossCustomerDetails['already_allocated'] - 500) < 0.001
            && abs((float) $crossCustomerDetails['available_balance'] - 500) < 0.001,
        'Cross-customer lookup did not report the global transaction balance.'
    );
    saveTestAllocation($conn, $payment4, 3, 'existing', '982635', 1000, 500);
    $crossCustomerSummary = $conn->query(
        "SELECT COUNT(*) AS allocation_count,
                SUM(allocation.allocated_amount) AS allocated_total,
                COUNT(DISTINCT allocation.customer_id) AS customer_count
         FROM customer_payment_allocations allocation
         INNER JOIN customer_shared_payment_transactions transaction_record
             ON transaction_record.id = allocation.shared_transaction_id
         WHERE transaction_record.transaction_id = '982635'
           AND allocation.status = 'Active'"
    )->fetch_assoc();
    assertSharedAllocationTest(
        (int) $crossCustomerSummary['allocation_count'] === 2
            && abs((float) $crossCustomerSummary['allocated_total'] - 1000) < 0.001
            && (int) $crossCustomerSummary['customer_count'] === 2,
        'Cross-customer allocation did not preserve both customer references.'
    );
    $crossCustomerMasterCount = (int) $conn->query(
        "SELECT COUNT(*) AS count FROM customer_shared_payment_transactions WHERE transaction_id = '982635'"
    )->fetch_assoc()['count'];
    assertSharedAllocationTest($crossCustomerMasterCount === 1, 'Reusing a transaction created a duplicate master record.');
    echo "PASS: Customer B reuses Customer A's transaction; global balance and both customer references are preserved.\n";

    try {
        saveTestAllocation($conn, $payment5, 3, 'existing', '982635', 1000, 1);
        throw new RuntimeException('An allocation after the global balance reached zero was accepted.');
    } catch (DomainException $error) {
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'Insufficient transaction balance') !== false,
            'The exhausted cross-customer transaction failed for an unexpected reason.'
        );
    }
    echo "PASS: Cross-customer reuse is rejected with an insufficient-balance message after exhaustion.\n";

    try {
        saveTestAllocation($conn, $payment3, 1, 'existing', '982634', 10001, 1);
        throw new RuntimeException('An existing transaction amount was changed.');
    } catch (InvalidArgumentException $error) {
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'cannot be changed') !== false,
            'The changed original amount failed for an unexpected reason.'
        );
    }

    try {
        saveTestAllocation($conn, $payment3, 1, 'new', '982637', 10000, 7001);
        throw new RuntimeException('Vehicle allocation exceeded its sale amount.');
    } catch (DomainException $error) {
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'vehicle sale amount') !== false,
            'The excessive vehicle allocation failed for an unexpected reason.'
        );
    }
    echo "PASS: Existing original amounts are immutable and allocations cannot exceed vehicle sale amount.\n";

    saveTestAllocation($conn, $payment6, 1, 'new', '982636', 1000, 500);
    $conn->begin_transaction();
    $firstConcurrentResult = saveCustomerSharedPaymentAllocation(
        $conn,
        $payment7,
        1,
        getSharedAllocationTestVehicleId($conn, $payment7),
        'existing',
        '982636',
        1000,
        500,
        'UPI',
        1
    );
    assertSharedAllocationTest($firstConcurrentResult !== null, 'First concurrent allocation did not prepare successfully.');

    $concurrentConn = new mysqli($host, $username, $password, $schemaName);
    if ($concurrentConn->connect_error) {
        throw new RuntimeException('Unable to open the second concurrent test connection.');
    }
    $concurrentConn->set_charset('utf8mb4');
    $concurrentConn->begin_transaction();
    $paymentLock = $concurrentConn->prepare('SELECT id FROM customer_payments WHERE id = ? FOR UPDATE');
    if (!$paymentLock) {
        throw new RuntimeException('Unable to prepare the concurrent vehicle payment lock.');
    }
    $paymentLock->bind_param('i', $payment8);
    if (!$paymentLock->execute()) {
        throw new RuntimeException('Unable to lock the concurrent vehicle payment.');
    }
    $paymentLock->close();

    $transactionLock = $concurrentConn->query(
        "SELECT id FROM customer_shared_payment_transactions
         WHERE transaction_id = '982636' FOR UPDATE",
        MYSQLI_ASYNC
    );
    if (!$transactionLock) {
        throw new RuntimeException('Unable to queue the concurrent shared transaction lock.');
    }
    $conn->commit();

    $read = [$concurrentConn];
    $errors = [];
    $reject = [];
    if (mysqli_poll($read, $errors, $reject, 5) <= 0) {
        throw new RuntimeException('Timed out waiting for the concurrent transaction lock.');
    }
    $lockedTransaction = $concurrentConn->reap_async_query();
    if (!$lockedTransaction) {
        throw new RuntimeException('Unable to acquire the concurrent shared transaction lock.');
    }
    $lockedTransaction->free();

    try {
        saveCustomerSharedPaymentAllocation(
            $concurrentConn,
            $payment8,
            3,
            getSharedAllocationTestVehicleId($concurrentConn, $payment8),
            'existing',
            '982636',
            1000,
            500,
            'UPI',
            1
        );
        throw new RuntimeException('Concurrent allocation exceeded the remaining balance.');
    } catch (DomainException $error) {
        $concurrentConn->rollback();
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'Insufficient transaction balance') !== false,
            'The concurrent request failed for an unexpected reason: ' . $error->getMessage()
        );
    }
    $conn->begin_transaction();
    $concurrentTotal = (float) $conn->query(
        "SELECT SUM(allocated_amount) AS total
         FROM customer_payment_allocations allocation
         INNER JOIN customer_shared_payment_transactions transaction_record
             ON transaction_record.id = allocation.shared_transaction_id
         WHERE transaction_record.transaction_id = '982636'
           AND allocation.status = 'Active'"
    )->fetch_assoc()['total'];
    $conn->commit();
    assertSharedAllocationTest($concurrentTotal === 1000.0, 'Concurrent allocation total exceeded the original transaction amount.');
    echo "PASS: Concurrent requests serialize; only the remaining balance is allocated.\n";

    saveTestAllocation($conn, $payment16, 3, 'new', '982645', 2000, 1000);
    $conn->begin_transaction();
    $firstSplitHistory = $conn->prepare(
        'INSERT INTO customer_payment_transactions
            (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
             payment_date, payment_status)
         VALUES (?, 1, \'split-concurrent-first\', 1000, \'UPI\', \'982645\', CURDATE(), \'Paid\')'
    );
    $firstSplitHistory->bind_param('i', $payment15);
    $firstSplitHistory->execute();
    $firstSplitHistoryId = (int) $firstSplitHistory->insert_id;
    $firstSplitHistory->close();
    saveCustomerPaymentTransactionAllocation(
        $conn,
        $firstSplitHistoryId,
        $payment15,
        1,
        getSharedAllocationTestVehicleId($conn, $payment15),
        'existing',
        '982645',
        1000,
        'UPI',
        1
    );

    $concurrentConn->begin_transaction();
    $secondSplitHistory = $concurrentConn->prepare(
        'INSERT INTO customer_payment_transactions
            (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
             payment_date, payment_status)
         VALUES (?, 3, \'split-concurrent-second\', 1, \'UPI\', \'982645\', CURDATE(), \'Partially Paid\')'
    );
    $secondSplitHistory->bind_param('i', $payment14);
    $secondSplitHistory->execute();
    $secondSplitHistoryId = (int) $secondSplitHistory->insert_id;
    $secondSplitHistory->close();
    $splitTransactionLock = $concurrentConn->query(
        "SELECT id FROM customer_shared_payment_transactions
         WHERE transaction_id = '982645' FOR UPDATE",
        MYSQLI_ASYNC
    );
    if (!$splitTransactionLock) {
        throw new RuntimeException('Unable to queue the concurrent split transaction lock.');
    }
    $conn->commit();
    $read = [$concurrentConn];
    $errors = [];
    $reject = [];
    if (mysqli_poll($read, $errors, $reject, 5) <= 0) {
        throw new RuntimeException('Timed out waiting for the concurrent split transaction lock.');
    }
    $lockedSplitTransaction = $concurrentConn->reap_async_query();
    if (!$lockedSplitTransaction) {
        throw new RuntimeException('Unable to acquire the concurrent split transaction lock.');
    }
    $lockedSplitTransaction->free();
    try {
        saveCustomerPaymentTransactionAllocation(
            $concurrentConn,
            $secondSplitHistoryId,
            $payment14,
            3,
            getSharedAllocationTestVehicleId($concurrentConn, $payment14),
            'existing',
            '982645',
            1,
            'UPI',
            1
        );
        throw new RuntimeException('A concurrent split allocation exceeded the remaining balance.');
    } catch (DomainException $error) {
        $concurrentConn->rollback();
        assertSharedAllocationTest(
            strpos($error->getMessage(), 'Insufficient transaction balance') !== false,
            'The concurrent split request failed for an unexpected reason: ' . $error->getMessage()
        );
    }
    $splitConcurrentTotal = (float) $conn->query(
        "SELECT SUM(allocated_amount) AS total
         FROM customer_payment_allocations
         WHERE shared_transaction_id = (
             SELECT id FROM customer_shared_payment_transactions WHERE transaction_id = '982645'
         )
         AND status = 'Active'"
    )->fetch_assoc()['total'] + (float) $conn->query(
        "SELECT SUM(allocated_amount) AS total
         FROM customer_payment_transaction_allocations
         WHERE shared_transaction_id = (
             SELECT id FROM customer_shared_payment_transactions WHERE transaction_id = '982645'
         )
         AND status = 'Active'"
    )->fetch_assoc()['total'];
    assertSharedAllocationTest($splitConcurrentTotal === 2000.0, 'Concurrent split allocation total exceeded the original transaction amount.');
    echo "PASS: Concurrent split allocations serialize and cannot exceed the global balance.\n";
} finally {
    if ($conn instanceof mysqli) {
        if (!$conn->connect_error) {
            $conn->rollback();
            $conn->close();
        }
    }
    if ($concurrentConn instanceof mysqli) {
        if (!$concurrentConn->connect_error) {
            $concurrentConn->rollback();
            $concurrentConn->close();
        }
    }
    if ($schemaCreated) {
        $admin->query('DROP DATABASE `' . $schemaName . '`');
    }
    $admin->close();
}

?>
