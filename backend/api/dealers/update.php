<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/date.php';
require_once '../../utils/validation.php';
require_once '../../utils/dealer_validation.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

$currentUser = authenticate();
requirePermission('dealers.edit');

$data = json_decode(file_get_contents('php://input'), true);

if (!$data || !isset($data['id'])) {
    sendResponse(false, 'Dealer ID is required', [], [], 400);
}

$id = (int) $data['id'];
$validation = validateDealerFields($data);
if (!empty($validation['errors'])) {
    sendResponse(false, $validation['errors'][0], ['errors' => $validation['errors']], [], 400);
}

$validData = $validation['data'];
$requestedStatus = array_key_exists('status', $data)
    ? strtolower(trim((string) $data['status']))
    : null;
if ($requestedStatus !== null && !in_array($requestedStatus, ['active', 'inactive'], true)) {
    sendResponse(false, 'Dealer status must be Active or Inactive.', [], [], 400);
}

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, 'Database connection failed', [], [], 500);
}

$dbErrors = checkDealerDuplicatesInDb($conn, $validData['dealer_name'], $validData['mobile_no'], $id);
if (!empty($dbErrors)) {
    $conn->close();
    sendResponse(false, $dbErrors[0], ['errors' => $dbErrors], [], 400);
}

$oldStmt = $conn->prepare(
    'SELECT dealer_name, mobile_no, alternate_mobile_no, location,
            delivery_address_line1, delivery_address_line2, delivery_city,
            delivery_district, delivery_state, delivery_pincode,
            installation_service_areas, enrolled_date, installation_status,
            status, software, threshold_amount, notes
     FROM dealers WHERE id = ? LIMIT 1'
);
$oldStmt->bind_param('i', $id);
$oldStmt->execute();
$oldDealer = $oldStmt->get_result()->fetch_assoc();
$oldStmt->close();
if (!$oldDealer) {
    $conn->close();
    sendResponse(false, 'Dealer not found', [], [], 404);
}
$status = $requestedStatus ?? strtolower((string) ($oldDealer['status'] ?? 'active'));

$newDealer = [
    'dealer_name' => $validData['dealer_name'],
    'mobile_no' => $validData['mobile_no'],
    'alternate_mobile_no' => $validData['alternate_mobile_no'],
    'location' => $validData['location'],
    'delivery_address_line1' => $validData['delivery_address_line1'],
    'delivery_address_line2' => $validData['delivery_address_line2'],
    'delivery_city' => $validData['delivery_city'],
    'delivery_district' => $validData['delivery_district'],
    'delivery_state' => $validData['delivery_state'],
    'delivery_pincode' => $validData['delivery_pincode'],
    'installation_service_areas' => $validData['installation_service_areas'],
    'enrolled_date' => $validData['enrolled_date'],
    'installation_status' => $validData['installation_status'],
    'status' => $status,
    'software' => $validData['software'],
    'threshold_amount' => $validData['threshold_amount'],
    'notes' => $validData['notes']
];
$conn->begin_transaction();
try {
    if ($status === 'inactive') {
        $allocatedDeviceStmt = $conn->prepare("
            SELECT 1
            FROM stock_allocations sa
            JOIN devices d ON d.id = sa.device_id
            WHERE sa.owner_type = 'dealer'
              AND sa.owner_id = ?
              AND NOT EXISTS (
                  SELECT 1 FROM customer_vehicle_details cvd
                  WHERE cvd.device_id = d.id
                     OR BINARY cvd.imei_no = BINARY d.imei_no
              )
              AND NOT EXISTS (
                  SELECT 1 FROM stock_transactions st
                  WHERE st.device_id = d.id
                    AND st.transaction_type = 'USE'
                    AND st.from_owner_type = 'dealer'
                    AND st.from_owner_id = sa.owner_id
              )
            LIMIT 1
        ");
        $allocatedDeviceStmt->bind_param('i', $id);
        $allocatedDeviceStmt->execute();
        $hasAvailableDevice = $allocatedDeviceStmt->get_result()->num_rows > 0;
        $allocatedDeviceStmt->close();

        $allocatedSimStmt = $conn->prepare("
            SELECT 1
            FROM stock_allocations sa
            JOIN sims s ON s.id = sa.sim_id
            WHERE sa.owner_type = 'dealer'
              AND sa.owner_id = ?
              AND NOT EXISTS (
                  SELECT 1 FROM customer_vehicle_details cvd
                  WHERE cvd.sim_id_1 = s.id OR cvd.sim_id_2 = s.id
              )
              AND NOT EXISTS (
                  SELECT 1 FROM stock_transactions st
                  WHERE st.sim_id = s.id
                    AND st.transaction_type = 'USE'
                    AND st.from_owner_type = 'dealer'
                    AND st.from_owner_id = sa.owner_id
              )
            LIMIT 1
        ");
        $allocatedSimStmt->bind_param('i', $id);
        $allocatedSimStmt->execute();
        $hasAvailableSim = $allocatedSimStmt->get_result()->num_rows > 0;
        $allocatedSimStmt->close();

        if ($hasAvailableDevice || $hasAvailableSim) {
            throw new DomainException('Dealer cannot be inactive while available devices or SIMs are assigned. Used assets can remain assigned when the dealer is inactive.');
        }
    }
    writeChangedFields($conn, $id, 'Dealer', $oldDealer, $newDealer, $currentUser);

   $stmt = $conn->prepare(
    'UPDATE dealers SET dealer_name = ?, mobile_no = ?, alternate_mobile_no = ?, location = ?,
        delivery_address_line1 = ?, delivery_address_line2 = ?, delivery_city = ?,
        delivery_district = ?, delivery_state = ?, delivery_pincode = ?,
        installation_service_areas = ?, enrolled_date = ?, installation_status = ?,
        status = ?, software = ?, threshold_amount = ?, notes = ?
     WHERE id = ?'
);

$stmt->bind_param(
    'sssssssssssssssdsi',
    $validData['dealer_name'],
    $validData['mobile_no'],
    $validData['alternate_mobile_no'],
    $validData['location'],
    $validData['delivery_address_line1'],
    $validData['delivery_address_line2'],
    $validData['delivery_city'],
    $validData['delivery_district'],
    $validData['delivery_state'],
    $validData['delivery_pincode'],
    $validData['installation_service_areas'],
    $validData['enrolled_date'],
    $validData['installation_status'],
    $status,
    $validData['software'],
    $validData['threshold_amount'],
    $validData['notes'],
    $id
);

    if ($stmt->execute()) {
        $stmt->close();

        // Sync dealer_software table
        $delStmt = $conn->prepare('DELETE FROM dealer_software WHERE dealer_id = ?');
        $delStmt->bind_param('i', $id);
        $delStmt->execute();
        $delStmt->close();

        if (!empty($validData['software_list'])) {
            $swStmt = $conn->prepare('INSERT IGNORE INTO dealer_software (dealer_id, software) VALUES (?, ?)');
            foreach ($validData['software_list'] as $sw) {
                $swStmt->bind_param('is', $id, $sw);
                $swStmt->execute();
            }
            $swStmt->close();
        }

        $conn->commit();
        $conn->close();
        sendResponse(true, 'Dealer updated successfully');
    }

    if ($stmt->errno === 1062) sendResponse(false, 'Dealer mobile number already exists.', [], [], 400);

    throw new RuntimeException('Failed to update dealer');
} catch (Throwable $e) {
    $conn->rollback();
    if (isset($stmt) && $stmt) $stmt->close();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], $e instanceof DomainException ? 400 : 500);
}
