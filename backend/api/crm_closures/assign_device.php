<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
requireAnyPermission(['crm_installations.assign', 'crm_installations.manage']);
crmClosureRequireAdminRole($userId);

$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid request payload.', [], [], 400);
}
$closureId = filter_var($data->closure_id ?? null, FILTER_VALIDATE_INT);
$sequence = filter_var($data->device_sequence ?? null, FILTER_VALIDATE_INT);
$personType = trim((string) ($data->installation_person_type ?? ''));
$personId = filter_var($data->installation_person_id ?? null, FILTER_VALIDATE_INT);
$personUserId = filter_var($data->installation_person_user_id ?? null, FILTER_VALIDATE_INT);
if ($closureId === false || $closureId <= 0 ||
    $sequence === false || $sequence <= 0 ||
    $personId === false || $personId <= 0 ||
    $personUserId === false || $personUserId <= 0 ||
    !in_array($personType, ['Technician', 'Onsite Dealer', 'Offsite Dealer'], true)) {
    sendResponse(false, 'Select a valid rejected vehicle and installation person.', [], [], 400);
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
    sendResponse(false, 'Unable to begin vehicle reassignment: ' . $error, [], [], 500);
}

try {
    $closureStmt = $conn->prepare(
        "SELECT cf.id, cf.lead_id, cf.submission_status,
                l.lead_name
         FROM crm_lead_closure_forms cf
         INNER JOIN crm_leads l ON l.id = cf.lead_id
         WHERE cf.id = ?
           AND cf.submission_status IN ('Approved', 'Installation In Progress')
         LIMIT 1 FOR UPDATE"
    );
    if (!$closureStmt) {
        throw new RuntimeException('Unable to prepare installation lookup: ' . $conn->error);
    }
    $closureStmt->bind_param('i', $closureId);
    if (!$closureStmt->execute()) {
        $error = $closureStmt->error;
        $closureStmt->close();
        throw new RuntimeException('Unable to load installation: ' . $error);
    }
    $closure = $closureStmt->get_result()->fetch_assoc();
    $closureStmt->close();
    if (!$closure) {
        throw new DomainException('The assigned installation is no longer active.');
    }

    $deviceStmt = $conn->prepare(
        "SELECT id, vehicle_number, technician_rejection_note
         FROM crm_closure_installation_devices
         WHERE closure_id = ? AND device_sequence = ?
           AND installation_status = 'Pending'
           AND technician_rejection_status = 'Rejected'
          AND lead_conversion_at IS NOT NULL
         LIMIT 1 FOR UPDATE"
    );
    if (!$deviceStmt) {
        throw new RuntimeException('Unable to prepare rejected vehicle lookup: ' . $conn->error);
    }
    $deviceStmt->bind_param('ii', $closureId, $sequence);
    if (!$deviceStmt->execute()) {
        $error = $deviceStmt->error;
        $deviceStmt->close();
        throw new RuntimeException('Unable to load rejected vehicle: ' . $error);
    }
    $device = $deviceStmt->get_result()->fetch_assoc();
    $deviceStmt->close();
    if (!$device) {
        throw new DomainException('This vehicle is not waiting for reassignment.');
    }

    crmClosureValidateInstaller($conn, $personType, (int) $personId, (int) $personUserId);

    $update = $conn->prepare(
        "UPDATE crm_closure_installation_devices
         SET installation_person_type = ?, installation_person_id = ?,
             installation_person_user_id = ?, installation_assigned_by_user_id = ?,
             installation_assigned_at = CURRENT_TIMESTAMP,
             technician_rejection_status = 'Not Rejected',
             technician_rejection_note = NULL,
             technician_rejected_by_user_id = NULL,
             technician_rejected_at = NULL,
             lead_conversion_by_user_id = NULL,
             lead_conversion_at = NULL
         WHERE id = ? AND installation_status = 'Pending'
           AND technician_rejection_status = 'Rejected'
           AND lead_conversion_at IS NOT NULL"
    );
    if (!$update) {
        throw new RuntimeException('Unable to prepare rejected vehicle assignment: ' . $conn->error);
    }
    $deviceId = (int) $device['id'];
    $update->bind_param('siiii', $personType, $personId, $personUserId, $userId, $deviceId);
    if (!$update->execute() || $update->affected_rows !== 1) {
        $error = $update->error;
        $update->close();
        throw new DomainException($error ?: 'This vehicle was already reassigned.');
    }
    $update->close();

    crmClosureWriteHistory(
        $conn,
        (int) $closure['lead_id'],
        'Rejected Installation Vehicle Approved And Assigned',
        [
            'device_sequence' => (int) $sequence,
            'vehicle_number' => $device['vehicle_number'],
            'technician_rejection_note' => $device['technician_rejection_note'],
            'installation_person_user_id' => null
        ],
        [
            'device_sequence' => (int) $sequence,
            'vehicle_number' => $device['vehicle_number'],
            'installation_person_type' => $personType,
            'installation_person_id' => (int) $personId,
            'installation_person_user_id' => (int) $personUserId,
            'installation_assigned_by_user_id' => $userId
        ],
        $currentUser
    );

    crmClosureNotify(
        $conn,
        (int) $personUserId,
        'Installation vehicle reassigned',
        'Vehicle ' . ((string) ($device['vehicle_number'] ?? '') ?: 'number not entered') .
            ' for lead ' . $closure['lead_name'] . ' has been assigned to you.',
        'crm_installation',
        (int) $closureId,
        'High'
    );

    if (!$conn->commit()) {
        throw new RuntimeException('Unable to save vehicle reassignment: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, 'Corrected rejected vehicle approved and assigned successfully.', [
        'closure_id' => (int) $closureId,
        'device_sequence' => (int) $sequence,
        'installation_person_user_id' => (int) $personUserId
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
