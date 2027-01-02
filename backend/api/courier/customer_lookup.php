<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

requireAnyPermission(['courier.add', 'courier.edit', 'courier.approve']);

$search = trim((string) ($_GET['search'] ?? ''));
$customerId = (int) ($_GET['customer_id'] ?? 0);

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    if ($customerId > 0) {
        $customerStmt = $conn->prepare(
            'SELECT id, platform_id, username, primary_mobile_no AS mobile_no,
                    secondary_mobile_no, email, location, pincode, status
             FROM customers
             WHERE id = ?
             LIMIT 1'
        );
        $customerStmt->bind_param('i', $customerId);
        $customerStmt->execute();
        $customer = $customerStmt->get_result()->fetch_assoc();
        $customerStmt->close();

        if (!$customer) {
            throw new InvalidArgumentException('Customer not found.');
        }

        $vehicleStmt = $conn->prepare(
            'SELECT id, vehicle_no, vehicle_type_id, imei_no, sim_no_1,
                    sim_no_2, device_model_id, validity_months
             FROM customer_vehicle_details
             WHERE customer_id = ?
             ORDER BY id ASC'
        );
        $vehicleStmt->bind_param('i', $customerId);
        $vehicleStmt->execute();
        $vehicles = $vehicleStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $vehicleStmt->close();

        $conn->close();
        sendResponse(true, 'Customer details fetched.', [
            'customer' => $customer,
            'vehicles' => $vehicles
        ]);
    }

    if ($search === '') {
        $conn->close();
        sendResponse(true, 'Enter a customer search.', ['customers' => []]);
    }

    $isMobileSearch = preg_match('/^\d+$/', $search) === 1;
    if ($isMobileSearch && strlen($search) !== 10) {
        $conn->close();
        sendResponse(true, 'Enter the full 10-digit mobile number.', ['customers' => []]);
    }
    if ($isMobileSearch) {
        $customerStmt = $conn->prepare(
            'SELECT id, platform_id, username, primary_mobile_no AS mobile_no,
                    secondary_mobile_no, email, location, pincode, status
             FROM customers
             WHERE primary_mobile_no = ?
                OR secondary_mobile_no = ?
             ORDER BY username ASC
             LIMIT 20'
        );
        $customerStmt->bind_param('ss', $search, $search);
    } else {
        $like = '%' . $search . '%';
        $customerStmt = $conn->prepare(
            'SELECT id, platform_id, username, primary_mobile_no AS mobile_no,
                    secondary_mobile_no, email, location, pincode, status
             FROM customers
             WHERE username LIKE ?
             ORDER BY username ASC
             LIMIT 20'
        );
        $customerStmt->bind_param('s', $like);
    }
    $customerStmt->execute();
    $customers = $customerStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $customerStmt->close();

    $conn->close();
    sendResponse(true, 'Customer search completed.', ['customers' => $customers]);
} catch (Throwable $error) {
    $conn->close();
    sendResponse(
        false,
        $error instanceof InvalidArgumentException ? $error->getMessage() : 'Unable to load customer lookup.',
        [],
        [],
        $error instanceof InvalidArgumentException ? 404 : 500
    );
}
