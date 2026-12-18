<?php

require_once __DIR__ . '/../api/renewals/common.php';

function assertRenewalVerificationTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$host = getenv('RENEWAL_PAYMENT_TEST_DB_HOST') ?: 'localhost';
$username = getenv('RENEWAL_PAYMENT_TEST_DB_USER') ?: 'root';
$password = getenv('RENEWAL_PAYMENT_TEST_DB_PASSWORD') ?: '';
$admin = new mysqli($host, $username, $password);
if ($admin->connect_error) {
    throw new RuntimeException('Unable to connect to the configured test database server.');
}

$schemaName = 'stock_management_test_renewal_verification_' . bin2hex(random_bytes(5));
$schemaCreated = false;
$conn = null;

try {
    if (!$admin->query(
        'CREATE DATABASE `' . $schemaName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    )) {
        throw new RuntimeException('Unable to create a disposable renewal verification test database.');
    }
    $schemaCreated = true;
    $conn = new mysqli($host, $username, $password, $schemaName);
    if ($conn->connect_error) {
        throw new RuntimeException('Unable to connect to the disposable renewal verification test database.');
    }
    $conn->set_charset('utf8mb4');
    if (!$conn->query(
        "CREATE TABLE customer_renewals (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            sim_status VARCHAR(30) NOT NULL
        ) ENGINE=InnoDB"
    )) {
        throw new RuntimeException('Unable to create the renewal verification test fixture.');
    }
    if (!$conn->query("INSERT INTO customer_renewals (sim_status) VALUES ('Active')")) {
        throw new RuntimeException('Unable to seed the renewal verification test fixture.');
    }
    $migration = file_get_contents(__DIR__ . '/../migrations/renewal_action_verification.sql');
    if ($migration === false || !$conn->query($migration)) {
        throw new RuntimeException('Unable to apply the renewal verification migration.');
    }
    ensureRenewalVerificationTable($conn);

    $requestId = submitRenewalVerificationRequest(
        $conn,
        1,
        7,
        'action',
        'Renew SIM',
        ['renewal_id' => 1, 'action_type' => 'Renew SIM', 'validity_months' => 12]
    );
    $renewal = $conn->query('SELECT sim_status FROM customer_renewals WHERE id = 1')->fetch_assoc();
    $request = $conn->query(
        'SELECT status, payload FROM renewal_action_verification_requests WHERE id = ' . $requestId
    )->fetch_assoc();
    assertRenewalVerificationTest(
        $renewal['sim_status'] === 'Active'
            && $request['status'] === 'Pending Verification'
            && json_decode($request['payload'], true)['validity_months'] === 12,
        'A submitted renewal action was not kept pending without applying its requested changes.'
    );

    try {
        submitRenewalVerificationRequest(
            $conn,
            1,
            7,
            'action',
            'Deactivate SIM',
            ['renewal_id' => 1, 'action_type' => 'Deactivate SIM']
        );
        throw new RuntimeException('A second pending request for the same renewal was accepted.');
    } catch (RuntimeException $error) {
        assertRenewalVerificationTest(
            strpos($error->getMessage(), 'already pending') !== false,
            'A duplicate pending renewal request failed with an unexpected error.'
        );
    }

    $conn->begin_transaction();
    approveRenewalVerificationRequest($conn, $requestId, 9);
    $conn->commit();
    $approved = $conn->query(
        'SELECT status, reviewer_user_id FROM renewal_action_verification_requests WHERE id = ' . $requestId
    )->fetch_assoc();
    assertRenewalVerificationTest(
        $approved['status'] === 'Approved' && (int)$approved['reviewer_user_id'] === 9,
        'Approving a pending renewal verification did not record its reviewer.'
    );

    echo "PASS: Renewal changes remain pending until reviewer approval.\n";
    echo "PASS: A renewal cannot receive conflicting requests while one is pending.\n";
} finally {
    if ($conn instanceof mysqli) {
        $conn->close();
    }
    if ($schemaCreated) {
        $admin->query('DROP DATABASE IF EXISTS `' . $schemaName . '`');
    }
    $admin->close();
}
