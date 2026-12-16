<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

authenticate();

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$result = $conn->query(
    'SELECT id, mode_name, status, created_at, updated_at
     FROM payment_modes
     ORDER BY mode_name ASC, id ASC'
);
if (!$result) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to fetch payment modes: ' . $error, [], [], 500);
}

$paymentModes = [];
while ($row = $result->fetch_assoc()) {
    $paymentModes[] = $row;
}

$activeOnly = (string) ($_GET['active_only'] ?? '') === '1';
if ($activeOnly) {
    $paymentModes = array_values(array_filter(
        $paymentModes,
        static function ($paymentMode) {
            return ($paymentMode['status'] ?? '') === 'Active';
        }
    ));
}

$conn->close();
sendResponse(true, 'Payment modes fetched successfully.', ['payment_modes' => $paymentModes]);
