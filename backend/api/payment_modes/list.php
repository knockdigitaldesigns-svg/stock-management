<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

$activeOnly = (string) ($_GET['active_only'] ?? '') === '1';
if ($activeOnly) {
    requireAnyPermission([
        'payment_modes.view',
        'customers.view',
        'customers.add',
        'customers.edit',
        'customer_renewals.view',
        'customer_renewals.renew',
        'stock.view',
        'stock.update',
        'dealers.view',
        'dealers.add',
        'dealers.edit',
        'technicians.view',
        'technicians.add',
        'technicians.edit',
        'courier.view',
        'courier.add',
        'courier.edit',
        'cash_collections.settle',
        'dealer_sim_activation.view',
        'dealer_sim_activation.activate'
    ]);
} else {
    requirePermission('payment_modes.view');
}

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
