<?php

require_once __DIR__ . '/../utils/renewal_payments.php';
require_once __DIR__ . '/../utils/renewal_undo.php';

function assertRenewalPaymentTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function executeRenewalPaymentTestSql(mysqli $conn, string $sql): void
{
    if (!$conn->multi_query($sql)) {
        throw new RuntimeException('Unable to prepare renewal payment test schema: ' . $conn->error);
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
            throw new RuntimeException('Unable to create renewal payment test schema: ' . $conn->error);
        }
    } while (true);
}

function createRenewalPaymentTestHistory(mysqli $conn): int
{
    if (!$conn->query("INSERT INTO renewal_history (action_type) VALUES ('Renew SIM')")) {
        throw new RuntimeException('Unable to create test renewal history.');
    }
    return (int) $conn->insert_id;
}

$host = getenv('RENEWAL_PAYMENT_TEST_DB_HOST') ?: 'localhost';
$username = getenv('RENEWAL_PAYMENT_TEST_DB_USER') ?: 'root';
$password = getenv('RENEWAL_PAYMENT_TEST_DB_PASSWORD') ?: '';
$admin = new mysqli($host, $username, $password);
if ($admin->connect_error) {
    throw new RuntimeException('Unable to connect to the configured test database server.');
}

$schemaName = 'stock_management_test_renewal_payments_' . bin2hex(random_bytes(5));
$schemaCreated = false;
$conn = null;

try {
    if (!$admin->query(
        'CREATE DATABASE `' . $schemaName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    )) {
        throw new RuntimeException('Unable to create a disposable renewal payment test database: ' . $admin->error);
    }
    $schemaCreated = true;
    $conn = new mysqli($host, $username, $password, $schemaName);
    if ($conn->connect_error) {
        throw new RuntimeException('Unable to connect to the disposable renewal payment test database.');
    }
    $conn->set_charset('utf8mb4');
    executeRenewalPaymentTestSql($conn, "
        CREATE TABLE users (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB;
        CREATE TABLE customers (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB;
        CREATE TABLE renewal_history (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            action_type VARCHAR(50) NOT NULL,
            previous_state_json LONGTEXT DEFAULT NULL,
            result_state_json LONGTEXT DEFAULT NULL,
            undone_at DATETIME DEFAULT NULL,
            undone_by INT DEFAULT NULL,
            undo_reason VARCHAR(500) DEFAULT NULL
        ) ENGINE=InnoDB;
        CREATE TABLE transaction_id_registry (
            transaction_id CHAR(6) NOT NULL PRIMARY KEY,
            source_type VARCHAR(64) NOT NULL,
            source_id VARCHAR(64) NOT NULL,
            UNIQUE KEY uq_test_transaction_source (source_type, source_id)
        ) ENGINE=InnoDB;
        CREATE TABLE renewal_shared_transactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            transaction_id CHAR(6) NOT NULL,
            original_amount DECIMAL(12,2) NOT NULL,
            payment_mode VARCHAR(50) NOT NULL,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_renewal_shared_transaction_id (transaction_id),
            CONSTRAINT fk_renewal_shared_transaction_user
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB;
        INSERT INTO users (id) VALUES (1);
        INSERT INTO customers (id) VALUES (1), (2);
    ");
    $migration = file_get_contents(__DIR__ . '/../migrations/renewal_payment_entries.sql');
    if ($migration === false) {
        throw new RuntimeException('Unable to read the renewal payment migration.');
    }
    executeRenewalPaymentTestSql($conn, $migration);
    ensureRenewalPaymentTables($conn);
    $customerColumn = $conn->query("SHOW COLUMNS FROM renewal_shared_transactions LIKE 'customer_id'");
    assertRenewalPaymentTest(
        $customerColumn && $customerColumn->num_rows === 1,
        'The existing shared transaction table was not upgraded with customer scope.'
    );

    $firstHistoryId = createRenewalPaymentTestHistory($conn);
    $conn->begin_transaction();
    saveRenewalPaymentEntries($conn, $firstHistoryId, [[
        'transaction_type' => 'shared_new',
        'transaction_id' => '410001',
        'original_transaction_amount' => 100,
        'amount' => 60,
        'payment_mode' => 'UPI',
        'payment_date' => '2026-12-18'
    ]], 1, 1);
    $conn->commit();

    $duplicateSharedHistoryId = createRenewalPaymentTestHistory($conn);
    $conn->begin_transaction();
    try {
        saveRenewalPaymentEntries($conn, $duplicateSharedHistoryId, [[
            'transaction_type' => 'shared_new',
            'transaction_id' => '410001',
            'original_transaction_amount' => 100,
            'amount' => 40,
            'payment_mode' => 'UPI',
            'payment_date' => '2026-12-18'
        ]], 1, 1);
        throw new RuntimeException('An existing shared renewal transaction was accepted as new.');
    } catch (InvalidArgumentException $error) {
        $conn->rollback();
        assertRenewalPaymentTest(
            strpos($error->getMessage(), 'Select Existing Transaction') !== false,
            'An existing shared transaction did not return an actionable error.'
        );
    }

    $secondHistoryId = createRenewalPaymentTestHistory($conn);
    $conn->begin_transaction();
    saveRenewalPaymentEntries($conn, $secondHistoryId, [[
        'transaction_type' => 'shared_existing',
        'transaction_id' => '410001',
        'amount' => 40,
        'payment_mode' => 'UPI',
        'payment_date' => '2026-12-18'
    ]], 1, 1);
    $conn->commit();
    assertRenewalPaymentTest(
        renewalSharedTransactionBalance($conn, 1) === 10000,
        'A shared transaction did not exhaust its available balance across two renewals.'
    );

    $conn->begin_transaction();
    try {
        saveRenewalPaymentEntries($conn, createRenewalPaymentTestHistory($conn), [[
            'transaction_type' => 'shared_existing',
            'transaction_id' => '410001',
            'amount' => 1,
            'payment_mode' => 'UPI',
            'payment_date' => '2026-12-18'
        ]], 1, 1);
        throw new RuntimeException('An over-allocation of a shared renewal transaction was accepted.');
    } catch (InvalidArgumentException $error) {
        $conn->rollback();
        assertRenewalPaymentTest(
            strpos($error->getMessage(), 'remaining transaction balance') !== false,
            'An exhausted shared transaction failed with an unexpected error.'
        );
    }

    $markUndone = $conn->prepare('UPDATE renewal_history SET undone_at = CURRENT_TIMESTAMP WHERE id = ?');
    $markUndone->bind_param('i', $secondHistoryId);
    $markUndone->execute();
    $markUndone->close();
    assertRenewalPaymentTest(
        renewalSharedTransactionBalance($conn, 1) === 6000,
        'Undoing a renewal did not release its shared transaction allocation.'
    );

    $splitHistoryId = createRenewalPaymentTestHistory($conn);
    $conn->begin_transaction();
    saveRenewalPaymentEntries($conn, $splitHistoryId, [
        [
            'transaction_type' => 'new',
            'transaction_id' => '410002',
            'amount' => 12,
            'payment_mode' => 'UPI',
            'payment_date' => '2026-12-18'
        ],
        [
            'transaction_type' => 'new',
            'transaction_id' => '410003',
            'amount' => 8,
            'payment_mode' => 'Card',
            'payment_date' => '2026-12-18'
        ]
    ], 1, 1);
    $conn->commit();
    $entries = $conn->query(
        'SELECT COUNT(*) AS entry_count, SUM(amount) AS paid_total
         FROM renewal_payment_entries WHERE history_id = ' . $splitHistoryId
    )->fetch_assoc();
    assertRenewalPaymentTest(
        (int) $entries['entry_count'] === 2 && abs((float) $entries['paid_total'] - 20) < 0.001,
        'Multiple transaction IDs were not stored as separate payment entries for one renewal.'
    );

    $crossCustomerFirstHistoryId = createRenewalPaymentTestHistory($conn);
    $conn->begin_transaction();
    saveRenewalPaymentEntries($conn, $crossCustomerFirstHistoryId, [[
        'transaction_type' => 'shared_new',
        'transaction_id' => '410004',
        'original_transaction_amount' => 50,
        'amount' => 20,
        'payment_mode' => 'UPI',
        'payment_date' => '2026-12-18'
    ]], 1, 1);
    $conn->commit();
    $crossCustomerSecondHistoryId = createRenewalPaymentTestHistory($conn);
    $conn->begin_transaction();
    saveRenewalPaymentEntries($conn, $crossCustomerSecondHistoryId, [[
        'transaction_type' => 'shared_existing',
        'transaction_id' => '410004',
        'amount' => 30,
        'payment_mode' => 'UPI',
        'payment_date' => '2026-12-18'
    ]], 1, 2);
    $conn->commit();
    $crossCustomerTransaction = renewalSharedTransactionDetails($conn, '410004');
    assertRenewalPaymentTest(
        $crossCustomerTransaction !== null
            && renewalSharedTransactionBalance($conn, $crossCustomerTransaction['id']) === 5000,
        'A shared transaction was not reused across customers against its remaining balance.'
    );

    echo "PASS: Shared renewal allocations enforce remaining balance, release on undo, and support cross-customer reuse.\n";
    echo "PASS: One renewal can store multiple independent transaction entries.\n";
} finally {
    if ($conn instanceof mysqli) {
        $conn->close();
    }
    if ($schemaCreated) {
        $admin->query('DROP DATABASE IF EXISTS `' . $schemaName . '`');
    }
    $admin->close();
}
