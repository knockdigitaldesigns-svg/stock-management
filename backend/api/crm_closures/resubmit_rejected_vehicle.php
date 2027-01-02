<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/sale_amount_device_types.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
requirePermission('crm_rejected_vehicles.view');
requirePermission('crm_closures.add');
$canViewAllLeads = crmClosureCanViewAllLeads($userId);

$data = json_decode(file_get_contents('php://input'));
if (!is_object($data) || !is_object($data->device_assignment ?? null)) {
    sendResponse(false, 'Provide the corrected vehicle assignment.', [], [], 400);
}
$closureId = filter_var($data->closure_id ?? null, FILTER_VALIDATE_INT);
$sequence = filter_var($data->device_sequence ?? null, FILTER_VALIDATE_INT);
$assignment = $data->device_assignment;
$vehicleNumber = strtoupper(trim((string) ($assignment->vehicle_number ?? '')));
$vehicleType = trim((string) ($assignment->vehicle_type ?? ''));
$validityMonths = filter_var($assignment->validity_months ?? null, FILTER_VALIDATE_INT);
$deviceType = trim((string) ($assignment->device_type ?? ''));
$saleAmountId = filter_var($assignment->sale_amount_id ?? null, FILTER_VALIDATE_INT);

if ($closureId === false || $closureId <= 0 ||
    $sequence === false || $sequence <= 0 ||
    $vehicleNumber === '' || mb_strlen($vehicleNumber) > 10 || strpos($vehicleNumber, ',') !== false ||
    $vehicleType === '' || mb_strlen($vehicleType) > 100 ||
    $validityMonths === false || $validityMonths <= 0 ||
    $deviceType === '' || mb_strlen($deviceType) > 100 ||
    $saleAmountId === false || $saleAmountId <= 0) {
    sendResponse(false, 'Enter a valid vehicle number, vehicle type, validity, device model, and unit price.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);
requireSaleAmountDeviceTypeMappingSchema($conn);
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin rejected vehicle resubmission: ' . $error, [], [], 500);
}

try {
    $sql = "SELECT item.id, item.vehicle_number, item.vehicle_type_id,
                item.device_model_id, item.sale_amount, item.validity_months,
                item.technician_rejection_note, item.technician_rejected_at,
                cf.id AS closure_id, cf.lead_id, cf.vehicle_number AS closure_vehicle_number,
                cf.amount_paid, l.lead_name,
                (SELECT MAX(f.completed_at)
                 FROM crm_lead_followups f
                 WHERE f.lead_id = cf.lead_id
                   AND f.completed_at >= item.technician_rejected_at) AS lead_followup_completed_at
         FROM crm_closure_installation_devices item
         INNER JOIN crm_lead_closure_forms cf ON cf.id = item.closure_id
         INNER JOIN crm_leads l ON l.id = cf.lead_id
         WHERE item.closure_id = ? AND item.device_sequence = ?
           AND item.installation_status = 'Pending'
           AND item.technician_rejection_status = 'Rejected'
           AND item.lead_conversion_at IS NULL
           AND cf.submission_status IN ('Approved', 'Installation In Progress')";
    if (!$canViewAllLeads) {
        $sql .= ' AND l.assigned_user_id = ?';
    }
    $sql .= ' LIMIT 1 FOR UPDATE';
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare rejected vehicle lookup: ' . $conn->error);
    }
    if ($canViewAllLeads) {
        $stmt->bind_param('ii', $closureId, $sequence);
    } else {
        $stmt->bind_param('iii', $closureId, $sequence, $userId);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load rejected vehicle: ' . $error);
    }
    $vehicle = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$vehicle) {
        throw new DomainException('This rejected vehicle is no longer available for editing.');
    }
    if (empty($vehicle['lead_followup_completed_at'])) {
        throw new DomainException('Record a CRM follow-up after this rejection before resubmitting the vehicle.');
    }
    $duplicateVehicleStmt = $conn->prepare(
        'SELECT id FROM crm_closure_installation_devices
         WHERE closure_id = ? AND device_sequence <> ? AND vehicle_number = ?
         LIMIT 1'
    );
    if (!$duplicateVehicleStmt) {
        throw new RuntimeException('Unable to prepare duplicate vehicle check: ' . $conn->error);
    }
    $duplicateVehicleStmt->bind_param('iis', $closureId, $sequence, $vehicleNumber);
    if (!$duplicateVehicleStmt->execute()) {
        $error = $duplicateVehicleStmt->error;
        $duplicateVehicleStmt->close();
        throw new RuntimeException('Unable to check vehicle number: ' . $error);
    }
    $hasDuplicateVehicle = $duplicateVehicleStmt->get_result()->num_rows > 0;
    $duplicateVehicleStmt->close();
    if ($hasDuplicateVehicle) {
        throw new DomainException('Each vehicle in this lead must have a different vehicle number.');
    }
    if (!crmClosureIsActiveMasterValue($conn, 'vehicle_types', 'vehicle_type', $vehicleType) ||
        !crmClosureIsActiveMasterValue($conn, 'device_types', 'device_type', $deviceType)) {
        throw new DomainException('Select an active vehicle type and device model.');
    }

    $vehicleTypeStmt = $conn->prepare(
        'SELECT id FROM vehicle_types WHERE vehicle_type = ? LIMIT 1'
    );
    if (!$vehicleTypeStmt) {
        throw new RuntimeException('Unable to prepare vehicle type lookup: ' . $conn->error);
    }
    $vehicleTypeStmt->bind_param('s', $vehicleType);
    if (!$vehicleTypeStmt->execute()) {
        $error = $vehicleTypeStmt->error;
        $vehicleTypeStmt->close();
        throw new RuntimeException('Unable to load vehicle type: ' . $error);
    }
    $vehicleTypeId = (int) ($vehicleTypeStmt->get_result()->fetch_assoc()['id'] ?? 0);
    $vehicleTypeStmt->close();
    if ($vehicleTypeId <= 0) {
        throw new DomainException('Select an active vehicle type.');
    }

    $validityStmt = $conn->prepare(
        "SELECT id FROM sim_validities WHERE months = ? AND status = 'active' LIMIT 1"
    );
    if (!$validityStmt) {
        throw new RuntimeException('Unable to prepare validity validation: ' . $conn->error);
    }
    $validityStmt->bind_param('i', $validityMonths);
    if (!$validityStmt->execute()) {
        $error = $validityStmt->error;
        $validityStmt->close();
        throw new RuntimeException('Unable to validate SIM validity: ' . $error);
    }
    $validityExists = $validityStmt->get_result()->num_rows > 0;
    $validityStmt->close();
    if (!$validityExists) {
        throw new DomainException('Select an active SIM validity.');
    }

    $priceStmt = $conn->prepare(
        "SELECT dt.id AS device_type_id, price.sale_amount
         FROM sale_amounts price
         INNER JOIN sale_amount_device_types mapping ON mapping.sale_amount_id = price.id
         INNER JOIN device_types dt ON dt.id = mapping.device_type_id
         WHERE price.id = ? AND dt.device_type = ? AND price.status = 'Active'
         LIMIT 1"
    );
    if (!$priceStmt) {
        throw new RuntimeException('Unable to prepare unit price validation: ' . $conn->error);
    }
    $priceStmt->bind_param('is', $saleAmountId, $deviceType);
    if (!$priceStmt->execute()) {
        $error = $priceStmt->error;
        $priceStmt->close();
        throw new RuntimeException('Unable to validate unit price: ' . $error);
    }
    $price = $priceStmt->get_result()->fetch_assoc();
    $priceStmt->close();
    if (!$price || (float) $price['sale_amount'] <= 0) {
        throw new DomainException('Select an active unit price mapped to this device model.');
    }

    $deviceId = (int) $vehicle['id'];
    $deviceModelId = (int) $price['device_type_id'];
    $saleAmount = round((float) $price['sale_amount'], 2);
    $update = $conn->prepare(
        "UPDATE crm_closure_installation_devices
         SET vehicle_number = ?, vehicle_type_id = ?, device_model_id = ?,
             sale_amount = ?, validity_months = ?,
             lead_conversion_by_user_id = ?, lead_conversion_at = CURRENT_TIMESTAMP
         WHERE id = ? AND installation_status = 'Pending'
           AND technician_rejection_status = 'Rejected'
           AND lead_conversion_at IS NULL"
    );
    if (!$update) {
        throw new RuntimeException('Unable to prepare rejected vehicle resubmission: ' . $conn->error);
    }
    $update->bind_param(
        'siidiii',
        $vehicleNumber,
        $vehicleTypeId,
        $deviceModelId,
        $saleAmount,
        $validityMonths,
        $userId,
        $deviceId
    );
    if (!$update->execute() || $update->affected_rows !== 1) {
        $error = $update->error;
        $update->close();
        throw new DomainException($error ?: 'This rejected vehicle changed before it could be resubmitted.');
    }
    $update->close();

    $assignmentsStmt = $conn->prepare(
        'SELECT device_sequence, vehicle_number, vehicle_type_id, device_model_id, sale_amount, validity_months
         FROM crm_closure_installation_devices
         WHERE closure_id = ?
         ORDER BY device_sequence ASC'
    );
    if (!$assignmentsStmt) {
        throw new RuntimeException('Unable to prepare vehicle totals refresh: ' . $conn->error);
    }
    $assignmentsStmt->bind_param('i', $closureId);
    if (!$assignmentsStmt->execute()) {
        $error = $assignmentsStmt->error;
        $assignmentsStmt->close();
        throw new RuntimeException('Unable to refresh vehicle totals: ' . $error);
    }
    $assignmentResult = $assignmentsStmt->get_result();
    $vehicleNumbers = [];
    $totalAmount = 0.0;
    $firstAssignment = null;
    while ($row = $assignmentResult->fetch_assoc()) {
        $vehicleNumbers[] = (string) ($row['vehicle_number'] ?? '');
        $totalAmount += (float) ($row['sale_amount'] ?? 0);
        if ($firstAssignment === null) {
            $firstAssignment = $row;
        }
    }
    $assignmentsStmt->close();
    $totalAmount = round($totalAmount, 2);
    $closureVehicleNumber = implode(',', $vehicleNumbers);
    if ($totalAmount <= 0 || strlen($closureVehicleNumber) > 65535) {
        throw new DomainException('The updated vehicle assignments exceed the supported closure limits.');
    }

    $amountPaid = max(0, (float) $vehicle['amount_paid']);
    if ($amountPaid > $totalAmount) {
        throw new DomainException('The corrected vehicle total cannot be lower than the amount already recorded as paid.');
    }
    $amountStatus = $amountPaid <= 0
        ? 'Not Paid'
        : ($amountPaid >= $totalAmount ? 'Paid' : 'Partially Paid');
    $primaryVehicleType = $vehicleType;
    $primaryDeviceType = $deviceType;
    $primaryValidity = (int) $validityMonths;
    if ($firstAssignment && (int) $firstAssignment['device_sequence'] !== (int) $sequence) {
        $primaryVehicleType = '';
        $primaryDeviceType = '';
        $primaryValidity = 0;
    }
    $closureUpdate = $conn->prepare(
        "UPDATE crm_lead_closure_forms
         SET vehicle_number = ?, amount = ?, amount_status = ?, amount_paid = ?,
             vehicle_type = IF(? = 1, ?, vehicle_type),
             device_type = IF(? = 1, ?, device_type),
             validity_months = IF(? = 1, ?, validity_months)
         WHERE id = ? AND submission_status IN ('Approved', 'Installation In Progress')"
    );
    if (!$closureUpdate) {
        throw new RuntimeException('Unable to prepare closure totals update: ' . $conn->error);
    }
    $closureUpdate->bind_param(
        'sdsdisisiii',
        $closureVehicleNumber,
        $totalAmount,
        $amountStatus,
        $amountPaid,
        $sequence,
        $primaryVehicleType,
        $sequence,
        $primaryDeviceType,
        $sequence,
        $primaryValidity,
        $closureId
    );
    if (!$closureUpdate->execute()) {
        $error = $closureUpdate->error;
        $closureUpdate->close();
        throw new RuntimeException('Unable to update closure totals: ' . $error);
    }
    $closureUpdate->close();

    crmClosureWriteHistory(
        $conn,
        (int) $vehicle['lead_id'],
        'Rejected Installation Vehicle Edited And Resubmitted',
        [
            'closure_id' => (int) $closureId,
            'device_sequence' => (int) $sequence,
            'vehicle_number' => $vehicle['vehicle_number'],
            'vehicle_type_id' => (int) $vehicle['vehicle_type_id'],
            'device_model_id' => (int) $vehicle['device_model_id'],
            'sale_amount' => (float) $vehicle['sale_amount'],
            'validity_months' => (int) $vehicle['validity_months']
        ],
        [
            'closure_id' => (int) $closureId,
            'device_sequence' => (int) $sequence,
            'vehicle_number' => $vehicleNumber,
            'vehicle_type_id' => $vehicleTypeId,
            'device_model_id' => $deviceModelId,
            'sale_amount' => $saleAmount,
            'validity_months' => (int) $validityMonths,
            'lead_conversion_by_user_id' => $userId
        ],
        $currentUser
    );

    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit rejected vehicle resubmission: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, 'Corrected vehicle resubmitted to Form Approval.', [
        'closure_id' => (int) $closureId,
        'device_sequence' => (int) $sequence
    ]);
} catch (DomainException $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 409);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 500);
}
?>
