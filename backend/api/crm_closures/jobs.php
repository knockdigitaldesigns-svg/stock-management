<?php

// Load the database class and shared CRM helpers before using them.
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/common.php';

ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/jobs_debug.log');
error_reporting(E_ALL);

register_shutdown_function(function () {
    $error = error_get_last();

    if ($error !== null) {
        error_log(
            '[JOBS FATAL] ' .
            print_r($error, true)
        );
    }
});

error_log('[JOBS DEBUG] STEP 1: API started');

$conn = (new Database())->getConnection();
error_log('[JOBS DEBUG] STEP 2: Database connected');

crmClosureRequireInstallationAssignmentSchema($conn);
error_log('[JOBS DEBUG] STEP 3: Assignment schema checked');

crmClosureRequireMultiDeviceSchema($conn);
error_log('[JOBS DEBUG] STEP 4: Multi-device schema checked');


function crmClosureLoadAvailableInstallerStock($conn, string $ownerType, int $ownerId): array
{
    $availableDevices = [];
    $availableSims = [];
    error_log('[JOBS DEBUG] STOCK START owner=' . $ownerType . ':' . $ownerId . ' connected=' . (mysqli_ping($conn) ? 'yes' : 'no'));
    error_log('[JOBS DEBUG] STOCK DEVICE QUERY: preparing');
    $deviceStmt = $conn->prepare(
        "SELECT d.id, d.imei_no, dt.device_type
         FROM devices d
         INNER JOIN stock_allocations sa ON sa.id = (
             SELECT sa_latest.id
             FROM stock_allocations sa_latest
             WHERE sa_latest.device_id = d.id
             ORDER BY sa_latest.created_at DESC, sa_latest.id DESC
             LIMIT 1
         )
         LEFT JOIN device_types dt ON dt.id = d.device_model_id
         WHERE sa.owner_type = ? AND sa.owner_id = ?
           AND LOWER(COALESCE(d.status, '')) = 'allocated'
           AND d.deleted_at IS NULL
           AND NOT EXISTS (
               SELECT 1 FROM stock_transactions st
               WHERE st.device_id = d.id AND st.transaction_type = 'USE'
           )
           AND NOT EXISTS (
               SELECT 1 FROM customer_vehicle_details cvd
               WHERE cvd.device_id = d.id
                  OR BINARY cvd.imei_no = BINARY d.imei_no
           )
           AND NOT EXISTS (
               SELECT 1 FROM crm_closure_installation_devices cid
               WHERE cid.device_id = d.id
                  OR BINARY cid.imei_no = BINARY d.imei_no
           )
         ORDER BY d.imei_no ASC"
    );
    if (!$deviceStmt) {
        error_log('[JOBS ERROR] DEVICE PREPARE FAILED: ' . $conn->error);
        throw new RuntimeException('Unable to prepare available device stock lookup: ' . $conn->error);
    }
    error_log('[JOBS DEBUG] STOCK DEVICE QUERY: prepared');
    $deviceStmt->bind_param('si', $ownerType, $ownerId);
    if (!$deviceStmt->execute()) {
        $error = $deviceStmt->error;
        error_log('[JOBS ERROR] DEVICE EXECUTE FAILED: ' . $error . ' | connection=' . $conn->connect_errno . ':' . $conn->connect_error);
        $deviceStmt->close();
        throw new RuntimeException('Unable to load available device stock: ' . $error);
    }
    error_log('[JOBS DEBUG] STOCK DEVICE QUERY: executed');
    $deviceResult = $deviceStmt->get_result();
    while ($option = $deviceResult->fetch_assoc()) {
        $availableDevices[] = [
            'id' => (int) $option['id'],
            'imei_no' => (string) $option['imei_no'],
            'device_type' => (string) ($option['device_type'] ?? '')
        ];
    }
    $deviceStmt->close();
    error_log('[JOBS DEBUG] STOCK DEVICE QUERY: fetched ' . count($availableDevices) . ' rows');
    error_log('[JOBS DEBUG] STOCK SIM QUERY: preparing');

    $simStmt = $conn->prepare(
        "SELECT s.id, s.sim_no
         FROM stock_allocations sa
         INNER JOIN sims s ON s.id = sa.sim_id
         WHERE sa.owner_type = ?
           AND sa.owner_id = ?
           AND NOT EXISTS (
               SELECT 1
               FROM stock_allocations newer
               WHERE newer.sim_id = sa.sim_id
                 AND (
                     newer.created_at > sa.created_at
                     OR (
                         newer.created_at = sa.created_at
                         AND newer.id > sa.id
                     )
                 )
           )
           AND s.status = 'allocated'
           AND s.deleted_at IS NULL
           AND NOT EXISTS (
               SELECT 1
               FROM stock_transactions st
               WHERE st.sim_id = s.id
                 AND st.transaction_type = 'USE'
           )
           AND NOT EXISTS (
               SELECT 1
               FROM customer_vehicle_details cvd
               WHERE cvd.sim_id_1 = s.id
           )
           AND NOT EXISTS (
               SELECT 1
               FROM customer_vehicle_details cvd
               WHERE cvd.sim_id_2 = s.id
           )
           AND NOT EXISTS (
               SELECT 1
               FROM customer_vehicle_details cvd
               WHERE cvd.sim_no_1 COLLATE utf8mb4_unicode_ci = s.sim_no COLLATE utf8mb4_unicode_ci
           )
           AND NOT EXISTS (
               SELECT 1
               FROM customer_vehicle_details cvd
               WHERE cvd.sim_no_2 COLLATE utf8mb4_unicode_ci = s.sim_no COLLATE utf8mb4_unicode_ci
           )
           AND NOT EXISTS (
               SELECT 1
               FROM crm_closure_installation_devices cid
               WHERE cid.sim_id_1 = s.id
           )
           AND NOT EXISTS (
               SELECT 1
               FROM crm_closure_installation_devices cid
               WHERE cid.sim_id_2 = s.id
           )
           AND NOT EXISTS (
               SELECT 1
               FROM crm_closure_installation_devices cid
               WHERE cid.sim_no_1 COLLATE utf8mb4_unicode_ci = s.sim_no COLLATE utf8mb4_unicode_ci
           )
           AND NOT EXISTS (
               SELECT 1
               FROM crm_closure_installation_devices cid
               WHERE cid.sim_no_2 COLLATE utf8mb4_unicode_ci = s.sim_no COLLATE utf8mb4_unicode_ci
           )
         ORDER BY s.sim_no ASC"
    );
    if (!$simStmt) {
        error_log('[JOBS ERROR] SIM PREPARE FAILED: ' . $conn->error);
        throw new RuntimeException('Unable to prepare available SIM stock lookup: ' . $conn->error);
    }
    error_log('[JOBS DEBUG] STOCK SIM QUERY: prepared; executing');
    $simStmt->bind_param('si', $ownerType, $ownerId);
    if (!$simStmt->execute()) {
        $error = $simStmt->error;
        error_log('[JOBS ERROR] SIM EXECUTE FAILED: ' . $error . ' | connection=' . $conn->connect_errno . ':' . $conn->connect_error);
        $simStmt->close();
        throw new RuntimeException('Unable to load available SIM stock: ' . $error);
    }
    error_log('[JOBS DEBUG] STOCK SIM QUERY: executed');
    $simResult = $simStmt->get_result();
    while ($option = $simResult->fetch_assoc()) {
        $availableSims[] = [
            'id' => (int) $option['id'],
            'sim_no' => (string) $option['sim_no']
        ];
    }
    $simStmt->close();
    error_log('[JOBS DEBUG] STOCK SIM QUERY: fetched ' . count($availableSims) . ' rows');
    error_log('[JOBS DEBUG] STOCK COMPLETE owner=' . $ownerType . ':' . $ownerId);

    return ['devices' => $availableDevices, 'sims' => $availableSims];
}

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
if ($userId <= 0) {
    sendResponse(false, 'Invalid authenticated user.', [], [], 401);
}
requirePermission('crm_installations.view');

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireInstallationAssignmentSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);

$roleStmt = $conn->prepare(
    "SELECT COALESCE(NULLIF(r.role_name, ''), u.role, '') AS role_name
     FROM users u
     LEFT JOIN roles r ON r.id = u.role_id
     WHERE u.id = ?
     LIMIT 1"
);
if (!$roleStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to verify installation viewer role: ' . $error, [], [], 500);
}
$roleStmt->bind_param('i', $userId);
if (!$roleStmt->execute()) {
    $error = $roleStmt->error;
    $roleStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to verify installation viewer role: ' . $error, [], [], 500);
}
$viewerRole = (string) ($roleStmt->get_result()->fetch_assoc()['role_name'] ?? '');
$roleStmt->close();
$isSuperAdmin = isSuperAdminUser(null, $viewerRole);
$installerFilter = $isSuperAdmin
    ? ''
    : ' AND (
          EXISTS (
              SELECT 1
              FROM crm_closure_installation_devices assigned_item
              WHERE assigned_item.closure_id = cf.id
                AND COALESCE(assigned_item.installation_person_user_id, cf.installation_person_user_id) = ?
                AND COALESCE(assigned_item.technician_rejection_status, \'Not Rejected\') <> \'Rejected\'
          )
          OR (
              cf.installation_person_user_id = ?
              AND NOT EXISTS (
                  SELECT 1
                  FROM crm_closure_installation_devices existing_item
                  WHERE existing_item.closure_id = cf.id
              )
          )
      )';

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$countStmt = $conn->prepare(
    "SELECT COUNT(*) AS total
     FROM crm_lead_closure_forms cf
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     WHERE cf.submission_status IN ('Approved', 'Installation In Progress', 'Installation Completed', 'Customer Handoff Completed')
       " . $installerFilter
);
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare assigned installation count: ' . $error, [], [], 500);
}
if (!$isSuperAdmin) {
    $countStmt->bind_param('ii', $userId, $userId);
}
if (!$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count assigned installations: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();
$offset = ($page - 1) * $pageSize;

$stmt = $conn->prepare(
    "SELECT cf.id AS closure_id, cf.lead_id, cf.platform_id, cf.customer_id,
            cf.customer_number, cf.username, cf.vehicle_type, cf.vehicle_number,
            cf.commitment_date, cf.location, cf.pincode, cf.device_type,
            cf.validity_months, cf.device_count, cf.amount, cf.amount_status, cf.amount_paid,
            cf.installation_person_type, cf.installation_person_id,
            cf.installation_assigned_at, cf.installation_priority, cf.installation_due_at,
            cf.submission_status,
            cf.installation_datetime, cf.installation_remarks,
            cf.completion_evidence, cf.customer_vehicle_id,
            cf.customer_installation_id, cf.device_id,
            l.lead_name, l.mobile_no AS lead_mobile,
            COALESCE(NULLIF(TRIM(assigned_technician.technician_name), ''),
                     NULLIF(TRIM(assigned_dealer.dealer_name), ''),
                     cf.installation_person_type) AS installation_person_name,
            COALESCE(NULLIF(TRIM(closure_submitter.employee_name), ''),
                     NULLIF(TRIM(closure_submitter.username), ''),
            '-') AS lead_closure_person_name,
            COALESCE(NULLIF(TRIM(lead_owner.employee_name), ''),
                     NULLIF(TRIM(lead_owner.username), ''),
            '-') AS lead_owner_name,
            COALESCE(c.username, cf.username) AS customer_name,
            COALESCE(c.primary_mobile_no, NULLIF(cf.customer_number, ''), l.mobile_no) AS primary_mobile_no,
            c.secondary_mobile_no, c.location AS customer_location,
            c.pincode AS customer_pincode
     FROM crm_lead_closure_forms cf
     INNER JOIN crm_leads l ON l.id = cf.lead_id
     LEFT JOIN customers c ON c.id = cf.customer_id
     LEFT JOIN technicians assigned_technician
       ON cf.installation_person_type = 'Technician'
      AND assigned_technician.id = cf.installation_person_id
     LEFT JOIN dealers assigned_dealer
       ON cf.installation_person_type IN ('Onsite Dealer', 'Offsite Dealer')
      AND assigned_dealer.id = cf.installation_person_id
     LEFT JOIN users closure_submitter ON closure_submitter.id = cf.submitted_by_user_id
     LEFT JOIN users lead_owner ON lead_owner.id = l.assigned_user_id
     WHERE cf.submission_status IN ('Approved', 'Installation In Progress', 'Installation Completed', 'Customer Handoff Completed')
       " . $installerFilter . "
     ORDER BY cf.installation_assigned_at DESC, cf.id DESC
     LIMIT ? OFFSET ?"
);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare assigned installation list: ' . $error, [], [], 500);
}
if ($isSuperAdmin) {
    $stmt->bind_param('ii', $pageSize, $offset);
} else {
    $stmt->bind_param('iiii', $userId, $userId, $pageSize, $offset);
}
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load assigned installations: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$jobs = [];
// Cache available stock once per technician/dealer for the entire page.
$inventoryByOwner = [];
while ($row = $result->fetch_assoc()) {
    $submittedVehicleNumbers = crmClosureParseVehicleNumbers($row['vehicle_number'] ?? '');
    $rawVehicleNumber = strtoupper(trim((string) ($row['vehicle_number'] ?? '')));
    $deviceStmt = $conn->prepare(
        'SELECT item.id AS installation_device_id, item.device_sequence,
                item.customer_id, customer.username AS customer_username,
                customer.primary_mobile_no AS customer_primary_mobile_no,
                item.installation_status, item.vehicle_number, item.sale_amount,
                item.imei_no, item.sim_no_1, item.sim_no_2,
                COALESCE(NULLIF(item.validity_months, 0), NULLIF(cf.validity_months, 0)) AS validity_months,
                item.installation_datetime, item.installation_remarks,
                item.completion_evidence, item.installation_verified,
                item.verification_submission_id, item.verification_status,
                item.verification_rejection_reason,
                item.technician_rejection_status, item.technician_rejection_note,
                item.technician_rejected_at,
                item.installation_person_type AS device_installation_person_type,
                item.installation_person_id AS device_installation_person_id,
                item.installation_person_user_id AS device_installation_person_user_id,
                COALESCE(NULLIF(TRIM(device_technician.technician_name), \'\'),
                         NULLIF(TRIM(device_dealer.dealer_name), \'\')) AS device_installation_person_name,
                item.customer_vehicle_id, item.customer_installation_id, item.device_id,
                payment.total_amount, payment.amount_paid, payment.amount_pending,
                payment.payment_status, payment.payment_mode, payment.transaction_id,
                vehicle_type.vehicle_type, device_type.device_type
         FROM crm_closure_installation_devices item
         INNER JOIN crm_lead_closure_forms cf ON cf.id = item.closure_id
         LEFT JOIN customers customer ON customer.id = item.customer_id
         LEFT JOIN customer_payments payment ON payment.vehicle_id = item.customer_vehicle_id
         LEFT JOIN vehicle_types vehicle_type ON vehicle_type.id = item.vehicle_type_id
         LEFT JOIN device_types device_type ON device_type.id = item.device_model_id
         LEFT JOIN technicians device_technician
           ON COALESCE(item.installation_person_type, cf.installation_person_type) = \'Technician\'
          AND device_technician.id = COALESCE(item.installation_person_id, cf.installation_person_id)
         LEFT JOIN dealers device_dealer
           ON COALESCE(item.installation_person_type, cf.installation_person_type)
                IN (\'Onsite Dealer\', \'Offsite Dealer\')
          AND device_dealer.id = COALESCE(item.installation_person_id, cf.installation_person_id)
         WHERE item.closure_id = ?' . ($isSuperAdmin
            ? ''
            : " AND COALESCE(item.installation_person_user_id, cf.installation_person_user_id) = ?
                 AND COALESCE(item.technician_rejection_status, 'Not Rejected') <> 'Rejected'") . "
         ORDER BY item.device_sequence ASC"
    );
    if (!$deviceStmt) {
        $error = $conn->error;
        $stmt->close();
        $conn->close();
        sendResponse(false, 'Unable to prepare per-device installation list: ' . $error, [], [], 500);
    }
    $closureId = (int) $row['closure_id'];
    if ($isSuperAdmin) {
        $deviceStmt->bind_param('i', $closureId);
    } else {
        $deviceStmt->bind_param('ii', $closureId, $userId);
    }
    if (!$deviceStmt->execute()) {
        $error = $deviceStmt->error;
        $deviceStmt->close();
        $stmt->close();
        $conn->close();
        sendResponse(false, 'Unable to load per-device installation progress: ' . $error, [], [], 500);
    }
    $deviceResult = $deviceStmt->get_result();
    $devices = [];
    while ($device = $deviceResult->fetch_assoc()) {
        $device['vehicle_type'] = $device['vehicle_type'] ?: $row['vehicle_type'];
        $device['device_type'] = $device['device_type'] ?: $row['device_type'];
        $deviceSequence = (int) $device['device_sequence'];
        if (
            isset($submittedVehicleNumbers[$deviceSequence - 1]) &&
            (
                in_array((string) ($device['vehicle_number'] ?? ''), ['', $rawVehicleNumber], true) ||
                strpos((string) ($device['vehicle_number'] ?? ''), ',') !== false
            )
        ) {
            $device['vehicle_number'] = $submittedVehicleNumbers[$deviceSequence - 1];
        }
        if (empty($device['device_installation_person_name'])) {
            $device['device_installation_person_name'] = $row['installation_person_name'];
        }
        $devices[] = $device;
    }
    $deviceStmt->close();
    if (!$isSuperAdmin && isset($devices[0]['device_installation_person_name'])) {
        $row['installation_person_name'] = $devices[0]['device_installation_person_name'];
    }

    $availableDevices = [];
    $availableSims = [];

    if (
        !$isSuperAdmin &&
        in_array((string) $row['installation_person_type'], ['Technician', 'Onsite Dealer', 'Offsite Dealer'], true)
    ) {
        $ownerType = $row['installation_person_type'] === 'Technician' ? 'technician' : 'dealer';
        $ownerId = (int) $row['installation_person_id'];
        $ownerKey = $ownerType . ':' . $ownerId;

        if ($ownerId > 0 && !isset($inventoryByOwner[$ownerKey])) {
            try {
                $inventoryByOwner[$ownerKey] =
                    crmClosureLoadAvailableInstallerStock($conn, $ownerType, $ownerId);
            } catch (Throwable $e) {
                $stmt->close();
                $conn->close();
                sendResponse(
                    false,
                    'Unable to load available installer stock: ' . $e->getMessage(),
                    [],
                    [],
                    500
                );
            }
        }

        if (isset($inventoryByOwner[$ownerKey])) {
            $availableDevices = $inventoryByOwner[$ownerKey]['devices'];
            $availableSims = $inventoryByOwner[$ownerKey]['sims'];
        }
    }

    if (!$isSuperAdmin) {
        foreach ($devices as $deviceIndex => $device) {
            $personType = trim((string) ($device['device_installation_person_type'] ?? ''));
            if ($personType === '') {
                $personType = (string) $row['installation_person_type'];
            }
            $personId = (int) ($device['device_installation_person_id'] ?? 0);
            if ($personId <= 0) {
                $personId = (int) $row['installation_person_id'];
            }
            if (!in_array($personType, ['Technician', 'Onsite Dealer', 'Offsite Dealer'], true) || $personId <= 0) {
                $devices[$deviceIndex]['available_devices'] = [];
                $devices[$deviceIndex]['available_sims'] = [];
                continue;
            }

            if (
                $personType === (string) $row['installation_person_type'] &&
                $personId === (int) $row['installation_person_id']
            ) {
                $inventory = ['devices' => $availableDevices, 'sims' => $availableSims];
            } else {
                $ownerType = $personType === 'Technician' ? 'technician' : 'dealer';
                $ownerKey = $ownerType . ':' . $personId;
                if (!isset($inventoryByOwner[$ownerKey])) {
                    try {
                        $inventoryByOwner[$ownerKey] =
                            crmClosureLoadAvailableInstallerStock($conn, $ownerType, $personId);
                    } catch (Throwable $e) {
                        $stmt->close();
                        $conn->close();
                        sendResponse(false, $e->getMessage(), [], [], 500);
                    }
                }
                $inventory = $inventoryByOwner[$ownerKey];
            }
            $devices[$deviceIndex]['available_devices'] = $inventory['devices'];
            $devices[$deviceIndex]['available_sims'] = $inventory['sims'];
            $devices[$deviceIndex]['assigned_person_type'] = $personType;
            $devices[$deviceIndex]['assigned_person_id'] = $personId;
        }
    }

    if (count($devices) === 0) {
        $deviceCount = max(1, (int) $row['device_count']);
        for ($sequence = 1; $sequence <= $deviceCount; $sequence++) {
            $legacyDeviceCompleted = $sequence === 1 &&
                !empty($row['customer_vehicle_id']) &&
                !empty($row['customer_installation_id']) &&
                !empty($row['device_id']);
            $devices[] = [
                'installation_device_id' => null,
                'device_sequence' => $sequence,
                'installation_status' => $legacyDeviceCompleted ? 'Completed' : 'Pending',
                'vehicle_number' => $submittedVehicleNumbers[$sequence - 1] ?? null,
                'vehicle_type' => $row['vehicle_type'],
                'device_type' => $row['device_type'],
                'sale_amount' => $legacyDeviceCompleted ? $row['amount'] : null,
                'imei_no' => null,
                'sim_no_1' => null,
                'sim_no_2' => null,
                'validity_months' => null,
                'installation_datetime' => $legacyDeviceCompleted ? $row['installation_datetime'] : null,
                'installation_remarks' => $legacyDeviceCompleted ? $row['installation_remarks'] : null,
                'completion_evidence' => $legacyDeviceCompleted ? $row['completion_evidence'] : null,
                'installation_verified' => $legacyDeviceCompleted ? 1 : 0,
                'verification_submission_id' => null,
                'verification_status' => $legacyDeviceCompleted ? 'Approved' : 'Not Submitted',
                'verification_rejection_reason' => null,
                'technician_rejection_status' => 'Not Rejected',
                'technician_rejection_note' => null,
                'technician_rejected_at' => null,
                'customer_vehicle_id' => $legacyDeviceCompleted ? $row['customer_vehicle_id'] : null,
                'customer_installation_id' => $legacyDeviceCompleted ? $row['customer_installation_id'] : null,
                'device_id' => $legacyDeviceCompleted ? $row['device_id'] : null,
                'customer_id' => $legacyDeviceCompleted ? $row['customer_id'] : null,
                'customer_username' => $legacyDeviceCompleted ? $row['customer_name'] : null,
                'customer_primary_mobile_no' => $legacyDeviceCompleted ? $row['primary_mobile_no'] : null,
                'total_amount' => null,
                'amount_paid' => null,
                'amount_pending' => null,
                'payment_status' => null,
                'payment_mode' => null,
                'transaction_id' => null
            ];
        }
    }
$installedCount = count(array_filter(
    $devices,
    static function (array $device): bool {
        return $device['installation_status'] === 'Completed';
    }
));

$pendingVerificationCount = count(array_filter(
    $devices,
    static function (array $device): bool {
        return $device['verification_status'] === 'Pending Verification';
    }
));

$rejectedVerificationCount = count(array_filter(
    $devices,
    static function (array $device): bool {
        return $device['verification_status'] === 'Rejected';
    }
));

$technicianRejectedCount = count(array_filter(
    $devices,
    static function (array $device): bool {
        return ($device['technician_rejection_status'] ?? 'Not Rejected') === 'Rejected';
    }
));
    $row['devices'] = $devices;
    $row['total_devices'] = count($devices);
    $row['installed_devices'] = $installedCount;
    $row['pending_devices'] = count(array_filter(
        $devices,
        static fn (array $device): bool =>
            $device['installation_status'] !== 'Completed' &&
            ($device['technician_rejection_status'] ?? 'Not Rejected') !== 'Rejected'
    ));
    $row['technician_rejected_devices'] = $technicianRejectedCount;
    $row['pending_verification_devices'] = $pendingVerificationCount;
    $row['rejected_verification_devices'] = $rejectedVerificationCount;
    $row['available_devices'] = $availableDevices;
    $row['available_sims'] = $availableSims;
    $jobs[] = $row;
}
$stmt->close();

$vehicleTypes = [];
$vehicleStatusResult = $conn->query("SHOW COLUMNS FROM vehicle_types LIKE 'status'");
if (!$vehicleStatusResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to verify vehicle type options: ' . $error, [], [], 500);
}
$vehicleCondition = $vehicleStatusResult->num_rows > 0
    ? " WHERE status = 'Active' OR status IS NULL OR status = ''"
    : '';
$vehicleResult = $conn->query(
    'SELECT id, vehicle_type FROM vehicle_types' . $vehicleCondition . ' ORDER BY vehicle_type ASC'
);
if (!$vehicleResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to load vehicle type options: ' . $error, [], [], 500);
}
while ($row = $vehicleResult->fetch_assoc()) {
    $vehicleTypes[] = $row;
}

$deviceTypes = [];
$deviceStatusResult = $conn->query("SHOW COLUMNS FROM device_types LIKE 'status'");
if (!$deviceStatusResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to verify device type options: ' . $error, [], [], 500);
}
$deviceCondition = $deviceStatusResult->num_rows > 0
    ? " WHERE status = 'Active' OR status IS NULL OR status = ''"
    : '';
$deviceTypeResult = $conn->query(
    'SELECT id, device_type FROM device_types' . $deviceCondition . ' ORDER BY device_type ASC'
);
if (!$deviceTypeResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to load device type options: ' . $error, [], [], 500);
}
while ($row = $deviceTypeResult->fetch_assoc()) {
    $deviceTypes[] = $row;
}

$conn->close();

sendResponse(true, 'Assigned installation jobs loaded successfully.', [
    'jobs' => $jobs,
    'vehicle_types' => $vehicleTypes,
    'device_types' => $deviceTypes,
    'is_superadmin' => $isSuperAdmin,
    'payment_modes' => getPaymentModes(null, true),
    'total' => $total,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>