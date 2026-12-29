<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/device_workflow.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requirePermission('crm_installations.view');
$userId = (int) ($currentUser['user_id'] ?? 0);
$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid request payload.', [], [], 400);
}

$closureId = filter_var($data->closure_id ?? null, FILTER_VALIDATE_INT);
$sequence = filter_var($data->device_sequence ?? 1, FILTER_VALIDATE_INT);
$assetType = trim((string) ($data->asset_type ?? ''));
$assetNumber = trim((string) ($data->asset_number ?? ''));
$deviceType = trim((string) ($data->device_type ?? ''));
if ($closureId === false || $closureId <= 0 || $sequence === false || $sequence <= 0 ||
    !in_array($assetType, ['device', 'sim'], true)) {
    sendResponse(false, 'A valid installation and stock item are required.', [], [], 400);
}
if (($assetType === 'device' && !preg_match('/^\d{15}$/', $assetNumber)) ||
    ($assetType === 'sim' && !preg_match('/^\d{10}$|^\d{13}$/', $assetNumber))) {
    sendResponse(false, 'Enter a valid IMEI or SIM number.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireInstallationAssignmentSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);

try {
    $assignedStmt = $conn->prepare(
        'SELECT cf.installation_person_type, cf.installation_person_id,
                cf.installation_person_user_id,
                cf.submission_status, item.id AS installation_device_id,
                item.installation_status, item.installation_person_type AS device_person_type,
                item.installation_person_id AS device_person_id,
                item.installation_person_user_id AS device_person_user_id,
                item.technician_rejection_status
         FROM crm_lead_closure_forms cf
         INNER JOIN crm_closure_installation_devices item ON item.closure_id = cf.id
         WHERE cf.id = ? AND item.device_sequence = ?
         LIMIT 1'
    );
    if (!$assignedStmt) {
        throw new RuntimeException('Unable to prepare assigned installation lookup: ' . $conn->error);
    }
    $assignedStmt->bind_param('ii', $closureId, $sequence);
    if (!$assignedStmt->execute()) {
        $error = $assignedStmt->error;
        $assignedStmt->close();
        throw new RuntimeException('Unable to load assigned installation: ' . $error);
    }
    $installation = $assignedStmt->get_result()->fetch_assoc();
    $assignedStmt->close();
    if (!$installation) {
        throw new DomainException('Assigned installation was not found.');
    }
    if ($installation['submission_status'] !== 'Installation In Progress' ||
        $installation['installation_status'] !== 'Pending') {
        throw new DomainException('Start an active installation before checking stock.');
    }
    if (($installation['technician_rejection_status'] ?? 'Not Rejected') === 'Rejected') {
        throw new DomainException('This vehicle is waiting for reassignment.');
    }

    $personType = trim((string) ($installation['device_person_type'] ?? ''));
    if ($personType === '') {
        $personType = (string) $installation['installation_person_type'];
    }
    if (!in_array($personType, ['Technician', 'Onsite Dealer', 'Offsite Dealer'], true)) {
        throw new DomainException('The assigned installation person is invalid.');
    }
    $expectedOwnerType = $personType === 'Technician' ? 'technician' : 'dealer';
    $assignedPersonId = (int) ($installation['device_person_id'] ?? 0);
    if ($assignedPersonId <= 0) {
        $assignedPersonId = (int) $installation['installation_person_id'];
    }
    $assignedUserId = (int) ($installation['device_person_user_id'] ?? 0);
    if ($assignedUserId <= 0) {
        $assignedUserId = (int) $installation['installation_person_user_id'];
    }
    if ($assignedUserId !== $userId) {
        throw new DomainException('Assigned installation was not found.');
    }
    crmClosureValidateInstaller($conn, $personType, $assignedPersonId, $userId);
    $assetTable = $assetType === 'device' ? 'devices' : 'sims';
    $assetNumberColumn = $assetType === 'device' ? 'imei_no' : 'sim_no';
    $assetSelect = $assetType === 'device' ? 'id, status, device_model_id' : 'id, status';
    $assetSql = "SELECT {$assetSelect} FROM {$assetTable} WHERE {$assetNumberColumn} = ?";
    if ($assetType === 'device') {
        $assetSql .= ' AND deleted_at IS NULL';
    }
    $assetSql .= ' LIMIT 1';
    $assetStmt = $conn->prepare($assetSql);
    if (!$assetStmt) {
        throw new RuntimeException('Unable to prepare stock lookup: ' . $conn->error);
    }
    $assetStmt->bind_param('s', $assetNumber);
    if (!$assetStmt->execute()) {
        $error = $assetStmt->error;
        $assetStmt->close();
        throw new RuntimeException('Unable to look up stock: ' . $error);
    }
    $asset = $assetStmt->get_result()->fetch_assoc();
    $assetStmt->close();
    if (!$asset) {
        throw new DomainException("The entered {$assetType} number was not found in stock.");
    }

    $assetId = (int) $asset['id'];
    if (strtolower((string) $asset['status']) !== 'allocated') {
        throw new DomainException("The entered {$assetType} is not allocated to the assigned installation person.");
    }
    if ($assetType === 'device') {
        $deviceTypeId = crmClosureDeviceMasterId($conn, 'device_types', 'device_type', $deviceType);
        if ($deviceTypeId === null || (int) $asset['device_model_id'] !== $deviceTypeId) {
            throw new DomainException('The IMEI device model does not match the selected device type.');
        }
    }

    $allocationColumn = $assetType === 'device' ? 'device_id' : 'sim_id';
    $allocationStmt = $conn->prepare(
        "SELECT owner_type, owner_id FROM stock_allocations
         WHERE {$allocationColumn} = ?
         ORDER BY created_at DESC, id DESC LIMIT 1"
    );
    if (!$allocationStmt) {
        throw new RuntimeException('Unable to prepare stock allocation lookup: ' . $conn->error);
    }
    $allocationStmt->bind_param('i', $assetId);
    if (!$allocationStmt->execute()) {
        $error = $allocationStmt->error;
        $allocationStmt->close();
        throw new RuntimeException('Unable to check stock allocation: ' . $error);
    }
    $allocation = $allocationStmt->get_result()->fetch_assoc();
    $allocationStmt->close();
    if (!$allocation || strtolower((string) $allocation['owner_type']) !== $expectedOwnerType ||
        (int) $allocation['owner_id'] !== $assignedPersonId) {
        throw new DomainException("The entered {$assetType} is not allocated to you.");
    }

    $transactionStmt = $conn->prepare(
        "SELECT id FROM stock_transactions
         WHERE {$allocationColumn} = ? AND transaction_type = 'USE'
         LIMIT 1"
    );
    if (!$transactionStmt) {
        throw new RuntimeException('Unable to prepare stock usage lookup: ' . $conn->error);
    }
    $transactionStmt->bind_param('i', $assetId);
    if (!$transactionStmt->execute()) {
        $error = $transactionStmt->error;
        $transactionStmt->close();
        throw new RuntimeException('Unable to check stock usage: ' . $error);
    }
    $alreadyUsed = $transactionStmt->get_result()->num_rows > 0;
    $transactionStmt->close();
    if ($alreadyUsed) {
        throw new DomainException("The entered {$assetType} has already been used.");
    }

    $installationDeviceId = (int) $installation['installation_device_id'];
    if ($assetType === 'device') {
        $linkedStmt = $conn->prepare(
            'SELECT id FROM customer_vehicle_details
             WHERE device_id = ? OR BINARY imei_no = BINARY ? LIMIT 1'
        );
        $stagedStmt = $conn->prepare(
            'SELECT id FROM crm_closure_installation_devices
             WHERE (device_id = ? OR BINARY imei_no = BINARY ?)
               AND id <> ? LIMIT 1'
        );
        if (!$linkedStmt || !$stagedStmt) {
            throw new RuntimeException('Unable to prepare IMEI duplicate check: ' . $conn->error);
        }
        $linkedStmt->bind_param('is', $assetId, $assetNumber);
        $stagedStmt->bind_param('isi', $assetId, $assetNumber, $installationDeviceId);
    } else {
        $linkedStmt = $conn->prepare(
            'SELECT id FROM customer_vehicle_details
             WHERE sim_id_1 = ? OR sim_id_2 = ? OR BINARY sim_no_1 = BINARY ?
                OR BINARY sim_no_2 = BINARY ? LIMIT 1'
        );
        $stagedStmt = $conn->prepare(
            'SELECT id FROM crm_closure_installation_devices
             WHERE (sim_id_1 = ? OR sim_id_2 = ? OR BINARY sim_no_1 = BINARY ?
                OR BINARY sim_no_2 = BINARY ?) AND id <> ? LIMIT 1'
        );
        if (!$linkedStmt || !$stagedStmt) {
            throw new RuntimeException('Unable to prepare SIM duplicate check: ' . $conn->error);
        }
        $linkedStmt->bind_param('iiss', $assetId, $assetId, $assetNumber, $assetNumber);
        $stagedStmt->bind_param('iissi', $assetId, $assetId, $assetNumber, $assetNumber, $installationDeviceId);
    }
    if (!$linkedStmt->execute()) {
        $error = $linkedStmt->error;
        $linkedStmt->close();
        $stagedStmt->close();
        throw new RuntimeException('Unable to verify that stock is unused: ' . $error);
    }
    $linkedResult = $linkedStmt->get_result();
    if (!$linkedResult) {
        $error = $linkedStmt->error ?: $conn->error;
        $linkedStmt->close();
        $stagedStmt->close();
        throw new RuntimeException('Unable to read existing stock links: ' . $error);
    }
    $alreadyLinked = $linkedResult->num_rows > 0;
    $linkedResult->free();

    if (!$stagedStmt->execute()) {
        $error = $stagedStmt->error;
        $linkedStmt->close();
        $stagedStmt->close();
        throw new RuntimeException('Unable to verify pending stock links: ' . $error);
    }
    $stagedResult = $stagedStmt->get_result();
    if (!$stagedResult) {
        $error = $stagedStmt->error ?: $conn->error;
        $linkedStmt->close();
        $stagedStmt->close();
        throw new RuntimeException('Unable to read pending stock links: ' . $error);
    }
    $alreadyStaged = $stagedResult->num_rows > 0;
    $stagedResult->free();
    $linkedStmt->close();
    $stagedStmt->close();
    if ($alreadyLinked || $alreadyStaged) {
        throw new DomainException("The entered {$assetType} is already linked to another device.");
    }

    $conn->close();
    sendResponse(true, 'Available and allocated to you.');
} catch (DomainException $e) {
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 409);
} catch (Throwable $e) {
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
