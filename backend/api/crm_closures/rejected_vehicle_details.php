<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
requirePermission('crm_rejected_vehicles.view');
$canViewAllLeads = crmClosureCanViewAllLeads($userId);

$closureId = filter_input(INPUT_GET, 'closure_id', FILTER_VALIDATE_INT);
$sequence = filter_input(INPUT_GET, 'device_sequence', FILTER_VALIDATE_INT);
if ($closureId === false || $closureId === null || $closureId <= 0 ||
    $sequence === false || $sequence === null || $sequence <= 0) {
    sendResponse(false, 'Select a valid rejected vehicle.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);

$sql = "SELECT cf.id AS closure_id, cf.lead_id, cf.platform_id, cf.customer_number, cf.username,
            cf.commitment_date, cf.location, cf.pincode, cf.amount_status, cf.amount_paid,
            l.lead_name, l.mobile_no AS lead_mobile,
            item.device_sequence, item.vehicle_number, item.validity_months, item.sale_amount,
            vehicle_type.vehicle_type, device_type.device_type,
            (SELECT price.id
             FROM sale_amount_device_types mapping
             INNER JOIN sale_amounts price ON price.id = mapping.sale_amount_id
             WHERE mapping.device_type_id = item.device_model_id
               AND price.sale_amount = item.sale_amount
               AND price.status = 'Active'
             ORDER BY price.id DESC
             LIMIT 1) AS sale_amount_id,
            (SELECT MAX(f.completed_at)
             FROM crm_lead_followups f
             WHERE f.lead_id = cf.lead_id
               AND f.completed_at >= item.technician_rejected_at) AS lead_followup_completed_at
     FROM crm_closure_installation_devices item
     INNER JOIN crm_lead_closure_forms cf ON cf.id = item.closure_id
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     LEFT JOIN vehicle_types vehicle_type ON vehicle_type.id = item.vehicle_type_id
     LEFT JOIN device_types device_type ON device_type.id = item.device_model_id
     WHERE item.closure_id = ? AND item.device_sequence = ?
       AND item.installation_status = 'Pending'
       AND item.technician_rejection_status = 'Rejected'
       AND item.lead_conversion_at IS NULL
       AND cf.submission_status IN ('Approved', 'Installation In Progress')";
if (!$canViewAllLeads) {
    $sql .= ' AND l.assigned_user_id = ?';
}
$sql .= ' LIMIT 1';
$stmt = $conn->prepare($sql);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare rejected vehicle details: ' . $error, [], [], 500);
}
if ($canViewAllLeads) {
    $stmt->bind_param('ii', $closureId, $sequence);
} else {
    $stmt->bind_param('iii', $closureId, $sequence, $userId);
}
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load rejected vehicle details: ' . $error, [], [], 500);
}
$vehicle = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();

if (!$vehicle) {
    sendResponse(false, 'This rejected vehicle is not available for editing.', [], [], 404);
}
if (empty($vehicle['lead_followup_completed_at'])) {
    sendResponse(false, 'Record a CRM follow-up after this rejection before editing the vehicle.', [], [], 409);
}

$vehicle['closure_id'] = (int) $vehicle['closure_id'];
$vehicle['lead_id'] = (int) $vehicle['lead_id'];
$vehicle['device_sequence'] = (int) $vehicle['device_sequence'];
$vehicle['validity_months'] = (int) $vehicle['validity_months'];
$vehicle['sale_amount'] = (float) $vehicle['sale_amount'];
$vehicle['sale_amount_id'] = $vehicle['sale_amount_id'] !== null
    ? (int) $vehicle['sale_amount_id']
    : null;

sendResponse(true, 'Rejected vehicle details loaded successfully.', [
    'rejected_vehicle' => $vehicle
]);
?>
