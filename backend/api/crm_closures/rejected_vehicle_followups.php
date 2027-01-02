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

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);

$sql = "SELECT cf.id AS closure_id, cf.lead_id, cf.username,
            cf.vehicle_number AS closure_vehicle_number,
            cf.vehicle_type AS closure_vehicle_type,
            cf.device_type AS closure_device_type,
            cf.location, cf.pincode, cf.submission_status,
            item.device_sequence, item.vehicle_number,
            item.technician_rejection_note, item.technician_rejected_at,
            (SELECT MAX(f.completed_at)
             FROM crm_lead_followups f
             WHERE f.lead_id = cf.lead_id
               AND f.completed_at >= item.technician_rejected_at) AS lead_followup_completed_at,
            COALESCE(customer.username, cf.username, l.lead_name) AS customer_name,
            COALESCE(vehicle_type.vehicle_type, cf.vehicle_type) AS vehicle_type,
            COALESCE(device_type.device_type, cf.device_type) AS device_type,
            l.lead_name, l.mobile_no AS lead_mobile
     FROM crm_closure_installation_devices item
     INNER JOIN crm_lead_closure_forms cf ON cf.id = item.closure_id
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     LEFT JOIN customers customer ON customer.id = item.customer_id
     LEFT JOIN vehicle_types vehicle_type ON vehicle_type.id = item.vehicle_type_id
     LEFT JOIN device_types device_type ON device_type.id = item.device_model_id
     WHERE item.installation_status = 'Pending'
       AND item.technician_rejection_status = 'Rejected'
       AND item.lead_conversion_at IS NULL
       AND cf.submission_status IN ('Approved', 'Installation In Progress')";
if (!$canViewAllLeads) {
    $sql .= ' AND l.assigned_user_id = ?';
}
$sql .= ' ORDER BY item.technician_rejected_at ASC, item.id ASC';
$stmt = $conn->prepare($sql);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare rejected vehicle follow-up list: ' . $error, [], [], 500);
}
if (!$canViewAllLeads) {
    $stmt->bind_param('i', $userId);
}
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load rejected vehicle follow-ups: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$installations = [];
while ($row = $result->fetch_assoc()) {
    $row['closure_id'] = (int) $row['closure_id'];
    $row['device_sequence'] = (int) $row['device_sequence'];
    $installations[] = $row;
}
$stmt->close();
$conn->close();

sendResponse(true, 'Rejected vehicle follow-ups loaded successfully.', [
    'installations' => $installations,
    'total' => count($installations)
]);
?>
