<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed', [], [], 405);
requirePermission('support.view');
$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
ensurePermissionDefinitions(['support.add']);
$canCreateTicket = userHasPermission($userId, 'support.add');
$data = json_decode(file_get_contents('php://input'));
$mobile = trim((string) ($data->mobile_no ?? ''));
$vehicle = strtoupper(trim((string) ($data->vehicle_no ?? '')));
$imei = trim((string) ($data->imei_no ?? ''));
$username = trim((string) ($data->username ?? ''));
if ($mobile === '') sendResponse(false, 'Please enter Mobile No.', [], [], 400);
if ($vehicle === '' && $imei === '' && $username === '') sendResponse(false, 'Please enter at least one of Vehicle No, IMEI No or Username.', [], [], 400);

$conn = (new Database())->getConnection();
if (!$conn) sendResponse(false, 'Database connection failed.', [], [], 500);
$stmt = $conn->prepare(
    "SELECT c.id, c.username, c.primary_mobile_no, c.secondary_mobile_no,
            p.platform_name, cv.id AS vehicle_id, cv.vehicle_no, cv.imei_no,
            cr.next_renewal_date
     FROM customers c
     LEFT JOIN platforms p ON p.id = c.platform_id
     LEFT JOIN customer_vehicle_details cv ON cv.customer_id = c.id
     LEFT JOIN customer_renewals cr ON cr.vehicle_id = cv.id AND cr.customer_id = c.id
     WHERE c.primary_mobile_no = ? OR c.secondary_mobile_no = ?"
);
$stmt->bind_param('ss', $mobile, $mobile);
$stmt->execute();
$result = $stmt->get_result();
$matches = [];
while ($row = $result->fetch_assoc()) {
    $customerId = (int) $row['id'];
    $vehicleId = (int) ($row['vehicle_id'] ?? 0);
    $matches[$customerId . ':' . $vehicleId] = $row;
}
$stmt->close();

$valid = [];
foreach ($matches as $row) {
    $mobileMatch = $row['primary_mobile_no'] === $mobile || $row['secondary_mobile_no'] === $mobile;
    $vehicleMatch = $vehicle === '' || strtoupper(trim((string) $row['vehicle_no'])) === $vehicle;
    $imeiMatch = $imei === '' || $row['imei_no'] === $imei;
    $usernameMatch = $username === '' || strcasecmp($row['username'], $username) === 0;
    if ($mobileMatch && $vehicleMatch && $imeiMatch && $usernameMatch) $valid[] = $row;
}
if (count($valid) === 0) {
    $conn->close();
    if (count($matches) > 0) sendResponse(false, 'Customer verification failed. Mobile number and identifier do not belong to the same customer.', [], [], 400);
    sendResponse(false, 'Customer not found with the provided details.', [], [], 404);
}
if (count($valid) > 1) {
    $conn->close();
    sendResponse(false, 'This customer has multiple vehicles. Kindly add Vehicle No or IMEI No to verify.', [], [], 409);
}
$row = $valid[0];
$ticket = null;
if ($canCreateTicket) {
    $issue = 'Issue details pending after customer verification.';
    $priority = 'Medium';
    $vehicleId = (int) ($row['vehicle_id'] ?? 0);
    $conn->begin_transaction();
    try {
        $insert = $conn->prepare("INSERT INTO support_tickets (customer_id, vehicle_id, issue, priority, status, created_by_user_id, details_completed) VALUES (?, NULLIF(?, 0), ?, ?, 'Open', ?, 0)");
        if (!$insert) throw new Exception('Unable to prepare support ticket insert.');
        $customerId = (int) $row['id'];
        $insert->bind_param('iissi', $customerId, $vehicleId, $issue, $priority, $userId);
        if (!$insert->execute()) throw new Exception('Unable to create support ticket.');
        $ticketRecordId = (int) $insert->insert_id;
        $insert->close();

        $ticketId = 'SUP-' . str_pad((string) $ticketRecordId, 6, '0', STR_PAD_LEFT);
        $update = $conn->prepare('UPDATE support_tickets SET ticket_id = ? WHERE id = ?');
        if (!$update) throw new Exception('Unable to prepare ticket number update.');
        $update->bind_param('si', $ticketId, $ticketRecordId);
        if (!$update->execute()) throw new Exception('Unable to assign support ticket number.');
        $update->close();

        writeCreatedFields($conn, $ticketRecordId, 'Support Ticket', [
            'ticket_id' => $ticketId,
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId ?: null,
            'issue' => $issue,
            'priority' => $priority,
            'status' => 'Open',
            'details_completed' => false
        ], $currentUser);
        $conn->commit();
        $ticket = ['id' => $ticketRecordId, 'ticket_id' => $ticketId];
    } catch (Throwable $error) {
        $conn->rollback();
        error_log('Support verification ticket creation failed: ' . $error->getMessage());
        $conn->close();
        sendResponse(false, 'Unable to create the support ticket.', [], [], 500);
    }
}
$conn->close();

$responseData = ['customer' => [
    'username' => $row['username'],
    'mobile_no' => $row['primary_mobile_no'],
    'imei_no' => $row['imei_no'],
    'vehicle_no' => $row['vehicle_no'],
    'expiry_date' => $row['next_renewal_date'],
    'platform' => $row['platform_name'],
    'customer_id' => (int) $row['id'],
    'vehicle_id' => $row['vehicle_id'] ? (int) $row['vehicle_id'] : null
]];
if ($ticket !== null) {
    $responseData['ticket'] = $ticket;
}
sendResponse(true, 'Customer verified successfully.', $responseData);
?>
