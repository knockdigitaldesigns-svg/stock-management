<?php
require_once __DIR__ . '/../config/database.php';

function getPaymentModes($connection = null, bool $activeOnly = false) {
    static $cachedModes = [];
    if (array_key_exists($activeOnly, $cachedModes)) {
        return $cachedModes[$activeOnly];
    }

    $defaultModes = [
        'ET Gpay',
        'ET Phonepe',
        'ET Paytm',
        'ET Account',
        '8002 Gpay',
        '8002 Phonepe',
        '8002 Paytm',
        'Wati Gpay',
        'Wati Phonepe',
        'Wati Paytm',
        'PG Gateway',
        'Cash'
    ];

    $ownsConnection = $connection === null;
    $conn = $connection;
    if ($ownsConnection) {
        $conn = (new Database())->getConnection();
    }

    if (!$conn) {
        error_log('Unable to load payment modes because the database connection failed.');
        return $defaultModes;
    }

    $query = 'SELECT mode_name FROM payment_modes';
    if ($activeOnly) {
        $query .= " WHERE status = 'Active'";
    }
    $query .= ' ORDER BY mode_name ASC, id ASC';
    $result = $conn->query($query);
    if (!$result) {
        error_log('Unable to load saved payment modes: ' . $conn->error);
        if ($ownsConnection) {
            $conn->close();
        }
        return $defaultModes;
    }

    $savedModes = [];
    while ($row = $result->fetch_assoc()) {
        $mode = trim((string) ($row['mode_name'] ?? ''));
        if ($mode !== '') {
            $savedModes[] = $mode;
        }
    }

    if ($ownsConnection) {
        $conn->close();
    }
    $cachedModes[$activeOnly] = $savedModes || $activeOnly
        ? array_values(array_unique($savedModes))
        : $defaultModes;
    return $cachedModes[$activeOnly];
}
?>
