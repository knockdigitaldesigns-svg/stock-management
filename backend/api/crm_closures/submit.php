<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/sale_amount_device_types.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requirePermission('crm_closures.add');
$userId = (int) ($currentUser['user_id'] ?? 0);
$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid request payload.', [], [], 400);
}

$leadId = filter_var($data->lead_id ?? null, FILTER_VALIDATE_INT);
$platformId = filter_var($data->platform_id ?? null, FILTER_VALIDATE_INT);
$customerNumber = trim((string) ($data->customer_number ?? ''));
$username = trim((string) ($data->username ?? ''));
$vehicleType = trim((string) ($data->vehicle_type ?? ''));
$vehicleNumber = strtoupper(trim((string) ($data->vehicle_number ?? '')));
$commitmentDate = trim((string) ($data->commitment_date ?? ''));
$location = trim((string) ($data->location ?? ''));
$pincode = trim((string) ($data->pincode ?? ''));
$deviceType = trim((string) ($data->device_type ?? ''));
$validityMonths = filter_var($data->validity_months ?? null, FILTER_VALIDATE_INT);
$deviceCount = filter_var($data->device_count ?? null, FILTER_VALIDATE_INT);
$saleAmountId = filter_var($data->sale_amount_id ?? null, FILTER_VALIDATE_INT);
$amountStatus = trim((string) ($data->amount_status ?? ''));
$amountPaidInput = trim((string) ($data->amount_paid ?? ''));
$appNameProvided = property_exists($data, 'app_name');
$appName = $appNameProvided ? trim((string) $data->app_name) : null;

if ($leadId === false || $leadId <= 0 || $platformId === false || $platformId <= 0) {
    sendResponse(false, 'A valid lead and platform are required.', [], [], 400);
}
if ($username === '' || !preg_match('/^[a-zA-Z0-9._-]{1,100}$/', $username)) {
    sendResponse(false, 'Enter a valid username using letters, numbers, dot, underscore, or hyphen.', [], [], 400);
}
if (!preg_match('/^\d{10}$/', $customerNumber)) {
    sendResponse(false, 'Enter a valid 10-digit Customer Mobile Number.', [], [], 400);
}
if ($vehicleType === '' || mb_strlen($vehicleType) > 100) {
    sendResponse(false, 'A valid vehicle type is required.', [], [], 400);
}
if ($commitmentDate === '' ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $commitmentDate) ||
    !checkdate((int) substr($commitmentDate, 5, 2), (int) substr($commitmentDate, 8, 2), (int) substr($commitmentDate, 0, 4))) {
    sendResponse(false, 'A valid commitment date is required.', [], [], 400);
}
if ($location === '' || mb_strlen($location) > 150 || !preg_match('/^\d{6}$/', $pincode)) {
    sendResponse(false, 'Location and a valid 6-digit pincode are required.', [], [], 400);
}
if ($deviceType === '' || mb_strlen($deviceType) > 100 ||
    $deviceCount === false || $deviceCount <= 0 || $deviceCount > 65535) {
    sendResponse(false, 'A device type and positive device count are required.', [], [], 400);
}
if ($validityMonths === false || $validityMonths <= 0) {
    sendResponse(false, 'Select a valid SIM validity.', [], [], 400);
}
$vehicleNumbers = crmClosureParseVehicleNumbers($vehicleNumber);
if (count($vehicleNumbers) === 0) {
    sendResponse(false, 'Enter at least one vehicle number.', [], [], 400);
}
if (strlen($vehicleNumber) > 65535) {
    sendResponse(false, 'The combined vehicle numbers exceed the supported limit.', [], [], 400);
}
if (count($vehicleNumbers) > $deviceCount) {
    sendResponse(false, 'Enter no more vehicle numbers than the device count.', [], [], 400);
}
if (count(array_unique($vehicleNumbers)) !== count($vehicleNumbers)) {
    sendResponse(false, 'Each device must have a different vehicle number.', [], [], 400);
}
foreach ($vehicleNumbers as $number) {
    if ($number === '' || mb_strlen($number) > 10) {
        sendResponse(false, 'Enter one valid vehicle number per comma-separated entry.', [], [], 400);
    }
}
$vehicleNumber = implode(',', $vehicleNumbers);
if ($saleAmountId === false || $saleAmountId <= 0) {
    sendResponse(false, 'Select a preset price for the selected device type.', [], [], 400);
}
if (!in_array($amountStatus, ['Paid', 'Not Paid', 'Partially Paid'], true)) {
    sendResponse(false, 'Select a valid payment status.', [], [], 400);
}
if ($amountPaidInput === '' && $amountStatus !== 'Not Paid') {
    sendResponse(false, 'Enter a valid amount paid.', [], [], 400);
}

$canViewAll = crmClosureCanViewAllLeads($userId);
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$amountPaidColumn = $conn->query("SHOW COLUMNS FROM crm_lead_closure_forms LIKE 'amount_paid'");
if ($amountPaidColumn && $amountPaidColumn->num_rows === 0) {
    if (!$conn->query("ALTER TABLE crm_lead_closure_forms ADD COLUMN amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER amount_status")) {
        $conn->close();
        sendResponse(false, 'Unable to prepare the CRM payment status schema.', [], [], 500);
    }
}
$vehicleNumberColumn = $conn->query("SHOW COLUMNS FROM crm_lead_closure_forms LIKE 'vehicle_number'");
if (!$vehicleNumberColumn) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to inspect the CRM vehicle number schema: ' . $error, [], [], 500);
}
$vehicleNumberDefinition = $vehicleNumberColumn->fetch_assoc();
if (!$vehicleNumberDefinition) {
    $conn->close();
    sendResponse(false, 'The CRM vehicle number schema is unavailable.', [], [], 500);
}
if (!preg_match('/^(tinytext|text|mediumtext|longtext)$/i', (string) $vehicleNumberDefinition['Type'])) {
    if (!$conn->query('ALTER TABLE crm_lead_closure_forms MODIFY COLUMN vehicle_number TEXT DEFAULT NULL')) {
        $error = $conn->error;
        $conn->close();
        sendResponse(false, 'Unable to expand the CRM vehicle number schema: ' . $error, [], [], 500);
    }
}
crmClosureRequireWorkflowSchema($conn);
requireSaleAmountDeviceTypeMappingSchema($conn);
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin closure submission: ' . $error, [], [], 500);
}

try {
    $lead = crmClosureLeadForUpdate($conn, $leadId, $userId, $canViewAll);
    if (!$lead) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Lead not found.', [], [], 404);
    }
    if ($lead['status_type'] !== 'Resolved' || $lead['status_state'] !== 'Active') {
        throw new DomainException('Only leads with an active Resolved status can be converted.');
    }

    $platformStmt = $conn->prepare("SELECT id FROM platforms WHERE id = ? AND status = 'Active' LIMIT 1");
    if (!$platformStmt) {
        throw new RuntimeException('Unable to prepare platform validation: ' . $conn->error);
    }
    $platformStmt->bind_param('i', $platformId);
    if (!$platformStmt->execute()) {
        $error = $platformStmt->error;
        $platformStmt->close();
        throw new RuntimeException('Unable to validate platform: ' . $error);
    }
    if ($platformStmt->get_result()->num_rows === 0) {
        $platformStmt->close();
        throw new DomainException('Select an active platform.');
    }
    $platformStmt->close();

    $customerMatch = crmClosureFindCustomerMatch(
        $conn,
        (int) $platformId,
        $username,
        $customerNumber,
        true
    );
    if ($customerMatch['conflict']) {
        throw new DomainException($customerMatch['message']);
    }
    if ($customerMatch['customer']) {
        $username = (string) $customerMatch['customer']['username'];
    }

    if (!crmClosureIsActiveMasterValue($conn, 'vehicle_types', 'vehicle_type', $vehicleType)) {
        throw new DomainException('Select an available vehicle type.');
    }
    if (!crmClosureIsActiveMasterValue($conn, 'device_types', 'device_type', $deviceType)) {
        throw new DomainException('Select an available device type.');
    }
    $validityStmt = $conn->prepare(
        "SELECT id
         FROM sim_validities
         WHERE months = ? AND status = 'active'
         LIMIT 1"
    );
    if (!$validityStmt) {
        throw new RuntimeException('Unable to prepare SIM validity validation: ' . $conn->error);
    }
    $validityStmt->bind_param('i', $validityMonths);
    if (!$validityStmt->execute()) {
        $error = $validityStmt->error;
        $validityStmt->close();
        throw new RuntimeException('Unable to validate SIM validity: ' . $error);
    }
    if ($validityStmt->get_result()->num_rows === 0) {
        $validityStmt->close();
        throw new DomainException('Select an active SIM validity from Master Settings.');
    }
    $validityStmt->close();
    $priceStmt = $conn->prepare(
        "SELECT sa.sale_amount
         FROM sale_amounts sa
         INNER JOIN sale_amount_device_types mapping ON mapping.sale_amount_id = sa.id
         INNER JOIN device_types dt ON dt.id = mapping.device_type_id
         WHERE sa.id = ? AND dt.device_type = ? AND sa.status = 'Active'
         LIMIT 1"
    );
    if (!$priceStmt) {
        throw new RuntimeException('Unable to prepare device type price validation: ' . $conn->error);
    }
    $priceStmt->bind_param('is', $saleAmountId, $deviceType);
    if (!$priceStmt->execute()) {
        $error = $priceStmt->error;
        $priceStmt->close();
        throw new RuntimeException('Unable to validate device type price: ' . $error);
    }
    $price = $priceStmt->get_result()->fetch_assoc();
    $priceStmt->close();
    if (!$price || (float) $price['sale_amount'] <= 0) {
        throw new DomainException('Select an active preset price mapped to the selected device type.');
    }
    $totalAmount = (float) $price['sale_amount'] * $deviceCount;
    if ($totalAmount > 9999999999.99) {
        throw new DomainException('The total sale amount exceeds the allowed limit.');
    }
    $amount = number_format($totalAmount, 2, '.', '');
    if ($amountStatus === 'Paid') {
        $amountPaid = $totalAmount;
    } elseif ($amountStatus === 'Not Paid') {
        $amountPaid = 0.0;
    } else {
        if (!is_numeric($amountPaidInput)) {
            throw new DomainException('Enter a valid Amount Paid.');
        }
        $amountPaid = round((float) $amountPaidInput, 2);
        if ($amountPaid <= 0 || $amountPaid >= $totalAmount) {
            throw new DomainException('Amount Paid must be greater than zero and less than the Total Sale Amount.');
        }
    }

    $existingStmt = $conn->prepare('SELECT * FROM crm_lead_closure_forms WHERE lead_id = ? LIMIT 1 FOR UPDATE');
    if (!$existingStmt) {
        throw new RuntimeException('Unable to prepare duplicate submission check: ' . $conn->error);
    }
    $existingStmt->bind_param('i', $leadId);
    if (!$existingStmt->execute()) {
        $error = $existingStmt->error;
        $existingStmt->close();
        throw new RuntimeException('Unable to check existing closure submission: ' . $error);
    }
    $existing = $existingStmt->get_result()->fetch_assoc();
    $existingStmt->close();
    if ($existing && in_array($existing['submission_status'], ['Submitted', 'Pending Approval', 'Approved'], true)) {
        throw new DomainException('A closure submission is already pending approval or approved.');
    }
    if ($existing && !empty($existing['customer_id'])) {
        throw new DomainException('This lead is already linked to a customer.');
    }
    if (!$appNameProvided && $existing) {
        $appName = $existing['app_name'];
    }

    $closure = [
        'platform_id' => $platformId,
        'customer_number' => $customerNumber,
        'username' => $username,
        'vehicle_type' => $vehicleType,
        'vehicle_number' => $vehicleNumber,
        'commitment_date' => $commitmentDate,
        'location' => $location,
        'pincode' => $pincode,
        'device_type' => $deviceType,
        'validity_months' => $validityMonths,
        'device_count' => $deviceCount,
        'amount' => $amount,
        'amount_status' => $amountStatus,
        'amount_paid' => $amountPaid,
        'app_name' => $appName,
        'submission_status' => 'Pending Approval',
        'customer_id' => null,
        'rejection_reason' => null
    ];
    if ($existing) {
        $oldSnapshot = crmClosureSnapshot($existing);
        $stmt = $conn->prepare(
            "UPDATE crm_lead_closure_forms
             SET platform_id = ?, customer_number = ?, username = ?, vehicle_type = ?,
                 vehicle_number = ?, commitment_date = ?, location = ?, pincode = ?,
                 device_type = ?, validity_months = ?, device_count = ?, amount = ?, amount_status = ?, amount_paid = ?,
                 app_name = ?, submission_status = 'Pending Approval',
                 submitted_by_user_id = ?, submitted_at = CURRENT_TIMESTAMP,
                 approved_by_user_id = NULL, approved_at = NULL, reviewed_at = NULL,
                 reviewed_by_user_id = NULL, rejection_reason = NULL
             WHERE id = ? AND submission_status = 'Rejected' AND customer_id IS NULL"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare closure resubmission: ' . $conn->error);
        }
        $closureId = (int) $existing['id'];
        $stmt->bind_param(
            'i' . str_repeat('s', 8) . 'iidsdsii',
            $platformId,
            $customerNumber,
            $username,
            $vehicleType,
            $vehicleNumber,
            $commitmentDate,
            $location,
            $pincode,
            $deviceType,
            $validityMonths,
            $deviceCount,
            $amount,
            $amountStatus,
            $amountPaid,
            $appName,
            $userId,
            $closureId
        );
    } else {
        $oldSnapshot = null;
        $stmt = $conn->prepare(
            "INSERT INTO crm_lead_closure_forms
                (lead_id, platform_id, customer_number, username, vehicle_type, vehicle_number,
                 commitment_date, location, pincode, device_type, validity_months, device_count,
                 amount, amount_status, amount_paid, app_name, submission_status,
                 submitted_by_user_id, submitted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Approval', ?, CURRENT_TIMESTAMP)"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare closure submission: ' . $conn->error);
        }
        $stmt->bind_param(
            'ii' . str_repeat('s', 8) . 'iidsdsi',
            $leadId,
            $platformId,
            $customerNumber,
            $username,
            $vehicleType,
            $vehicleNumber,
            $commitmentDate,
            $location,
            $pincode,
            $deviceType,
            $validityMonths,
            $deviceCount,
            $amount,
            $amountStatus,
            $amountPaid,
            $appName,
            $userId
        );
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to save closure submission: ' . $error);
    }
    if ($existing && $stmt->affected_rows !== 1) {
        $stmt->close();
        throw new DomainException('The rejected closure could not be resubmitted. Refresh the page and try again.');
    }
    if (!$existing) {
        $closureId = $conn->insert_id;
    }
    $stmt->close();

    crmClosureWriteHistory(
        $conn,
        $leadId,
        $existing ? 'Closure Resubmitted' : 'Closure Submitted',
        $oldSnapshot,
        ['closure_id' => $closureId] + $closure,
        $currentUser
    );
    crmCreateNotification(
        $conn,
        $userId,
        'lead_closure_submitted',
        'Lead Closure Submitted',
        'Your closure for ' . $lead['lead_name'] . ' was submitted and is awaiting review.',
        'Normal',
        'lead_closure',
        $closureId,
        'lead_closure_submitted:' . $closureId,
        $leadId,
        null,
        $closureId
    );
    crmClosureNotifyApprovers($conn, $closureId, (string) $lead['lead_name']);
    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit closure submission: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, 'Closure submitted for approval.', ['id' => $closureId]);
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
