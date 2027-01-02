<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/sim_type.php';
require_once '../../utils/date.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';
require_once '../../utils/courier_request_details.php';
require_once '../../utils/courier_payment_validation.php';
require_once '../../utils/customer_payment_verification.php';
require_once '../../utils/courier_customer_validation.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, "Method not allowed", [], [], 405);
}

$currentUser = authenticate();
$currentUserDetails = getCurrentUserDetails((int) ($currentUser['user_id'] ?? 0));
$currentRole = preg_replace('/[^a-z0-9]/i', '', strtolower((string) (
    $currentUserDetails['role_name']
    ?? $currentUserDetails['role']
    ?? $currentUser['role_name']
    ?? $currentUser['role']
    ?? ''
)));
$isEmployeeRequest = in_array($currentRole, ['employee', 'tl'], true);
ensurePermissionDefinitions(['courier.add', 'courier.view']);
requirePermission('courier.add');

$data = json_decode(file_get_contents("php://input"));
if (!$data || !is_object($data)) {
    sendResponse(false, "Invalid request data", [], [], 400);
}

$courier_to_person = trim((string)($data->courier_to_person ?? 'Dealer'));
if (!in_array($courier_to_person, ['Dealer', 'Technician', 'Customer'], true)) {
    sendResponse(false, "Invalid Courier To Person. Must be Dealer, Technician, or Customer.", [], [], 400);
}

$dealer_id = null;
$technician_id = null;
$customer_id = null;
$is_new_customer = false;
$newCustomerData = null;
$software = trim((string) ($data->software ?? ''));
$custRow = [];
$personName = '';
$personStatus = '';

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, "Database connection failed", [], [], 500);
}

if ($courier_to_person === 'Dealer') {
    $dealer_id = (int)($data->dealer_id ?? 0);
    if ($dealer_id <= 0) {
        $conn->close();
        sendResponse(false, "Select Dealer is required", [], [], 400);
    }
    // Verify Dealer Exists
    $dealerStmt = $conn->prepare("SELECT id, dealer_name, installation_status FROM dealers WHERE id = ?");
    $dealerStmt->bind_param("i", $dealer_id);
    $dealerStmt->execute();
    $dealerRow = $dealerStmt->get_result()->fetch_assoc();
    $dealerStmt->close();

    if (!$dealerRow) {
        $conn->close();
        sendResponse(false, "Selected Dealer not found", [], [], 404);
    }
    $personName = $dealerRow['dealer_name'];
    $personStatus = $dealerRow['installation_status'];

} elseif ($courier_to_person === 'Technician') {
    $technician_id = (int)($data->technician_id ?? 0);
    if ($technician_id <= 0) {
        $conn->close();
        sendResponse(false, "Select Technician is required", [], [], 400);
    }
    // Verify Technician Exists
    $techStmt = $conn->prepare("SELECT id, technician_name FROM technicians WHERE id = ?");
    $techStmt->bind_param("i", $technician_id);
    $techStmt->execute();
    $techRow = $techStmt->get_result()->fetch_assoc();
    $techStmt->close();

    if (!$techRow) {
        $conn->close();
        sendResponse(false, "Selected Technician not found", [], [], 404);
    }
    $personName = $techRow['technician_name'];
    $personName = $techRow['technician_name'];
    $personStatus = 'Technician';
} elseif ($courier_to_person === 'Customer') {
    $customerIdInput = (string)($data->customer_id ?? '');
    $is_new_customer = !empty($data->is_new_customer)
        || $customerIdInput === '__create_new__'
        || ($customerIdInput === '' && !empty($data->new_customer_data));
    $newCustomerData = $data->new_customer_data ?? null;
    if (!$newCustomerData) {
        $conn->close();
        sendResponse(false, 'Customer Details are required for a customer courier request.', [], [], 400);
    }
    $workflowData = json_decode(json_encode($newCustomerData), true);
    if (!is_array($workflowData)) {
        $conn->close();
        sendResponse(false, 'Customer workflow data is invalid.', [], [], 400);
    }
    if (!$is_new_customer) {
        unset($workflowData['activate_later']);
    }
    $step1Data = is_array($workflowData['step1'] ?? null) ? $workflowData['step1'] : [];
    if ($is_new_customer) {
        $step1Data['username'] = $step1Data['username'] ?? $data->username ?? '';
        $step1Data['primary_mobile_no'] = $step1Data['primary_mobile_no'] ?? $data->primary_mobile_no ?? '';
        $workflowData['step1'] = $step1Data;
    }
    try {
        $workflowData = mapCourierSoftwareToCustomerPlatform($conn, $workflowData, $software);
        $step1Data = $workflowData['step1'];
        if ($is_new_customer) {
            $activateLater = !empty($workflowData['activate_later']);
            $validatedCustomer = validateCourierNewCustomerProfile($step1Data, $activateLater);
            $workflowData['step1'] = array_merge($step1Data, $validatedCustomer);
        }
    } catch (InvalidArgumentException $e) {
        $conn->close();
        sendResponse(false, $e->getMessage(), [], [], 400);
    }
    $newCustomerData = json_decode(json_encode($workflowData));

    if ($is_new_customer) {
        $username = $validatedCustomer['username'];
        $primaryMobile = $validatedCustomer['primary_mobile_no'];
        $platformId = $validatedCustomer['platform_id'];
        $platformStmt = $conn->prepare("SELECT id FROM platforms WHERE id = ? AND status = 'Active' LIMIT 1");
        $platformStmt->bind_param('i', $platformId);
        $platformStmt->execute();
        $validPlatform = $platformStmt->get_result()->fetch_assoc();
        $platformStmt->close();
        if (!$validPlatform) {
            $conn->close();
            sendResponse(false, "Select an active Platform for the new customer.", [], [], 400);
        }
        if ($username !== '') {
            $stmt = $conn->prepare("SELECT id FROM customers WHERE platform_id = ? AND LOWER(TRIM(username)) = LOWER(?) AND TRIM(primary_mobile_no) != ? LIMIT 1");
            if (!$stmt) {
                $conn->close();
                sendResponse(false, "Unable to validate the customer username.", [], [], 500);
            }
            $stmt->bind_param("iss", $platformId, $username, $primaryMobile);
            if (!$stmt->execute()) {
                $stmt->close();
                $conn->close();
                sendResponse(false, "Unable to validate the customer username.", [], [], 500);
            }
        }
        if ($username !== '' && $stmt->get_result()->num_rows > 0) {
            $stmt->close();
            $conn->close();
            sendResponse(false, "Username already exists with a different mobile number.", [], [], 409);
        }
        if ($username !== '') {
            $stmt->close();
        }
        $personName = $username;
        $personStatus = 'New Customer';
        $customer_id = null;
    } else {
        $customer_id = (int)($data->customer_id ?? 0);
        if ($customer_id <= 0) {
            $conn->close();
            sendResponse(false, "Select Customer is required", [], [], 400);
        }
        // Verify Customer Exists
        $custStmt = $conn->prepare(
            "SELECT id, platform_id, username, primary_mobile_no, secondary_mobile_no,
                    email, location, pincode, status
             FROM customers WHERE id = ?"
        );
        $custStmt->bind_param("i", $customer_id);
        $custStmt->execute();
        $custRow = $custStmt->get_result()->fetch_assoc();
        $custStmt->close();

        if (!$custRow) {
            $conn->close();
            sendResponse(false, "Selected Customer not found", [], [], 404);
        }
        $personName = $custRow['username'];
        $personStatus = $custRow['status'];
    }
}

if ($courier_to_person !== 'Customer' && isset($data->new_customer_data) && is_object($data->new_customer_data)) {
    $newCustomerData = $data->new_customer_data;
}

try {
    validateCourierPaymentWorkflow(
        $newCustomerData ? json_decode(json_encode($newCustomerData), true) : null,
        $courier_to_person,
        $conn,
        $isEmployeeRequest
    );
} catch (InvalidArgumentException $e) {
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 400);
}

try {
    $courierDetails = courierRequestDetails($data, null, true);
} catch (InvalidArgumentException $e) {
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 400);
}

$asset_type = trim((string)($data->asset_type ?? ''));
if (!in_array($asset_type, ['device', 'sim', 'both'], true)) {
    $conn->close();
    sendResponse(false, "Valid Asset Type (Device, SIM, or Both Devices & SIMs) is required", [], [], 400);
}

// Build $deviceItems list
$deviceItems = [];
if ($asset_type === 'device' || $asset_type === 'both') {
    if (isset($data->devices) && is_array($data->devices) && count($data->devices) > 0) {
        foreach ($data->devices as $devObj) {
            $mId = (int)($devObj->device_model_id ?? 0);
            $dId = (int)($devObj->device_id ?? 0);
            if ($isEmployeeRequest && $courier_to_person === 'Customer') {
                if ($mId <= 0) {
                    $conn->close();
                    sendResponse(false, 'Select a device model for every device in a customer courier request.', [], [], 400);
                }
                $deviceItems[] = [
                    'device_model_id' => $mId,
                    'device_id' => 0,
                    'vehicle_index' => (int)($devObj->vehicle_index ?? -1)
                ];
                continue;
            }
            if ($mId > 0 && $dId > 0) {
                $deviceItems[] = [
                    'device_model_id' => $mId,
                    'device_id' => $dId,
                    'vehicle_index' => (int)($devObj->vehicle_index ?? -1)
                ];
            }
            if ($isEmployeeRequest && $courier_to_person !== 'Customer' && $mId > 0 && $dId <= 0) {
                $autoDeviceStmt = $conn->prepare(
                    "SELECT d.id
                     FROM devices d
                     WHERE d.device_model_id = ?
                       AND d.deleted_at IS NULL
                       AND LOWER(TRIM(COALESCE(d.status, ''))) = 'available'
                       AND NOT EXISTS (
                           SELECT 1 FROM courier_requests pending
                           WHERE pending.device_id = d.id
                             AND pending.approval_status = 'Pending Approval'
                       )
                     ORDER BY d.id ASC
                     LIMIT 1
                     FOR UPDATE"
                );
                if (!$autoDeviceStmt) {
                    $conn->close();
                    sendResponse(false, 'Unable to allocate an available device.', [], [], 500);
                }
                $autoDeviceStmt->bind_param('i', $mId);
                if (!$autoDeviceStmt->execute()) {
                    $autoDeviceStmt->close();
                    $conn->close();
                    sendResponse(false, 'Unable to allocate an available device.', [], [], 500);
                }
                $autoDevice = $autoDeviceStmt->get_result()->fetch_assoc();
                $autoDeviceStmt->close();
                $dId = (int) ($autoDevice['id'] ?? 0);
                if ($dId > 0) {
                    $deviceItems[] = [
                        'device_model_id' => $mId,
                        'device_id' => $dId,
                        'vehicle_index' => (int)($devObj->vehicle_index ?? -1)
                    ];
                }
            }
        }
    } elseif (!empty($data->device_id) && !empty($data->device_model_id)) {
        $deviceItems[] = [
            'device_model_id' => (int)$data->device_model_id,
            'device_id' => (int)$data->device_id,
            'vehicle_index' => 0
        ];
    }

    if (empty($deviceItems)) {
        $conn->close();
        sendResponse(false, "Device Model and IMEI No are required for all Device rows.", [], [], 400);
    }
}

// Build $simItems list
$simItems = [];
if ($asset_type === 'sim' || $asset_type === 'both') {
    if (isset($data->sims) && is_array($data->sims) && count($data->sims) > 0) {
        foreach ($data->sims as $simObj) {
            $sType = trim((string)($simObj->sim_type ?? ''));
            $sId = (int)($simObj->sim_id ?? 0);
            $voiceSim = filter_var($simObj->voice_sim ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isEmployeeRequest && $sType !== '' && $sId <= 0) {
                $autoSimStmt = $conn->prepare(
                    "SELECT s.id
                     FROM sims s
                     WHERE LOWER(TRIM(COALESCE(s.sim_type, ''))) = LOWER(TRIM(?))
                       AND s.deleted_at IS NULL
                       AND LOWER(TRIM(COALESCE(s.status, ''))) = 'available'
                       AND NOT EXISTS (
                           SELECT 1 FROM courier_requests pending
                           WHERE pending.sim_id = s.id
                             AND pending.approval_status = 'Pending Approval'
                       )
                     ORDER BY s.id ASC
                     LIMIT 1
                     FOR UPDATE"
                );
                if (!$autoSimStmt) {
                    $conn->close();
                    sendResponse(false, 'Unable to allocate an available SIM.', [], [], 500);
                }
                $autoSimStmt->bind_param('s', $sType);
                if (!$autoSimStmt->execute()) {
                    $autoSimStmt->close();
                    $conn->close();
                    sendResponse(false, 'Unable to allocate an available SIM.', [], [], 500);
                }
                $autoSim = $autoSimStmt->get_result()->fetch_assoc();
                $autoSimStmt->close();
                $sId = (int) ($autoSim['id'] ?? 0);
            }
            if (!empty($sType) && $sId > 0) {
                $simItems[] = [
                    'sim_type' => $sType,
                    'sim_id' => $sId,
                    'voice_sim' => $voiceSim,
                    'vehicle_index' => (int)($simObj->vehicle_index ?? -1)
                ];
            }
        }
    } elseif (!empty($data->sim_id) && !empty($data->sim_type)) {
        $simItems[] = [
            'sim_type' => trim((string)$data->sim_type),
            'sim_id' => (int)$data->sim_id,
            'vehicle_index' => 0
        ];
    }

    if (empty($simItems)) {
        $conn->close();
        sendResponse(false, "SIM Type and SIM No are required for all SIM rows.", [], [], 400);
    }
}

if ($courier_to_person === 'Customer') {
    $workflowArray = json_decode(json_encode($newCustomerData), true) ?: [];
    $vehicles = $workflowArray['vehicles'] ?? [];
    $vehicleCount = (int)($workflowArray['vehicle_count'] ?? count($vehicles));
    if ($vehicleCount <= 0 || !is_array($vehicles) || count($vehicles) !== $vehicleCount) {
        $conn->close();
        sendResponse(false, 'Total Vehicle Count must match the submitted vehicle details.', [], [], 400);
    }
    foreach (array_merge($deviceItems, $simItems) as $asset) {
        if ((int)($asset['vehicle_index'] ?? -1) < 0 ||
            (int)($asset['vehicle_index'] ?? -1) >= $vehicleCount) {
            $conn->close();
            sendResponse(false, 'Every courier asset must be assigned to a valid vehicle.', [], [], 400);
        }
    }
}

require_once __DIR__ . '/setup_table.php';

$courier_send_via = !empty($data->courier_send_via) ? trim((string)$data->courier_send_via) : null;
$validSendVias = ['St Courier', 'ST Courier', 'Professional', 'Delhivery', 'DTDC', 'Trackon'];
if ($courier_send_via !== null && !in_array($courier_send_via, $validSendVias, true)) {
    $courier_send_via = null;
}

$courier_date = trim((string)($data->courier_date ?? getTodayDate()));
$request_date = trim((string)($data->request_date ?? $data->date ?? $courier_date));

if (isFutureDate($request_date) || isFutureDate($courier_date)) {
    $conn->close();
    sendResponse(false, "Future dates are not allowed", [], [], 400);
}

$notes = trim((string)($data->notes ?? ''));
$tracking_id = !empty($data->tracking_id) ? trim((string)$data->tracking_id) : null;
$courier_status = 'Pending';
$courier_reason = !empty($data->courier_reason) ? trim((string)$data->courier_reason) : null;

// Validate Device Availability & Duplicate Protection
$validatedDevices = [];
foreach ($deviceItems as $idx => $dItem) {
    $dId = $dItem['device_id'];
    $mId = $dItem['device_model_id'];

    if ($dId <= 0 && $isEmployeeRequest && $courier_to_person === 'Customer') {
        $modelCheck = $conn->prepare("SELECT device_type FROM device_types WHERE id = ?");
        if (!$modelCheck) {
            $conn->close();
            sendResponse(false, 'Unable to validate the selected device model.', [], [], 500);
        }
        $modelCheck->bind_param('i', $mId);
        if (!$modelCheck->execute()) {
            $modelCheck->close();
            $conn->close();
            sendResponse(false, 'Unable to validate the selected device model.', [], [], 500);
        }
        $modelResult = $modelCheck->get_result()->fetch_assoc();
        $modelCheck->close();
        if (!$modelResult) {
            $conn->close();
            sendResponse(false, "Selected Device Model #" . ($idx + 1) . " not found", [], [], 404);
        }
        $validatedDevices[] = [
            'device_model_id' => $mId,
            'device_id' => 0,
            'model_name' => $modelResult['device_type'],
            'imei_no' => ''
        ];
        continue;
    }

    $devCheck = $conn->prepare("
        SELECT d.id, d.status, d.device_model_id, dt.device_type AS model_name, d.imei_no 
        FROM devices d 
        JOIN device_types dt ON dt.id = d.device_model_id 
        WHERE d.id = ?
          AND d.deleted_at IS NULL
        FOR UPDATE
    ");
    $devCheck->bind_param("i", $dId);
    $devCheck->execute();
    $devResult = $devCheck->get_result()->fetch_assoc();
    $devCheck->close();

    if (!$devResult) {
        $conn->close();
        sendResponse(false, "Selected Device #" . ($idx + 1) . " not found", [], [], 404);
    }

    if ((int)$devResult['device_model_id'] !== $mId) {
        $conn->close();
        sendResponse(false, "IMEI for Device #" . ($idx + 1) . " does not match the selected Device Model", [], [], 400);
    }

    $pendingCheck = $conn->prepare("SELECT id FROM courier_requests WHERE device_id = ? AND approval_status = 'Pending Approval'");
    $pendingCheck->bind_param("i", $dId);
    $pendingCheck->execute();
    $isPending = $pendingCheck->get_result()->num_rows > 0;
    $pendingCheck->close();

    if ($isPending || $devResult['status'] === 'reserved') {
        $conn->close();
        sendResponse(false, "Device #" . ($idx + 1) . " (IMEI: {$devResult['imei_no']}) is already reserved in a pending Courier request.", [], [], 400);
    }

    if ($devResult['status'] !== 'available') {
        $conn->close();
        sendResponse(false, "Device #" . ($idx + 1) . " (IMEI: {$devResult['imei_no']}) is already {$devResult['status']}.", [], [], 400);
    }

    $validatedDevices[] = [
        'device_model_id' => $mId,
        'device_id' => $dId,
        'model_name' => $devResult['model_name'],
        'imei_no' => $devResult['imei_no']
    ];
}

// Validate SIM Availability & Duplicate Protection
$validatedSims = [];
foreach ($simItems as $idx => $sItem) {
    $sId = $sItem['sim_id'];
    $sType = $sItem['sim_type'];
    $voiceSim = filter_var($sItem['voice_sim'] ?? false, FILTER_VALIDATE_BOOLEAN);

    $simCheck = $conn->prepare("
        SELECT id, status, sim_no, sim_type 
        FROM sims 
        WHERE id = ?
          AND deleted_at IS NULL
        FOR UPDATE
    ");
    $simCheck->bind_param("i", $sId);
    $simCheck->execute();
    $simResult = $simCheck->get_result()->fetch_assoc();
    $simCheck->close();

    if (!$simResult) {
        $conn->close();
        sendResponse(false, "Selected SIM #" . ($idx + 1) . " not found", [], [], 404);
    }

    if (!empty($simResult['sim_type']) && strtolower(trim($simResult['sim_type'])) !== strtolower(trim($sType))) {
        $conn->close();
        sendResponse(false, "SIM No for SIM #" . ($idx + 1) . " does not match the selected SIM Type", [], [], 400);
    }

    $pendingSimCheck = $conn->prepare("SELECT id FROM courier_requests WHERE sim_id = ? AND approval_status = 'Pending Approval'");
    $pendingSimCheck->bind_param("i", $sId);
    $pendingSimCheck->execute();
    $isSimPending = $pendingSimCheck->get_result()->num_rows > 0;
    $pendingSimCheck->close();

    if ($isSimPending || $simResult['status'] === 'reserved') {
        $conn->close();
        sendResponse(false, "SIM #" . ($idx + 1) . " (No: {$simResult['sim_no']}) is already reserved in a pending Courier request.", [], [], 400);
    }

    if ($simResult['status'] !== 'available') {
        $conn->close();
        sendResponse(false, "SIM #" . ($idx + 1) . " (No: {$simResult['sim_no']}) is already {$simResult['status']}.", [], [], 400);
    }

    $validatedSims[] = [
        'sim_type' => $voiceSim ? 'Voice' : $sType,
        'sim_id' => $sId,
        'sim_no' => $simResult['sim_no'],
        'voice_sim' => $voiceSim
    ];
}

// Begin DB Transaction
$conn->begin_transaction();

try {
    foreach ($validatedSims as $validatedSim) {
        if ($validatedSim['voice_sim']) {
            convertSimToVoice($conn, (int) $validatedSim['sim_id']);
        }
    }

    $requested_by_user_id = (int)($currentUser['user_id'] ?? 0);
    $requested_by_name = (string)($currentUser['username'] ?? 'Admin');

    $totalDevices = count($validatedDevices);
    $totalSims = count($validatedSims);
    $totalItems = 1;
    if ($asset_type === 'device') $totalItems = max(1, $totalDevices);
    elseif ($asset_type === 'sim') $totalItems = max(1, $totalSims);
    elseif ($asset_type === 'both') $totalItems = max(1, max($totalDevices, $totalSims));

    $firstRequestId = null;
    $requestCode = '';
    $createdRequestIds = [];

    for ($i = 0; $i < $totalItems; $i++) {
        $curDev = $validatedDevices[$i] ?? null;
        $curSim = $validatedSims[$i] ?? null;

        $curDevModelId = $curDev ? $curDev['device_model_id'] : null;
        $curDeviceId = $curDev ? $curDev['device_id'] : null;

        $curSimType = $curSim ? $curSim['sim_type'] : null;
        $curSimId = $curSim ? $curSim['sim_id'] : null;

        $isNewCustInt = $is_new_customer ? 1 : 0;
        $newCustDataStr = $newCustomerData !== null ? json_encode($newCustomerData) : null;

        $insertSql = "
            INSERT INTO courier_requests (
                courier_to_person, dealer_id, technician_id, customer_id, is_new_customer, new_customer_data,
                asset_type, device_count, device_model_id, device_id, 
                sim_count, sim_type, sim_id, software, request_date, notes, courier_date, 
                tracking_id, courier_send_via, courier_status, courier_reason, approval_status, 
                requested_by_user_id, requested_by_name
            ) VALUES (
                ?, NULLIF(?, 0), NULLIF(?, 0), NULLIF(?, 0), ?, ?,
                ?, ?, NULLIF(?, 0), NULLIF(?, 0), 
                ?, ?, NULLIF(?, 0), ?, ?, ?, ?, 
                ?, ?, ?, ?, 'Pending Approval', 
                ?, ?
            )
        ";

        $stmt = $conn->prepare($insertSql);
        if (!$stmt) {
            throw new Exception("Failed to prepare courier request insert: " . $conn->error);
        }

        $stmt->bind_param(
            "siiiissiiiisissssssssis",
            $courier_to_person,
            $dealer_id,
            $technician_id,
            $customer_id,
            $isNewCustInt,
            $newCustDataStr,
            $asset_type,
            $totalDevices,
            $curDevModelId,
            $curDeviceId,
            $totalSims,
            $curSimType,
            $curSimId,
            $software,
            $request_date,
            $notes,
            $courier_date,
            $tracking_id,
            $courier_send_via,
            $courier_status,
            $courier_reason,
            $requested_by_user_id,
            $requested_by_name
        );

        if (!$stmt->execute()) {
            throw new Exception("Failed to save courier request: " . $stmt->error);
        }

        $rowId = $stmt->insert_id;
        $stmt->close();
        $createdRequestIds[] = (int) $rowId;
        saveCourierRequestDetails($conn, $rowId, $courierDetails);

        if ($i === 0) {
            $firstRequestId = $rowId;
            $requestCode = 'CR-' . str_pad((string)$rowId, 4, '0', STR_PAD_LEFT);
        }

        // Update request_code for all inserted rows in this batch
        $updCode = $conn->prepare("UPDATE courier_requests SET request_code = ? WHERE id = ?");
        $updCode->bind_param("si", $requestCode, $rowId);
        $updCode->execute();
        $updCode->close();

        // The courier_requests row is the reservation link for every request type.
        if ($curDeviceId) {
            $updDev = $conn->prepare("UPDATE devices SET status = 'reserved' WHERE id = ? AND status = 'available'");
            $updDev->bind_param("i", $curDeviceId);
            if (!$updDev->execute() || $updDev->affected_rows !== 1) {
                throw new Exception("Selected Device is no longer available to reserve.");
            }
            $updDev->close();
        }

        if ($curSimId) {
            $updSim = $conn->prepare("UPDATE sims SET status = 'reserved' WHERE id = ? AND status = 'available'");
            $updSim->bind_param("i", $curSimId);
            if (!$updSim->execute() || $updSim->affected_rows !== 1) {
                throw new Exception("Selected SIM is no longer available to reserve.");
            }
            $updSim->close();
        }

        if ($courier_to_person === 'Customer') {
            foreach ([
                ['device', $curDev],
                ['sim', $curSim]
            ] as [$assignedType, $assignedAsset]) {
                if (!$assignedAsset) {
                    continue;
                }
                $vehicleIndex = (int)($assignedAsset['vehicle_index'] ?? 0);
                $assignmentStmt = $conn->prepare(
                    'INSERT INTO courier_request_asset_assignments
                        (request_id, asset_type, vehicle_index)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE vehicle_index = VALUES(vehicle_index)'
                );
                if (!$assignmentStmt) {
                    throw new Exception('Failed to prepare courier asset vehicle assignment: ' . $conn->error);
                }
                $assignmentStmt->bind_param('isi', $rowId, $assignedType, $vehicleIndex);
                if (!$assignmentStmt->execute()) {
                    $assignmentStmt->close();
                    throw new Exception('Failed to save courier asset vehicle assignment.');
                }
                $assignmentStmt->close();
            }
        }
    }

    // Write Generic History Audit
    $allImeisStr = implode(', ', array_column($validatedDevices, 'imei_no'));
    $allModelsStr = implode(', ', array_unique(array_column($validatedDevices, 'model_name')));
    $allSimsStr = implode(', ', array_column($validatedSims, 'sim_no'));
    $allSimTypesStr = implode(', ', array_unique(array_column($validatedSims, 'sim_type')));

    $auditData = [
        'request_id' => $requestCode,
        'courier_to_person' => $courier_to_person,
        'recipient' => $personName,
        'recipient_status' => $personStatus,
        'asset_type' => $asset_type,
        'device_count' => $totalDevices,
        'device_model' => $allModelsStr,
        'imei_no' => $allImeisStr,
        'sim_count' => $totalSims,
        'sim_type' => $allSimTypesStr,
        'sim_no' => $allSimsStr,
        'software' => $software,
        'request_date' => $request_date,
        'courier_date' => $courier_date,
        'tracking_id' => $tracking_id,
        'courier_send_via' => $courier_send_via,
        'courier_status' => $courier_status,
        'courier_reason' => $courier_reason,
        'approval_status' => 'Pending Approval',
        'notes' => $notes
    ];

    writeAudit($conn, $firstRequestId, 'Courier', 'Courier Request Created', 'record_snapshot', null, $auditData, $currentUser);

    $conn->commit();
    $conn->close();

    $successMessage = $isEmployeeRequest
        && $courier_to_person === 'Customer'
        && in_array($asset_type, ['device', 'both'], true)
        ? 'Courier request created successfully. The approver will select the device IMEI while editing.'
        : 'Courier request created successfully and asset reserved.';
    sendResponse(true, $successMessage, [
        "id" => $firstRequestId,
        "request_code" => $requestCode
    ]);

} catch (Exception $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
