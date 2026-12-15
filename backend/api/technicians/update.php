<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/date.php';
require_once '../../utils/validation.php';
require_once '../../utils/technician_validation.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

$currentUser = authenticate();
requirePermission('technicians.edit');

$data = json_decode(file_get_contents('php://input'), true);

if (!$data || !isset($data['id'])) {
    sendResponse(false, 'Technician ID is required', [], [], 400);
}

$id = (int) $data['id'];
$validation = validateTechnicianFields($data);
if (!empty($validation['errors'])) {
    sendResponse(false, $validation['errors'][0], ['errors' => $validation['errors']], [], 400);
}

$validData = $validation['data'];
$requestedStatus = array_key_exists('status', $data)
    ? strtolower(trim((string) $data['status']))
    : null;
if ($requestedStatus !== null && !in_array($requestedStatus, ['active', 'inactive'], true)) {
    sendResponse(false, 'Technician status must be Active or Inactive.', [], [], 400);
}

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, 'Database connection failed', [], [], 500);
}

$dbErrors = checkTechnicianDuplicatesInDb($conn, $validData['technician_name'], $validData['mobile_no'], $id);
if (!empty($dbErrors)) {
    $conn->close();
    sendResponse(false, $dbErrors[0], ['errors' => $dbErrors], [], 400);
}

$oldStmt = $conn->prepare(
    'SELECT technician_name, mobile_no, alternate_mobile_no, location,
            delivery_address_line1, delivery_address_line2, delivery_city,
            delivery_district, delivery_state, delivery_pincode,
            installation_service_areas, enrolled_date, status, notes
     FROM technicians WHERE id = ? LIMIT 1'
);
$oldStmt->bind_param('i', $id);
$oldStmt->execute();
$oldTechnician = $oldStmt->get_result()->fetch_assoc();
$oldStmt->close();
if (!$oldTechnician) sendResponse(false, 'Technician not found', [], [], 404);
$status = $requestedStatus ?? strtolower((string) ($oldTechnician['status'] ?? 'active'));
$validData['status'] = $status;

$conn->begin_transaction();
try {
writeChangedFields($conn, $id, 'Technician', $oldTechnician, $validData, $currentUser);


$stmt = $conn->prepare(
    'UPDATE technicians SET technician_name = ?, mobile_no = ?, alternate_mobile_no = ?, location = ?,
        delivery_address_line1 = ?, delivery_address_line2 = ?, delivery_city = ?,
        delivery_district = ?, delivery_state = ?, delivery_pincode = ?,
        installation_service_areas = ?, enrolled_date = ?, status = ?, notes = ?
     WHERE id = ?'
);

$stmt->bind_param(
    'sssssssssssssssi',
    $validData['technician_name'],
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
    $status,
    $validData['notes'],
    $id
);

if ($stmt->execute()) {
    $stmt->close();
    $conn->commit();
    $conn->close();
    sendResponse(true, 'Technician updated successfully');
}

if ($stmt->errno === 1062) sendResponse(false, 'Technician mobile number already exists.', [], [], 400);

throw new RuntimeException('Failed to update technician');
} catch (Throwable $e) {
    $conn->rollback();
    $stmt->close();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
