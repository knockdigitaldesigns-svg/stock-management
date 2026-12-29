<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
requirePermission('crm_rejected_vehicles.view');

$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid request payload.', [], [], 400);
}
$closureId = filter_var($data->closure_id ?? null, FILTER_VALIDATE_INT);
$sequence = filter_var($data->device_sequence ?? null, FILTER_VALIDATE_INT);
if ($closureId === false || $closureId <= 0 || $sequence === false || $sequence <= 0) {
    sendResponse(false, 'Select a valid rejected vehicle to convert.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin rejected vehicle conversion: ' . $error, [], [], 500);
}

try {
    $lookup = $conn->prepare(
        "SELECT item.id, item.vehicle_number, cf.lead_id,
                (SELECT MAX(f.completed_at)
                 FROM crm_lead_followups f
                 WHERE f.lead_id = cf.lead_id
                   AND f.updated_by_user_id = l.assigned_user_id
                   AND f.completed_at >= item.technician_rejected_at) AS lead_followup_completed_at
         FROM crm_closure_installation_devices item
         INNER JOIN crm_lead_closure_forms cf ON cf.id = item.closure_id
         INNER JOIN crm_leads l ON l.id = cf.lead_id
         WHERE item.closure_id = ? AND item.device_sequence = ?
           AND item.installation_status = 'Pending'
           AND item.technician_rejection_status = 'Rejected'
           AND item.lead_conversion_at IS NULL
           AND cf.submission_status IN ('Approved', 'Installation In Progress')
           AND l.assigned_user_id = ?
         LIMIT 1 FOR UPDATE"
    );
    if (!$lookup) {
        throw new RuntimeException('Unable to prepare rejected vehicle conversion lookup: ' . $conn->error);
    }
    $lookup->bind_param('iii', $closureId, $sequence, $userId);
    if (!$lookup->execute()) {
        $error = $lookup->error;
        $lookup->close();
        throw new RuntimeException('Unable to load rejected vehicle: ' . $error);
    }
    $vehicle = $lookup->get_result()->fetch_assoc();
    $lookup->close();
    if (!$vehicle) {
        throw new DomainException('This rejected vehicle is not available to your lead owner account.');
    }
    if (empty($vehicle['lead_followup_completed_at'])) {
        throw new DomainException('Record a CRM follow-up after this rejection before converting the vehicle.');
    }

    $update = $conn->prepare(
        "UPDATE crm_closure_installation_devices
         SET lead_conversion_by_user_id = ?, lead_conversion_at = CURRENT_TIMESTAMP
         WHERE id = ? AND technician_rejection_status = 'Rejected'
           AND lead_conversion_at IS NULL"
    );
    if (!$update) {
        throw new RuntimeException('Unable to prepare rejected vehicle conversion: ' . $conn->error);
    }
    $deviceId = (int) $vehicle['id'];
    $update->bind_param('ii', $userId, $deviceId);
    if (!$update->execute() || $update->affected_rows !== 1) {
        $error = $update->error;
        $update->close();
        throw new DomainException($error ?: 'This rejected vehicle has already been converted.');
    }
    $update->close();

    crmClosureWriteHistory(
        $conn,
        (int) $vehicle['lead_id'],
        'Rejected Vehicle Converted For Form Approval',
        [],
        [
            'closure_id' => (int) $closureId,
            'device_sequence' => (int) $sequence,
            'vehicle_number' => $vehicle['vehicle_number'],
            'lead_conversion_by_user_id' => $userId
        ],
        $currentUser
    );

    if (!$conn->commit()) {
        throw new RuntimeException('Unable to convert rejected vehicle: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, 'This vehicle was sent to Form Approval. Other vehicles remain unchanged.', [
        'closure_id' => (int) $closureId,
        'device_sequence' => (int) $sequence
    ]);
} catch (DomainException $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 409);
} catch (Throwable $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
