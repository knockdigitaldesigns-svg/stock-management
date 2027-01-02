<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../utils/audit.php';
require_once '../../../utils/payment_modes.php';
require_once '../../../utils/transaction_ids.php';
require_once '../../../middleware/auth.php';
require_once '../../../utils/customer_payment_verification.php';
require_once '../../../utils/courier_customer_verification.php';
require_once '../../renewals/common.php';

function getCustomerReplacementRenewal(mysqli $conn, int $vehicleId, bool $forUpdate = false): ?array
{
    $sql = 'SELECT id, customer_id, sim_status, installation_date, next_renewal_date,
                   validity_months, last_renewed_date
            FROM customer_renewals
            WHERE vehicle_id = ?
            LIMIT 1';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare replacement renewal lookup.');
    }
    $stmt->bind_param('i', $vehicleId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load replacement renewal details.');
    }
    $renewal = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $renewal;
}

function validateReplacementReactivationDetails(
    mysqli $conn,
    string $installationPersonType,
    int $installationPersonId,
    string $leadClosureByType,
    int $leadClosureByUserId,
    int $leadClosureByTechnicianId,
    string $installationDate,
    int $validityId
): int {
    if (!in_array($installationPersonType, ['Technician', 'Onsite Dealer', 'Offsite Dealer', 'Direct'], true)) {
        throw new InvalidArgumentException('Select a valid Installation Type.');
    }
    if ($installationPersonType !== 'Direct' && $installationPersonId <= 0) {
        throw new InvalidArgumentException('Installation Person is required.');
    }
    if (!in_array($leadClosureByType, ['ET Office', 'Technician'], true)) {
        throw new InvalidArgumentException('Select ET Office or Technician for Lead Closure By.');
    }
    if ($leadClosureByType === 'ET Office' && $leadClosureByUserId <= 0) {
        throw new InvalidArgumentException('Lead Closure By user is required.');
    }
    if ($leadClosureByType === 'Technician' && $leadClosureByTechnicianId <= 0) {
        throw new InvalidArgumentException('Lead Closure By technician is required.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $installationDate)
        || !checkdate((int) substr($installationDate, 5, 2), (int) substr($installationDate, 8, 2), (int) substr($installationDate, 0, 4))
        || $installationDate > date('Y-m-d')) {
        throw new InvalidArgumentException('Enter a valid Installation Date that is not in the future.');
    }
    if ($validityId <= 0) {
        throw new InvalidArgumentException('Select a new SIM Validity to reactivate this customer.');
    }

    $validityStmt = $conn->prepare(
        "SELECT months FROM sim_validities WHERE id = ? AND LOWER(status) = 'active' LIMIT 1"
    );
    if (!$validityStmt) {
        throw new RuntimeException('Unable to prepare replacement validity lookup.');
    }
    $validityStmt->bind_param('i', $validityId);
    if (!$validityStmt->execute()) {
        $validityStmt->close();
        throw new RuntimeException('Unable to load the selected replacement validity.');
    }
    $validityMonths = (int) ($validityStmt->get_result()->fetch_assoc()['months'] ?? 0);
    $validityStmt->close();
    if ($validityMonths <= 0) {
        throw new InvalidArgumentException('Select an active SIM Validity.');
    }
    return $validityMonths;
}

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    sendResponse(false, 'Invalid request data.', [], [], 400);
}

$action = strtolower(trim((string) ($data['action'] ?? 'submit')));
if (!in_array($action, ['submit', 'apply'], true)) {
    sendResponse(false, 'Invalid replacement action.', [], [], 400);
}
$isApprovalApply = $action === 'apply';
$currentUser = $isApprovalApply
    ? requireCustomerPaymentVerificationReviewer()
    : authenticate();
if ($isApprovalApply) {
    requirePermission('customer_payment_verification.approve');
} else {
    requirePermission('customers.edit');
}

$approvalSubmissionId = (int) ($data['submission_id'] ?? 0);
$resubmitSubmissionId = (int) ($data['resubmit_submission_id'] ?? 0);
$approvalSubmissionJson = '';
$conn = null;
if ($isApprovalApply) {
    if ($approvalSubmissionId <= 0) {
        sendResponse(false, 'A valid replacement verification submission is required.', [], [], 400);
    }
    $conn = (new Database())->getConnection();
    if (!$conn) {
        sendResponse(false, 'Database connection failed.', [], [], 500);
    }
    $approvalLookup = $conn->prepare(
        'SELECT status, reviewer_user_id, linked_customer_id, linked_vehicle_id, submission_data
         FROM customer_payment_verification_submissions
         WHERE id = ? LIMIT 1'
    );
    if (!$approvalLookup) {
        $conn->close();
        sendResponse(false, 'Unable to prepare replacement approval lookup.', [], [], 500);
    }
    $approvalLookup->bind_param('i', $approvalSubmissionId);
    if (!$approvalLookup->execute()) {
        $approvalLookup->close();
        $conn->close();
        sendResponse(false, 'Unable to load replacement approval details.', [], [], 500);
    }
    $approvalRow = $approvalLookup->get_result()->fetch_assoc();
    $approvalLookup->close();
    if (!$approvalRow) {
        $conn->close();
        sendResponse(false, 'Replacement verification submission not found.', [], [], 404);
    }
    $reviewerId = (int) ($currentUser['user_id'] ?? 0);
    if (!in_array($approvalRow['status'], ['Applying', 'Approved'], true)
        || (int) ($approvalRow['reviewer_user_id'] ?? 0) !== $reviewerId) {
        $conn->close();
        sendResponse(false, 'This replacement is not being approved by the current reviewer.', [], [], 403);
    }
    try {
        $storedSubmission = decodeCustomerPaymentSubmission((string) $approvalRow['submission_data']);
    } catch (Throwable $error) {
        $conn->close();
        sendResponse(false, 'Saved replacement verification details are invalid.', [], [], 500);
    }
    if (($storedSubmission['source'] ?? '') !== 'customer_vehicle_replacement'
        || !is_array($storedSubmission['replacement'] ?? null)) {
        $conn->close();
        sendResponse(false, 'This verification submission is not a vehicle replacement.', [], [], 400);
    }
    if ($approvalRow['status'] === 'Approved') {
        $conn->close();
        sendResponse(true, 'Replacement is already approved.', [
            'status' => 'Approved',
            'customer_id' => (int) ($approvalRow['linked_customer_id'] ?? 0),
            'vehicle_id' => (int) ($approvalRow['linked_vehicle_id'] ?? 0)
        ]);
    }
    $approvalSubmissionJson = (string) $approvalRow['submission_data'];
    $data = $storedSubmission['replacement'];
}

$vehicleId = (int) ($data['vehicle_id'] ?? 0);
$replacementType = trim((string) ($data['replacement_type'] ?? ''));
$viaCourier = filter_var($data['via_courier'] ?? false, FILTER_VALIDATE_BOOLEAN);
if ($isApprovalApply && $viaCourier) {
    requirePermission('courier.approve');
}
$requestKey = trim((string) ($data['request_key'] ?? ''));
$newDeviceModelId = (int) ($data['new_device_model_id'] ?? 0);
$newImeiNo = trim((string) ($data['new_imei_no'] ?? ''));
$newSimNo1 = trim((string) ($data['new_sim_no_1'] ?? ''));
$installationPersonType = trim((string) ($data['installation_person_type'] ?? ''));
$installationPersonId = (int) ($data['installation_person_id'] ?? 0);
$leadClosureByType = trim((string) ($data['lead_closure_by_type'] ?? 'ET Office'));
$leadClosureByUserId = (int) ($data['lead_closure_by_user_id'] ?? 0);
$leadClosureByTechnicianId = (int) ($data['lead_closure_by_technician_id'] ?? 0);
$installationDate = trim((string) ($data['installation_date'] ?? ''));
$validityId = (int) ($data['validity_id'] ?? 0);
$replacementDate = trim((string) ($data['replacement_date'] ?? date('Y-m-d')));
$replacementTotalRaw = $data['replacement_total_amount'] ?? null;
$replacementDeviceChargeRaw = $data['replacement_device_charge'] ?? null;
$replacementSimChargeRaw = $data['replacement_sim_charge'] ?? null;
$replacementAmountPaidRaw = $data['replacement_amount_paid'] ?? null;
$replacementTotalAmount = is_numeric($replacementTotalRaw) ? round((float) $replacementTotalRaw, 2) : -1;
$replacementDeviceCharge = is_numeric($replacementDeviceChargeRaw) ? round((float) $replacementDeviceChargeRaw, 2) : null;
$replacementSimCharge = is_numeric($replacementSimChargeRaw) ? round((float) $replacementSimChargeRaw, 2) : null;
$replacementAmountPaid = is_numeric($replacementAmountPaidRaw) ? round((float) $replacementAmountPaidRaw, 2) : -1;
$paymentMode = trim((string) ($data['payment_mode'] ?? ''));
$transactionId = trim((string) ($data['transaction_id'] ?? ''));
$paymentDate = trim((string) ($data['payment_date'] ?? ''));
$notes = trim((string) ($data['notes'] ?? ''));

$allowedTypes = [
    'Device Change',
    'SIM Change',
    'Both Change (Device + SIM)'
];
$changesDevice = in_array($replacementType, ['Device Change', 'Both Change (Device + SIM)'], true);
$changesSim = in_array($replacementType, ['SIM Change', 'Both Change (Device + SIM)'], true);

if ($vehicleId <= 0) {
    sendResponse(false, 'A saved vehicle is required for replacement.', [], [], 400);
}
if (!in_array($replacementType, $allowedTypes, true)) {
    sendResponse(false, 'Select a valid Replacement Type.', [], [], 400);
}
if (!preg_match('/^[A-Za-z0-9_-]{10,64}$/', $requestKey)) {
    sendResponse(false, 'A valid replacement request key is required.', [], [], 400);
}
if ($changesDevice && !preg_match('/^\d{15}$/', $newImeiNo)) {
    sendResponse(false, 'Enter the new device 15-digit IMEI No.', [], [], 400);
}
if ($changesSim && !preg_match('/^\d{10}$|^\d{13}$/', $newSimNo1)) {
    sendResponse(false, 'New SIM No 1 must contain exactly 10 or 13 digits.', [], [], 400);
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $replacementDate)
    || !checkdate((int) substr($replacementDate, 5, 2), (int) substr($replacementDate, 8, 2), (int) substr($replacementDate, 0, 4))
    || $replacementDate > date('Y-m-d')) {
    sendResponse(false, 'Replacement request date is invalid.', [], [], 400);
}
if (!is_numeric($replacementTotalRaw) || !is_numeric($replacementAmountPaidRaw)
    || $replacementTotalAmount < 0 || $replacementAmountPaid < 0) {
    sendResponse(false, 'Replacement amounts cannot be negative.', [], [], 400);
}
if ($replacementAmountPaid > $replacementTotalAmount) {
    sendResponse(false, 'Amount Paid cannot exceed the Replacement Total Amount.', [], [], 400);
}
if ($replacementType === 'Both Change (Device + SIM)') {
    $hasReplacementChargeFields = array_key_exists('replacement_device_charge', $data)
        || array_key_exists('replacement_sim_charge', $data);
    if (!$hasReplacementChargeFields) {
        // Keep pending requests submitted before the split-charge fields were added approvable.
        $replacementDeviceCharge = $replacementTotalAmount;
        $replacementSimCharge = 0.0;
    } elseif ($replacementDeviceCharge === null || $replacementSimCharge === null
        || $replacementDeviceCharge < 0 || $replacementSimCharge < 0
        || abs(($replacementDeviceCharge + $replacementSimCharge) - $replacementTotalAmount) > 0.005) {
        sendResponse(false, 'Replacement Device and SIM Charges must be non-negative and add up to the Replacement Total Amount.', [], [], 400);
    }
}
if ($paymentMode !== '' && !in_array($paymentMode, getPaymentModes(), true)) {
    sendResponse(false, 'Invalid Payment Mode.', [], [], 400);
}
if ($replacementAmountPaid > 0 && $paymentMode === '') {
    sendResponse(false, 'Payment Mode is required when a replacement payment is entered.', [], [], 400);
}
if ($transactionId !== '' && !preg_match('/^\d{6}$/', $transactionId)) {
    sendResponse(false, 'Transaction ID must contain exactly 6 digits.', [], [], 400);
}
if ($replacementAmountPaid > 0 && $paymentMode !== 'Cash' && $transactionId === '') {
    sendResponse(false, 'Transaction ID is required for the selected Payment Mode.', [], [], 400);
}
if ($replacementAmountPaid > 0
    && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)
        || !checkdate((int) substr($paymentDate, 5, 2), (int) substr($paymentDate, 8, 2), (int) substr($paymentDate, 0, 4))
        || $paymentDate > date('Y-m-d'))) {
    sendResponse(false, 'Enter a valid Payment Date that is not in the future.', [], [], 400);
}

if (!$conn) {
    $db = new Database();
    $conn = $db->getConnection();
}
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$bindValues = static function ($statement, array &$values): void {
    $arguments = [str_repeat('s', count($values))];
    foreach ($values as $index => &$value) {
        $arguments[] = &$values[$index];
    }
    unset($value);
    if (!call_user_func_array([$statement, 'bind_param'], $arguments)) {
        throw new RuntimeException('Unable to bind replacement data.');
    }
};

$resolveAsset = static function (mysqli $conn, string $table, string $numberColumn, string $number): ?array {
    $assetColumn = $table === 'devices' ? 'device_id' : 'sim_id';
    $assignmentSql = $table === 'devices'
        ? '(cvd.device_id = a.id OR BINARY cvd.imei_no = BINARY a.imei_no)'
        : '(cvd.sim_id_1 = a.id OR cvd.sim_id_2 = a.id OR BINARY TRIM(cvd.sim_no_1) = BINARY a.sim_no OR (cvd.sim_no_2 IS NOT NULL AND BINARY TRIM(cvd.sim_no_2) = BINARY a.sim_no))';
    $usageSql = "EXISTS (
        SELECT 1 FROM stock_transactions st
        WHERE st.{$assetColumn} = a.id
          AND BINARY st.from_owner_type = BINARY sa.owner_type
          AND st.from_owner_id = sa.owner_id
          AND st.id = (
              SELECT MAX(st_latest.id) FROM stock_transactions st_latest
              WHERE st_latest.{$assetColumn} = a.id
                AND BINARY st_latest.from_owner_type = BINARY sa.owner_type
                AND st_latest.from_owner_id = sa.owner_id
          )
          AND st.transaction_type = 'USE'
    )";
    $sql = "SELECT a.id, a.status AS stored_status,
                   CASE WHEN EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE {$assignmentSql})
                          OR {$usageSql}
                        THEN 'used' ELSE a.status END AS status,
                   " . ($table === 'devices' ? 'a.device_model_id,' : 'a.sim_type,') . "
                   sa.owner_type, sa.owner_id,
                   (SELECT installation_status FROM dealers WHERE id = sa.owner_id AND sa.owner_type = 'dealer' LIMIT 1) AS owner_installation_status
            FROM {$table} a
            LEFT JOIN stock_allocations sa ON sa.id = (
                SELECT latest_sa.id FROM stock_allocations latest_sa
                WHERE latest_sa.{$assetColumn} = a.id
                ORDER BY latest_sa.created_at DESC, latest_sa.id DESC LIMIT 1
            )
            WHERE a.{$numberColumn} = ? AND a.deleted_at IS NULL
            LIMIT 1 FOR UPDATE";
    $statement = $conn->prepare($sql);
    if (!$statement) {
        throw new RuntimeException('Unable to prepare replacement asset lookup.');
    }
    $statement->bind_param('s', $number);
    if (!$statement->execute()) {
        $statement->close();
        throw new RuntimeException('Unable to validate replacement stock.');
    }
    $asset = $statement->get_result()->fetch_assoc() ?: null;
    $statement->close();
    return $asset;
};

$ownerKey = static function (?array $asset): ?string {
    return $asset && !empty($asset['owner_type']) && (int) ($asset['owner_id'] ?? 0) > 0
        ? strtolower((string) $asset['owner_type']) . ':' . (int) $asset['owner_id']
        : null;
};

$requireUsableAsset = static function (
    ?array $asset,
    string $label,
    bool $reservedForCourier = false,
    int $courierCustomerId = 0
): void {
    if (!$asset) {
        throw new InvalidArgumentException("Selected {$label} was not found in stock.");
    }
    $status = strtolower(trim((string) ($asset['status'] ?? '')));
    if ($status === 'used') {
        throw new InvalidArgumentException("Selected {$label} is already assigned and cannot be allocated again.");
    }
    if ($status === 'allocated') {
        $ownerType = strtolower(trim((string) ($asset['owner_type'] ?? '')));
        $ownerStatus = strtolower(trim((string) ($asset['owner_installation_status'] ?? '')));
        $allocatedToCourierCustomer = $courierCustomerId > 0
            && $ownerType === 'customer'
            && (int) ($asset['owner_id'] ?? 0) === $courierCustomerId;
        $eligibleInstallationOwner = $ownerType === 'technician'
            || ($ownerType === 'dealer' && in_array($ownerStatus, ['onsite', 'offsite'], true));
        if (!$allocatedToCourierCustomer
            && ((int) ($asset['owner_id'] ?? 0) <= 0 || !$eligibleInstallationOwner)) {
            throw new InvalidArgumentException("Selected {$label} is not available for installation.");
        }
    } elseif ($status !== 'available' && !($status === 'reserved' && $reservedForCourier)) {
        throw new InvalidArgumentException("Selected {$label} is not available for allocation.");
    }
};

try {
    $conn->begin_transaction();
    if ($isApprovalApply) {
        $approvalLock = $conn->prepare(
            'SELECT status, reviewer_user_id, submission_data
             FROM customer_payment_verification_submissions
             WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        if (!$approvalLock) {
            throw new RuntimeException('Unable to prepare replacement approval lock.');
        }
        $approvalLock->bind_param('i', $approvalSubmissionId);
        if (!$approvalLock->execute()) {
            $approvalLock->close();
            throw new RuntimeException('Unable to lock replacement approval details.');
        }
        $lockedApproval = $approvalLock->get_result()->fetch_assoc();
        $approvalLock->close();
        if (!$lockedApproval
            || $lockedApproval['status'] !== 'Applying'
            || (int) ($lockedApproval['reviewer_user_id'] ?? 0) !== (int) ($currentUser['user_id'] ?? 0)
            || !hash_equals($approvalSubmissionJson, (string) $lockedApproval['submission_data'])) {
            throw new InvalidArgumentException('Replacement approval changed; refresh the verification request and try again.');
        }
    } else {
        $vehicleForSubmissionStmt = $conn->prepare(
            'SELECT cvd.id, cvd.customer_id, cvd.vehicle_no, cvd.vehicle_type_id,
                    cvd.device_model_id, cvd.validity_months,
                    cvd.imei_no, cvd.sim_no_1, cvd.sim_no_2,
                    old_model.device_type AS old_device_model, c.username,
                    c.primary_mobile_no, c.platform_id, p.platform_name,
                    ci.installation_date AS existing_installation_date
             FROM customer_vehicle_details cvd
             INNER JOIN customers c ON c.id = cvd.customer_id
             LEFT JOIN platforms p ON p.id = c.platform_id
             LEFT JOIN device_types old_model ON old_model.id = cvd.device_model_id
             LEFT JOIN customer_installations ci
                ON ci.vehicle_id = cvd.id AND ci.customer_id = cvd.customer_id
             WHERE cvd.id = ? LIMIT 1 FOR UPDATE'
        );
        if (!$vehicleForSubmissionStmt) {
            throw new RuntimeException('Unable to prepare replacement vehicle verification.');
        }
        $vehicleForSubmissionStmt->bind_param('i', $vehicleId);
        if (!$vehicleForSubmissionStmt->execute()) {
            $vehicleForSubmissionStmt->close();
            throw new RuntimeException('Unable to load the customer vehicle for replacement verification.');
        }
        $vehicleForSubmission = $vehicleForSubmissionStmt->get_result()->fetch_assoc();
        $vehicleForSubmissionStmt->close();
        if (!$vehicleForSubmission) {
            throw new InvalidArgumentException('Selected vehicle was not found.');
        }
        $customerIdForSubmission = (int) $vehicleForSubmission['customer_id'];
        $resubmitCourierRequest = null;
        if ($viaCourier && $resubmitSubmissionId > 0) {
            $resubmissionStmt = $conn->prepare(
                'SELECT status, existing_customer_id, submission_data
                 FROM customer_payment_verification_submissions
                 WHERE id = ? LIMIT 1 FOR UPDATE'
            );
            if (!$resubmissionStmt) {
                throw new RuntimeException('Unable to prepare rejected replacement lookup.');
            }
            $resubmissionStmt->bind_param('i', $resubmitSubmissionId);
            if (!$resubmissionStmt->execute()) {
                $resubmissionStmt->close();
                throw new RuntimeException('Unable to load the rejected replacement.');
            }
            $resubmissionRow = $resubmissionStmt->get_result()->fetch_assoc();
            $resubmissionStmt->close();
            $previousSubmission = $resubmissionRow
                ? decodeCustomerPaymentSubmission((string) $resubmissionRow['submission_data'])
                : [];
            $previousReplacement = is_array($previousSubmission['replacement'] ?? null)
                ? $previousSubmission['replacement']
                : [];
            if (!$resubmissionRow
                || $resubmissionRow['status'] !== 'Rejected'
                || (int) ($resubmissionRow['existing_customer_id'] ?? 0) !== $customerIdForSubmission
                || ($previousSubmission['source'] ?? '') !== 'customer_vehicle_replacement'
                || !filter_var($previousReplacement['via_courier'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || (int) ($previousReplacement['vehicle_id'] ?? 0) !== $vehicleId) {
                throw new InvalidArgumentException('This rejected replacement cannot be resubmitted for the selected vehicle.');
            }
            $previousCourierRequestIds = array_values(array_unique(array_filter(
                array_map('intval', is_array($previousSubmission['courier_request_ids'] ?? null)
                    ? $previousSubmission['courier_request_ids']
                    : []),
                static function (int $requestId): bool {
                    return $requestId > 0;
                }
            )));
            $previousCourierRequestId = (int) ($previousReplacement['courier_request_id'] ?? 0);
            if ($previousCourierRequestId <= 0 && count($previousCourierRequestIds) === 1) {
                $previousCourierRequestId = $previousCourierRequestIds[0];
            }
            if ($previousCourierRequestId <= 0
                || count($previousCourierRequestIds) !== 1
                || $previousCourierRequestIds[0] !== $previousCourierRequestId) {
                throw new InvalidArgumentException('The rejected replacement is not linked to one courier request.');
            }
            $resubmitCourierStmt = $conn->prepare(
                "SELECT id, customer_id, device_id, sim_id, approval_status, courier_status, new_customer_data
                 FROM courier_requests
                 WHERE id = ? AND customer_id = ? AND courier_to_person = 'Customer'
                 LIMIT 1 FOR UPDATE"
            );
            if (!$resubmitCourierStmt) {
                throw new RuntimeException('Unable to prepare delivered replacement courier lookup.');
            }
            $resubmitCourierStmt->bind_param('ii', $previousCourierRequestId, $customerIdForSubmission);
            if (!$resubmitCourierStmt->execute()) {
                $resubmitCourierStmt->close();
                throw new RuntimeException('Unable to load the delivered replacement courier.');
            }
            $resubmitCourierRequest = $resubmitCourierStmt->get_result()->fetch_assoc();
            $resubmitCourierStmt->close();
            $previousCourierWorkflow = $resubmitCourierRequest
                ? json_decode((string) $resubmitCourierRequest['new_customer_data'], true)
                : null;
            if (!$resubmitCourierRequest
                || $resubmitCourierRequest['approval_status'] !== 'Approved'
                || $resubmitCourierRequest['courier_status'] !== 'Reached'
                || !is_array($previousCourierWorkflow)
                || ($previousCourierWorkflow['source'] ?? '') !== 'customer_vehicle_replacement'
                || (int) ($previousCourierWorkflow['_verification']['submission_id'] ?? 0) !== $resubmitSubmissionId
                || (int) ($previousCourierWorkflow['replacement']['courier_request_id'] ?? 0) !== $previousCourierRequestId) {
                throw new InvalidArgumentException('The rejected replacement courier is not approved and reached.');
            }
        }
        $courierValidityId = 0;
        $validityMonthsForCourier = (int) ($vehicleForSubmission['validity_months'] ?? 0);
        if ($validityMonthsForCourier > 0) {
            $validityIdStmt = $conn->prepare(
                "SELECT id FROM sim_validities
                 WHERE months = ? AND LOWER(status) = 'active'
                 ORDER BY id ASC LIMIT 1"
            );
            $validityIdStmt->bind_param('i', $validityMonthsForCourier);
            $validityIdStmt->execute();
            $courierValidityId = (int) ($validityIdStmt->get_result()->fetch_assoc()['id'] ?? 0);
            $validityIdStmt->close();
        }
        $renewalForSubmission = getCustomerReplacementRenewal($conn, $vehicleId, true);
        $requiresReactivation = strtolower((string) ($renewalForSubmission['sim_status'] ?? '')) === 'deactive';
        $replacementValidityMonths = $requiresReactivation
            ? validateReplacementReactivationDetails(
                $conn,
                $installationPersonType,
                $installationPersonId,
                $leadClosureByType,
                $leadClosureByUserId,
                $leadClosureByTechnicianId,
                $installationDate,
                $validityId
            )
            : 0;

        $pendingStmt = $conn->prepare(
            "SELECT id, submission_data
             FROM customer_payment_verification_submissions
             WHERE linked_vehicle_id = ?
               AND status IN ('Pending Verification', 'Applying')
             FOR UPDATE"
        );
        if (!$pendingStmt) {
            throw new RuntimeException('Unable to prepare pending replacement check.');
        }
        $pendingStmt->bind_param('i', $vehicleId);
        if (!$pendingStmt->execute()) {
            $pendingStmt->close();
            throw new RuntimeException('Unable to check pending replacement requests.');
        }
        $pendingRows = $pendingStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $pendingStmt->close();
        foreach ($pendingRows as $pendingRow) {
            $pendingData = decodeCustomerPaymentSubmission((string) $pendingRow['submission_data']);
            if (($pendingData['source'] ?? '') !== 'customer_vehicle_replacement') {
                continue;
            }
            if (($pendingData['replacement']['request_key'] ?? '') === $requestKey) {
                $conn->commit();
                $conn->close();
                sendResponse(true, 'Replacement is already pending Admin verification.', [
                    'submission_id' => (int) $pendingRow['id'],
                    'status' => 'Pending Verification'
                ]);
            }
            throw new InvalidArgumentException('A replacement for this vehicle is already awaiting Admin verification.');
        }
        if ($viaCourier) {
            $pendingCourierStmt = $conn->prepare(
                "SELECT id, new_customer_data
                 FROM courier_requests
                 WHERE customer_id = ? AND courier_to_person = 'Customer'
                   AND (
                       approval_status = 'Pending Approval'
                       OR (approval_status = 'Approved' AND courier_status <> 'Reached')
                   )
                 FOR UPDATE"
            );
            if (!$pendingCourierStmt) {
                throw new RuntimeException('Unable to prepare pending replacement courier check.');
            }
            $pendingCourierStmt->bind_param('i', $customerIdForSubmission);
            if (!$pendingCourierStmt->execute()) {
                $pendingCourierStmt->close();
                throw new RuntimeException('Unable to check pending replacement courier requests.');
            }
            $pendingCourierRows = $pendingCourierStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $pendingCourierStmt->close();
            foreach ($pendingCourierRows as $pendingCourierRow) {
                $pendingWorkflow = json_decode((string) $pendingCourierRow['new_customer_data'], true);
                $pendingReplacement = is_array($pendingWorkflow['replacement'] ?? null)
                    ? $pendingWorkflow['replacement']
                    : [];
                if (($pendingWorkflow['source'] ?? '') !== 'customer_vehicle_replacement'
                    || (int) ($pendingWorkflow['step2']['vehicle_record_id'] ?? 0) !== $vehicleId) {
                    continue;
                }
                if (($pendingReplacement['request_key'] ?? '') === $requestKey) {
                    $conn->commit();
                    $conn->close();
                    sendResponse(true, 'Replacement is already pending courier delivery.', [
                        'courier_request_id' => (int) $pendingCourierRow['id'],
                        'status' => 'Pending Courier Approval',
                        'vehicle_id' => $vehicleId
                    ]);
                }
                throw new InvalidArgumentException('A replacement courier request for this vehicle is already in progress.');
            }
        }

        $newDeviceModelName = '';
        $submissionDevice = null;
        $submissionSim = null;
        if ($changesDevice) {
            $submissionDevice = $resolveAsset($conn, 'devices', 'imei_no', $newImeiNo);
            $newDeviceModelId = (int) ($submissionDevice['device_model_id'] ?? 0);
            $modelStmt = $conn->prepare(
                'SELECT device_type FROM device_types WHERE id = ? LIMIT 1'
            );
            if (!$modelStmt) {
                throw new RuntimeException('Unable to prepare replacement Device Model lookup.');
            }
            $modelStmt->bind_param('i', $newDeviceModelId);
            if (!$modelStmt->execute()) {
                $modelStmt->close();
                throw new RuntimeException('Unable to load the replacement Device Model.');
            }
            $newDeviceModelName = (string) ($modelStmt->get_result()->fetch_assoc()['device_type'] ?? '');
            $modelStmt->close();
            if ($newDeviceModelName === '') {
                throw new InvalidArgumentException('Selected replacement Device Model was not found.');
            }
        }
        if ($changesSim) {
            $submissionSim = $resolveAsset($conn, 'sims', 'sim_no', $newSimNo1);
        }
        if ($resubmitCourierRequest
            && (
                (int) ($resubmitCourierRequest['device_id'] ?? 0) !== (int) ($submissionDevice['id'] ?? 0)
                || (int) ($resubmitCourierRequest['sim_id'] ?? 0) !== (int) ($submissionSim['id'] ?? 0)
            )) {
            throw new InvalidArgumentException('A replacement resubmission must use the device and SIM already delivered by courier.');
        }
        if ($changesDevice) {
            $requireUsableAsset(
                $submissionDevice,
                'Device',
                $resubmitCourierRequest !== null,
                $resubmitCourierRequest ? $customerIdForSubmission : 0
            );
        }
        if ($changesSim) {
            $requireUsableAsset(
                $submissionSim,
                'SIM',
                $resubmitCourierRequest !== null,
                $resubmitCourierRequest ? $customerIdForSubmission : 0
            );
        }

        $installationPersonName = 'Direct';
        $closureName = '';
        if ($requiresReactivation) {
            if ($installationPersonType === 'Technician') {
                $personLookup = $conn->prepare('SELECT technician_name AS display_name FROM technicians WHERE id = ? LIMIT 1');
                if (!$personLookup) {
                    throw new RuntimeException('Unable to prepare replacement Installation Person lookup.');
                }
                $personLookup->bind_param('i', $installationPersonId);
            } elseif ($installationPersonType === 'Onsite Dealer' || $installationPersonType === 'Offsite Dealer') {
                $personStatus = $installationPersonType === 'Onsite Dealer' ? 'Onsite' : 'Offsite';
                $personLookup = $conn->prepare(
                    'SELECT dealer_name AS display_name FROM dealers
                     WHERE id = ? AND installation_status = ? LIMIT 1'
                );
                if (!$personLookup) {
                    throw new RuntimeException('Unable to prepare replacement dealer lookup.');
                }
                $personLookup->bind_param('is', $installationPersonId, $personStatus);
            } else {
                $personLookup = null;
            }
            if ($personLookup) {
                if (!$personLookup->execute()) {
                    $personLookup->close();
                    throw new RuntimeException('Unable to load replacement Installation Person.');
                }
                $installationPersonName = (string) ($personLookup->get_result()->fetch_assoc()['display_name'] ?? '');
                $personLookup->close();
            }
            if ($installationPersonName === '') {
                throw new InvalidArgumentException('Selected Installation Person does not exist or is not eligible.');
            }

            $closureNameStmt = $leadClosureByType === 'Technician'
                ? $conn->prepare("SELECT technician_name AS display_name FROM technicians WHERE id = ? LIMIT 1")
                : $conn->prepare(
                    "SELECT COALESCE(NULLIF(TRIM(employee_name), ''), NULLIF(TRIM(username), '')) AS display_name
                     FROM users WHERE id = ? LIMIT 1"
                );
            if (!$closureNameStmt) {
                throw new RuntimeException('Unable to prepare replacement Lead Closure By lookup.');
            }
            $closureId = $leadClosureByType === 'Technician'
                ? $leadClosureByTechnicianId
                : $leadClosureByUserId;
            $closureNameStmt->bind_param('i', $closureId);
            if (!$closureNameStmt->execute()) {
                $closureNameStmt->close();
                throw new RuntimeException('Unable to load replacement Lead Closure By user.');
            }
            $closureName = (string) ($closureNameStmt->get_result()->fetch_assoc()['display_name'] ?? '');
            $closureNameStmt->close();
            if ($closureName === '') {
                throw new InvalidArgumentException('Selected Lead Closure By user was not found.');
            }
        }

        $courierReplacementAmountPending = round(
            max(0, $replacementTotalAmount - $replacementAmountPaid),
            2
        );
        $courierReplacementPaymentStatus = $replacementTotalAmount <= 0
            ? 'Not Paid'
            : ($replacementAmountPaid >= $replacementTotalAmount
                ? 'Paid'
                : ($replacementAmountPaid > 0 ? 'Partially Paid' : 'Not Paid'));
        $replacementPayload = [
            'vehicle_id' => $vehicleId,
            'request_key' => $requestKey,
            'replacement_type' => $replacementType,
            'via_courier' => $viaCourier,
            'submitted_by_user_id' => (int) ($currentUser['user_id'] ?? 0),
            'submitted_by_name' => (string) (
                $currentUser['employee_name']
                ?? $currentUser['username']
                ?? 'Customer Details'
            ),
            'new_device_model_id' => $newDeviceModelId,
            'new_imei_no' => $newImeiNo,
            'new_sim_no_1' => $newSimNo1,
            'replacement_date' => $replacementDate,
            'installation_person_type' => $installationPersonType,
            'installation_person_id' => $installationPersonId,
            'lead_closure_by_type' => $leadClosureByType,
            'lead_closure_by_user_id' => $leadClosureByUserId,
            'lead_closure_by_technician_id' => $leadClosureByTechnicianId,
            'installation_date' => $installationDate,
            'validity_id' => $requiresReactivation ? $validityId : null,
            'requires_reactivation' => $requiresReactivation,
            'replacement_total_amount' => $replacementTotalAmount,
            'replacement_device_charge' => $replacementDeviceCharge,
            'replacement_sim_charge' => $replacementSimCharge,
            'replacement_amount_paid' => $replacementAmountPaid,
            'replacement_amount_pending' => $courierReplacementAmountPending,
            'replacement_payment_status' => $courierReplacementPaymentStatus,
            'existing_installation_date' => $vehicleForSubmission['existing_installation_date'],
            'payment_mode' => $paymentMode,
            'transaction_id' => $transactionId,
            'payment_date' => $paymentDate,
            'notes' => $notes
        ];
        $replacementDisplay = [
            'Customer' => (string) $vehicleForSubmission['username'],
            'Vehicle Number' => (string) $vehicleForSubmission['vehicle_no'],
            'Replacement Type' => $replacementType,
            'Via Courier' => $viaCourier ? 'Yes' : 'No',
            'Existing Device Model' => (string) ($vehicleForSubmission['old_device_model'] ?? '—'),
            'Existing IMEI Number' => (string) $vehicleForSubmission['imei_no'],
            'Existing SIM Number 1' => (string) $vehicleForSubmission['sim_no_1'],
            'Existing SIM Number 2 (retained)' => (string) ($vehicleForSubmission['sim_no_2'] ?? ''),
            'Replacement Total Amount' => $replacementTotalAmount,
            'Amount Paid' => $replacementAmountPaid,
            'Amount Pending' => $courierReplacementAmountPending,
            'Payment Status' => $courierReplacementPaymentStatus,
            'Payment Mode' => $paymentMode,
            'Transaction ID' => $transactionId,
            'Payment Date' => $paymentDate,
            'Payment Notes' => $notes
        ];
        if ($requiresReactivation) {
            $replacementDisplay['Installation Type'] = $installationPersonType;
            $replacementDisplay['Installation Person'] = $installationPersonName;
            $replacementDisplay['Lead Closure By'] = $closureName;
            $replacementDisplay['Installation Date'] = $installationDate;
            $replacementDisplay['New Validity'] = $replacementValidityMonths . ' Months';
        } else {
            $replacementDisplay['Installation Details'] = 'Existing installation date and validity will be kept.';
        }
        if ($replacementType === 'Device Change') {
            $replacementDisplay['Replacement Device Charge'] = $replacementTotalAmount;
        } elseif ($replacementType === 'SIM Change') {
            $replacementDisplay['Replacement SIM Charge'] = $replacementTotalAmount;
        } else {
            $replacementDisplay['Replacement Device Charge'] = $replacementDeviceCharge;
            $replacementDisplay['Replacement SIM Charge'] = $replacementSimCharge;
        }
        if ($changesDevice) {
            $replacementDisplay['New Device Model'] = $newDeviceModelName;
            $replacementDisplay['New IMEI Number'] = $newImeiNo;
        }
        if ($changesSim) {
            $replacementDisplay['New SIM Number 1'] = $newSimNo1;
        }
        $submissionData = [
            'source' => 'customer_vehicle_replacement',
            'customer' => [
                'username' => (string) $vehicleForSubmission['username'],
                'primary_mobile_no' => (string) $vehicleForSubmission['primary_mobile_no']
            ],
            'replacement' => $replacementPayload,
            'replacement_display' => $replacementDisplay
        ];
        $submitterId = (int) ($currentUser['user_id'] ?? 0);
        if ($submitterId <= 0) {
            throw new RuntimeException('Unable to resolve the replacement submitter.');
        }
        $newSubmissionId = 0;
        if (!$viaCourier) {
            $submissionJson = json_encode($submissionData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($submissionJson === false || strlen($submissionJson) > 2000000) {
                throw new RuntimeException('Replacement verification details could not be encoded.');
            }
            $submissionStmt = $conn->prepare(
                "INSERT INTO customer_payment_verification_submissions
                    (submitter_user_id, existing_customer_id, linked_customer_id, linked_vehicle_id,
                     status, submission_data, submitted_at)
                 VALUES (?, ?, ?, ?, 'Pending Verification', ?, CURRENT_TIMESTAMP)"
            );
            if (!$submissionStmt) {
                throw new RuntimeException('Unable to prepare replacement verification submission.');
            }
            $submissionStmt->bind_param(
                'iiiis',
                $submitterId,
                $customerIdForSubmission,
                $customerIdForSubmission,
                $vehicleId,
                $submissionJson
            );
            if (!$submissionStmt->execute()) {
                $submissionStmt->close();
                throw new RuntimeException('Unable to submit replacement for Admin verification.');
            }
            $newSubmissionId = (int) $submissionStmt->insert_id;
            $submissionStmt->close();
            insertCustomerPaymentVerificationHistory(
                $conn,
                $newSubmissionId,
                null,
                'Pending Verification',
                null,
                $submitterId
            );
        }

        if ($viaCourier) {
            $submitterUserId = (int) ($currentUser['user_id'] ?? 0);
            $submitterName = (string) (
                $currentUser['employee_name']
                ?? $currentUser['username']
                ?? 'Customer Details'
            );
            $replacementPaymentEntries = courierReplacementPaymentTransactionEntries(
                $replacementPayload,
                (string) $vehicleId
            );
            $courierWorkflow = [
                'source' => 'customer_vehicle_replacement',
                'step1' => [
                    'username' => (string) $vehicleForSubmission['username'],
                    'primary_mobile_no' => (string) $vehicleForSubmission['primary_mobile_no'],
                    'platform_id' => (int) ($vehicleForSubmission['platform_id'] ?? 0)
                ],
                'vehicle_count' => 1,
                'vehicles' => [[
                    'vehicle_record_id' => $vehicleId,
                    'vehicle_no' => (string) $vehicleForSubmission['vehicle_no'],
                    'vehicle_type_id' => (int) $vehicleForSubmission['vehicle_type_id'],
                    'device_model_id' => $changesDevice
                        ? $newDeviceModelId
                        : (int) $vehicleForSubmission['device_model_id'],
                    'imei_no' => $changesDevice
                        ? $newImeiNo
                        : (string) $vehicleForSubmission['imei_no'],
                    'sim_no_1' => $changesSim
                        ? $newSimNo1
                        : (string) $vehicleForSubmission['sim_no_1'],
                    'sim_no_2' => (string) ($vehicleForSubmission['sim_no_2'] ?? ''),
                    'validity_id' => $courierValidityId,
                    'installation' => [
                        'installation_person_type' => 'Direct',
                        'installation_person_id' => null,
                        'lead_closure_by_type' => 'ET Office',
                        'lead_closure_by_user_id' => $submitterUserId,
                        'lead_closure_by_name' => $submitterName,
                        'installation_date' => $vehicleForSubmission['existing_installation_date']
                    ],
                    'payment_part1' => [
                        'total_sale_amount' => $replacementTotalAmount,
                        'payment_mode' => $paymentMode,
                        'transaction_id' => $transactionId !== '' ? $transactionId : null
                    ],
                    'payment_part2' => [
                        'total_sale_amount' => $replacementTotalAmount,
                        'device_charge' => $replacementDeviceCharge ?? ($replacementType === 'Device Change' ? $replacementTotalAmount : 0),
                        'software_charge' => 0,
                        'technician_charge' => 0,
                        'sim_charge' => $replacementSimCharge ?? ($replacementType === 'SIM Change' ? $replacementTotalAmount : 0),
                        'courier_charge' => 0,
                        'total_amount' => $replacementTotalAmount,
                        'amount_paid' => $replacementAmountPaid,
                        'amount_pending' => $courierReplacementAmountPending,
                        'payment_status' => $courierReplacementPaymentStatus,
                        'payment_mode' => $paymentMode,
                        'transaction_id' => $transactionId !== '' ? $transactionId : null,
                        'transaction_entries' => $replacementPaymentEntries
                    ]
                ]],
                'step4' => [
                    'totalSaleAmount' => $replacementTotalAmount,
                    'paymentMode' => $paymentMode,
                    'transactionId' => $transactionId
                ],
                'step5' => [
                    'totalAmount' => $replacementTotalAmount,
                    'amountPaid' => $replacementAmountPaid,
                    'amountPending' => $courierReplacementAmountPending,
                    'paymentStatus' => $courierReplacementPaymentStatus,
                    'paymentMode' => $paymentMode,
                    'transactionId' => $transactionId,
                    'deviceCharge' => $replacementDeviceCharge ?? ($replacementType === 'Device Change' ? $replacementTotalAmount : 0),
                    'softwareCharge' => 0,
                    'technicianCharge' => 0,
                    'simCharge' => $replacementSimCharge ?? ($replacementType === 'SIM Change' ? $replacementTotalAmount : 0),
                    'courierCharge' => 0
                ],
                'step2' => [
                    'vehicle_no' => (string) $vehicleForSubmission['vehicle_no'],
                    'vehicle_type_id' => (int) ($vehicleForSubmission['vehicle_type_id'] ?? 0),
                    'device_model_id' => $changesDevice
                        ? $newDeviceModelId
                        : (int) ($vehicleForSubmission['device_model_id'] ?? 0),
                    'imei_no' => $changesDevice
                        ? $newImeiNo
                        : (string) $vehicleForSubmission['imei_no'],
                    'sim_no_1' => $changesSim
                        ? $newSimNo1
                        : (string) $vehicleForSubmission['sim_no_1'],
                    'sim_no_2' => (string) ($vehicleForSubmission['sim_no_2'] ?? ''),
                    'validity_id' => $courierValidityId,
                    'vehicle_record_id' => $vehicleId,
                    'append_vehicle' => false
                ],
                'step3' => [
                    'installation_person_type' => 'Direct',
                    'installation_person_id' => null,
                    'lead_closure_by_type' => 'ET Office',
                    'lead_closure_by_user_id' => (int) ($currentUser['user_id'] ?? 0),
                    'lead_closure_by_technician_id' => null,
                    'installation_date' => $vehicleForSubmission['existing_installation_date']
                ],
                'replacement' => $replacementPayload,
                'replacement_display' => $replacementDisplay
            ];
            $courierWorkflowJson = json_encode($courierWorkflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($courierWorkflowJson === false) {
                throw new RuntimeException('Unable to encode replacement courier details.');
            }

            $deviceId = $changesDevice ? (int) ($submissionDevice['id'] ?? 0) : 0;
            $simId = $changesSim ? (int) ($submissionSim['id'] ?? 0) : 0;
            $simType = $changesSim ? (string) ($submissionSim['sim_type'] ?? '') : '';
            $deviceCount = $changesDevice ? 1 : 0;
            $simCount = $changesSim ? 1 : 0;
            $software = (string) ($vehicleForSubmission['platform_name'] ?? '');
            $assetType = $changesDevice && $changesSim
                ? 'both'
                : ($changesDevice ? 'device' : 'sim');
            if ($resubmitCourierRequest) {
                $courierRequestId = (int) $resubmitCourierRequest['id'];
                $courierWorkflow['replacement']['courier_request_id'] = $courierRequestId;
                $courierWorkflowJson = json_encode($courierWorkflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($courierWorkflowJson === false) {
                    throw new RuntimeException('Unable to encode replacement courier resubmission details.');
                }
                $updateCourierWorkflow = $conn->prepare(
                    "UPDATE courier_requests
                     SET new_customer_data = ?, software = ?, notes = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND customer_id = ? AND approval_status = 'Approved' AND courier_status = 'Reached'"
                );
                if (!$updateCourierWorkflow) {
                    throw new RuntimeException('Unable to prepare delivered courier resubmission.');
                }
                $updateCourierWorkflow->bind_param(
                    'sssii',
                    $courierWorkflowJson,
                    $software,
                    $notes,
                    $courierRequestId,
                    $customerIdForSubmission
                );
                if (!$updateCourierWorkflow->execute() || $updateCourierWorkflow->affected_rows !== 1) {
                    $updateCourierWorkflow->close();
                    throw new InvalidArgumentException('The delivered courier request changed; refresh and resubmit.');
                }
                $updateCourierWorkflow->close();
                $resubmitCourierRequest['new_customer_data'] = $courierWorkflowJson;
                $resubmitCourierRequest['software'] = $software;
                $newSubmissionId = createCourierCustomerVerification(
                    $conn,
                    [$resubmitCourierRequest],
                    $submitterUserId
                );
            } else {
                $courierInsert = $conn->prepare(
                    "INSERT INTO courier_requests
                        (courier_to_person, customer_id, is_new_customer, new_customer_data,
                         asset_type, device_count, device_model_id, device_id,
                         sim_count, sim_type, sim_id, software, request_date, notes,
                         courier_date, approval_status, requested_by_user_id, requested_by_name)
                     VALUES ('Customer', ?, 0, ?, ?, ?, NULLIF(?, 0), NULLIF(?, 0),
                             ?, NULLIF(?, ''), NULLIF(?, 0), ?, ?, ?, ?, 'Pending Approval', ?, ?)"
                );
                if (!$courierInsert) {
                    throw new RuntimeException('Unable to prepare replacement courier request.');
                }
                $courierInsert->bind_param(
                    'issiiiisissssis',
                    $customerIdForSubmission,
                    $courierWorkflowJson,
                    $assetType,
                    $deviceCount,
                    $newDeviceModelId,
                    $deviceId,
                    $simCount,
                    $simType,
                    $simId,
                    $software,
                    $replacementDate,
                    $notes,
                    $replacementDate,
                    $submitterId,
                    $currentUser['username']
                );
                if (!$courierInsert->execute()) {
                    $error = $courierInsert->error;
                    $courierInsert->close();
                    throw new RuntimeException('Unable to create replacement courier request: ' . $error);
                }
                $courierRequestId = (int) $courierInsert->insert_id;
                $courierInsert->close();

                $requestCode = 'CR-' . str_pad((string) $courierRequestId, 4, '0', STR_PAD_LEFT);
                $requestCodeStmt = $conn->prepare('UPDATE courier_requests SET request_code = ? WHERE id = ?');
                $requestCodeStmt->bind_param('si', $requestCode, $courierRequestId);
                if (!$requestCodeStmt->execute()) {
                    $requestCodeStmt->close();
                    throw new RuntimeException('Unable to set replacement courier request code.');
                }
                $requestCodeStmt->close();

                if ($deviceId > 0) {
                    $reserveDevice = $conn->prepare(
                        "UPDATE devices SET status = 'reserved'
                         WHERE id = ? AND status = 'available'"
                    );
                    $reserveDevice->bind_param('i', $deviceId);
                    if (!$reserveDevice->execute() || $reserveDevice->affected_rows !== 1) {
                        $reserveDevice->close();
                        throw new RuntimeException('Selected replacement device is no longer available.');
                    }
                    $reserveDevice->close();
                }
                if ($simId > 0) {
                    $reserveSim = $conn->prepare(
                        "UPDATE sims SET status = 'reserved'
                         WHERE id = ? AND status = 'available'"
                    );
                    $reserveSim->bind_param('i', $simId);
                    if (!$reserveSim->execute() || $reserveSim->affected_rows !== 1) {
                        $reserveSim->close();
                        throw new RuntimeException('Selected replacement SIM is no longer available.');
                    }
                    $reserveSim->close();
                }

                $assignmentStmt = $conn->prepare(
                    'INSERT INTO courier_request_asset_assignments
                        (request_id, asset_type, vehicle_index, customer_vehicle_id)
                     VALUES (?, ?, 0, ?)'
                );
                foreach ($changesDevice ? ['device'] : [] as $assetTypeForAssignment) {
                    $assignmentStmt->bind_param('isi', $courierRequestId, $assetTypeForAssignment, $vehicleId);
                    if (!$assignmentStmt->execute()) {
                        $assignmentStmt->close();
                        throw new RuntimeException('Unable to assign replacement device to courier request.');
                    }
                }
                foreach ($changesSim ? ['sim'] : [] as $assetTypeForAssignment) {
                    $assignmentStmt->bind_param('isi', $courierRequestId, $assetTypeForAssignment, $vehicleId);
                    if (!$assignmentStmt->execute()) {
                        $assignmentStmt->close();
                        throw new RuntimeException('Unable to assign replacement SIM to courier request.');
                    }
                }
                $assignmentStmt->close();

                $courierWorkflow['replacement']['courier_request_id'] = $courierRequestId;
                $linkedCourierWorkflowJson = json_encode(
                    $courierWorkflow,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
                if ($linkedCourierWorkflowJson === false) {
                    throw new RuntimeException('Unable to link replacement details to the courier request.');
                }
                $linkCourierWorkflow = $conn->prepare(
                    'UPDATE courier_requests SET new_customer_data = ?
                     WHERE id = ? AND approval_status = \'Pending Approval\''
                );
                if (!$linkCourierWorkflow) {
                    throw new RuntimeException('Unable to prepare replacement courier details link.');
                }
                $linkCourierWorkflow->bind_param('si', $linkedCourierWorkflowJson, $courierRequestId);
                if (!$linkCourierWorkflow->execute() || $linkCourierWorkflow->affected_rows !== 1) {
                    $linkCourierWorkflow->close();
                    throw new RuntimeException('Unable to save replacement details to the courier request.');
                }
                $linkCourierWorkflow->close();
            }
        }
        $conn->commit();
        $conn->close();
        sendResponse(true, $viaCourier
            ? ($resubmitCourierRequest
                ? 'Replacement resubmitted for Admin verification using the delivered courier request.'
                : 'Vehicle replacement sent to courier for approval.')
            : 'Vehicle replacement submitted for Admin verification.', [
            'submission_id' => $newSubmissionId ?: null,
            'courier_request_id' => $viaCourier ? $courierRequestId : null,
            'status' => $viaCourier && !$resubmitCourierRequest ? 'Pending Courier Approval' : 'Pending Verification',
            'vehicle_id' => $vehicleId
        ]);
    }

    $existingRequest = $conn->prepare(
        'SELECT id, vehicle_id FROM customer_vehicle_replacements WHERE request_key = ? LIMIT 1'
    );
    if (!$existingRequest) {
        throw new RuntimeException('Unable to prepare replacement request lookup.');
    }
    $existingRequest->bind_param('s', $requestKey);
    if (!$existingRequest->execute()) {
        $existingRequest->close();
        throw new RuntimeException('Unable to check replacement request history.');
    }
    $existingReplacement = $existingRequest->get_result()->fetch_assoc();
    $existingRequest->close();
    if ($existingReplacement) {
        if ((int) $existingReplacement['vehicle_id'] !== $vehicleId) {
            throw new InvalidArgumentException('This replacement request key belongs to a different vehicle.');
        }
        $conn->commit();
        $conn->close();
        sendResponse(true, 'Replacement was already saved.', ['replacement_id' => (int) $existingReplacement['id']]);
    }

    $vehicleStmt = $conn->prepare(
        'SELECT id, customer_id, device_id, device_model_id, imei_no, validity_months,
                sim_id_1, sim_no_1, sim_id_2, sim_no_2
         FROM customer_vehicle_details
         WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    if (!$vehicleStmt) {
        throw new RuntimeException('Unable to prepare vehicle lookup.');
    }
    $vehicleStmt->bind_param('i', $vehicleId);
    if (!$vehicleStmt->execute()) {
        $vehicleStmt->close();
        throw new RuntimeException('Unable to load the selected vehicle.');
    }
    $vehicle = $vehicleStmt->get_result()->fetch_assoc();
    $vehicleStmt->close();
    if (!$vehicle) {
        throw new InvalidArgumentException('Selected vehicle was not found.');
    }

    $customerId = (int) $vehicle['customer_id'];
    $replacementDisplay = is_array($storedSubmission['replacement_display'] ?? null)
        ? $storedSubmission['replacement_display']
        : [];
    $alreadyAppliedDevice = $isApprovalApply
        && $viaCourier
        && $changesDevice
        && (string) $vehicle['imei_no'] === $newImeiNo
        && (string) ($replacementDisplay['Existing IMEI Number'] ?? '') !== $newImeiNo;
    $alreadyAppliedSim = $isApprovalApply
        && $viaCourier
        && $changesSim
        && (string) $vehicle['sim_no_1'] === $newSimNo1
        && (string) ($replacementDisplay['Existing SIM Number 1'] ?? '') !== $newSimNo1;
    $courierRequest = null;
    $courierVerificationId = 0;
    $courierVerificationRow = null;
    $isLegacyReplacementCourier = false;
    $courierRequestId = (int) ($data['courier_request_id'] ?? 0);
    if ($isApprovalApply && $viaCourier) {
        $courierRequestStmt = $conn->prepare(
            "SELECT id, device_id, sim_id, approval_status, courier_status, new_customer_data
             FROM courier_requests
             WHERE customer_id = ? AND courier_to_person = 'Customer'
               AND approval_status = 'Approved' AND courier_status = 'Reached'
             ORDER BY id DESC FOR UPDATE"
        );
        if (!$courierRequestStmt) {
            throw new RuntimeException('Unable to prepare replacement courier reservation lookup.');
        }
        $courierRequestStmt->bind_param('i', $customerId);
        if (!$courierRequestStmt->execute()) {
            $courierRequestStmt->close();
            throw new RuntimeException('Unable to load replacement courier reservation.');
        }
        $courierRequests = $courierRequestStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $courierRequestStmt->close();
        $matchingRequests = [];
        foreach ($courierRequests as $candidateRequest) {
            if ($courierRequestId > 0 && (int) $candidateRequest['id'] !== $courierRequestId) {
                continue;
            }
            $workflow = json_decode((string) $candidateRequest['new_customer_data'], true);
            $step2 = is_array($workflow)
                ? courierReplacementWorkflowVehicleForRecord($workflow, $vehicleId)
                : null;
            if (!$step2
                || (string) ($step2['imei_no'] ?? '') !== ($changesDevice ? $newImeiNo : (string) $vehicle['imei_no'])
                || (string) ($step2['sim_no_1'] ?? '') !== ($changesSim ? $newSimNo1 : (string) $vehicle['sim_no_1'])) {
                continue;
            }
            $matchingRequests[] = $candidateRequest;
        }
        if (count($matchingRequests) !== 1) {
            throw new InvalidArgumentException('The linked courier reservation for this replacement could not be identified uniquely.');
        }
        $courierRequest = $matchingRequests[0];
        $courierRequestId = (int) $courierRequest['id'];
        $courierWorkflow = json_decode((string) $courierRequest['new_customer_data'], true);
        $courierVerificationId = (int) ($courierWorkflow['_verification']['submission_id'] ?? 0);
        if ($courierVerificationId <= 0) {
            throw new InvalidArgumentException('The replacement courier has not reached the customer yet.');
        }
        $courierVerificationStmt = $conn->prepare(
            'SELECT status, reviewer_user_id, submission_data
             FROM customer_payment_verification_submissions
             WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        if (!$courierVerificationStmt) {
            throw new RuntimeException('Unable to prepare replacement courier verification lookup.');
        }
        $courierVerificationStmt->bind_param('i', $courierVerificationId);
        if (!$courierVerificationStmt->execute()) {
            $courierVerificationStmt->close();
            throw new RuntimeException('Unable to load replacement courier verification.');
        }
        $courierVerificationRow = $courierVerificationStmt->get_result()->fetch_assoc();
        $courierVerificationStmt->close();
        $courierVerificationData = $courierVerificationRow
            ? json_decode((string) $courierVerificationRow['submission_data'], true)
            : null;
        $isCurrentReplacementCourier = is_array($courierWorkflow)
            && ($courierWorkflow['source'] ?? '') === 'customer_vehicle_replacement'
            && (int) ($courierWorkflow['_verification']['submission_id'] ?? 0) === $approvalSubmissionId
            && (int) ($courierWorkflow['replacement']['courier_request_id'] ?? 0) === $courierRequestId;
        $legacyReplacementContext = is_array($courierVerificationData)
            ? resolveCourierReplacementContext($conn, $courierVerificationData)
            : null;
        $isLegacyReplacementCourier = $legacyReplacementContext
            && (int) $legacyReplacementContext['replacement_submission_id'] === $approvalSubmissionId
            && (int) $legacyReplacementContext['courier_request_id'] === $courierRequestId;
        if (!$isCurrentReplacementCourier && !$isLegacyReplacementCourier) {
            throw new InvalidArgumentException('The courier reservation does not match this replacement verification.');
        }
    }
    $renewal = getCustomerReplacementRenewal($conn, $vehicleId, true);
    $requiresReactivation = strtolower((string) ($renewal['sim_status'] ?? '')) === 'deactive';
    if ($isApprovalApply
        && array_key_exists('requires_reactivation', $data)
        && (bool) $data['requires_reactivation'] !== $requiresReactivation) {
        throw new InvalidArgumentException('SIM status changed after this replacement was submitted. Refresh and submit the replacement again.');
    }
    $replacementValidityMonths = $requiresReactivation
        ? validateReplacementReactivationDetails(
            $conn,
            $installationPersonType,
            $installationPersonId,
            $leadClosureByType,
            $leadClosureByUserId,
            $leadClosureByTechnicianId,
            $installationDate,
            $validityId
        )
        : 0;
    $customerPaymentStmt = $conn->prepare(
        'SELECT *
         FROM customer_payments
         WHERE vehicle_id = ?
         LIMIT 1 FOR UPDATE'
    );
    if (!$customerPaymentStmt) {
        throw new RuntimeException('Unable to prepare customer payment lookup.');
    }
    $customerPaymentStmt->bind_param('i', $vehicleId);
    if (!$customerPaymentStmt->execute()) {
        $customerPaymentStmt->close();
        throw new RuntimeException('Unable to load current customer payment details.');
    }
    $existingCustomerPayment = $customerPaymentStmt->get_result()->fetch_assoc() ?: null;
    $customerPaymentStmt->close();
    if ($existingCustomerPayment && (int) $existingCustomerPayment['customer_id'] !== $customerId) {
        throw new RuntimeException('The selected vehicle is linked to a different customer payment record.');
    }
    $oldDeviceId = $vehicle['device_id'] !== null ? (int) $vehicle['device_id'] : null;
    $oldDeviceModelId = $vehicle['device_model_id'] !== null ? (int) $vehicle['device_model_id'] : null;
    $oldImeiNo = (string) ($vehicle['imei_no'] ?? '');
    $oldSimId1 = $vehicle['sim_id_1'] !== null ? (int) $vehicle['sim_id_1'] : null;
    $oldSimNo1 = (string) ($vehicle['sim_no_1'] ?? '');
    $oldSimId2 = $vehicle['sim_id_2'] !== null ? (int) $vehicle['sim_id_2'] : null;
    $oldSimNo2 = (string) ($vehicle['sim_no_2'] ?? '');
    if ($alreadyAppliedDevice) {
        $oldImeiNo = (string) ($replacementDisplay['Existing IMEI Number'] ?? '');
        $originalDeviceStmt = $conn->prepare(
            'SELECT id, device_model_id FROM devices WHERE imei_no = ? LIMIT 1 FOR UPDATE'
        );
        if (!$originalDeviceStmt) {
            throw new RuntimeException('Unable to prepare previous replacement device lookup.');
        }
        $originalDeviceStmt->bind_param('s', $oldImeiNo);
        if (!$originalDeviceStmt->execute()) {
            $originalDeviceStmt->close();
            throw new RuntimeException('Unable to load the previous replacement device.');
        }
        $originalDevice = $originalDeviceStmt->get_result()->fetch_assoc();
        $originalDeviceStmt->close();
        $oldDeviceId = $originalDevice ? (int) $originalDevice['id'] : null;
        $oldDeviceModelId = $originalDevice ? (int) $originalDevice['device_model_id'] : null;
    }
    if ($alreadyAppliedSim) {
        $oldSimNo1 = (string) ($replacementDisplay['Existing SIM Number 1'] ?? '');
        $originalSimStmt = $conn->prepare(
            'SELECT id FROM sims WHERE sim_no = ? LIMIT 1 FOR UPDATE'
        );
        if (!$originalSimStmt) {
            throw new RuntimeException('Unable to prepare previous replacement SIM lookup.');
        }
        $originalSimStmt->bind_param('s', $oldSimNo1);
        if (!$originalSimStmt->execute()) {
            $originalSimStmt->close();
            throw new RuntimeException('Unable to load the previous replacement SIM.');
        }
        $originalSim = $originalSimStmt->get_result()->fetch_assoc();
        $originalSimStmt->close();
        $oldSimId1 = $originalSim ? (int) $originalSim['id'] : null;
    }

    $installationStmt = $conn->prepare(
        'SELECT id, installation_person_type, installation_person_id,
                lead_closure_by_type, lead_closure_by_user_id,
                lead_closure_by_technician_id, installation_date
         FROM customer_installations
         WHERE vehicle_id = ? LIMIT 1 FOR UPDATE'
    );
    if (!$installationStmt) {
        throw new RuntimeException('Unable to prepare installation lookup.');
    }
    $installationStmt->bind_param('i', $vehicleId);
    if (!$installationStmt->execute()) {
        $installationStmt->close();
        throw new RuntimeException('Unable to load existing installation details.');
    }
    $oldInstallation = $installationStmt->get_result()->fetch_assoc() ?: null;
    $installationStmt->close();

    $newDeviceId = $oldDeviceId;
    $newDeviceModelId = $oldDeviceModelId;
    $newImeiValue = $oldImeiNo;
    $newSimId1 = $oldSimId1;
    $newSimValue1 = $oldSimNo1;
    $deviceAsset = null;
    $simAsset = null;

    if ($changesDevice) {
        if ($newImeiNo === $oldImeiNo) {
            throw new InvalidArgumentException('Select a different device for replacement.');
        }
        $deviceAsset = $resolveAsset($conn, 'devices', 'imei_no', $newImeiNo);
        if ($alreadyAppliedDevice
            && (int) ($deviceAsset['id'] ?? 0) !== (int) ($vehicle['device_id'] ?? 0)) {
            throw new InvalidArgumentException('The already-applied replacement device no longer matches the customer vehicle.');
        }
        if ($courierRequest && (int) ($courierRequest['device_id'] ?? 0) !== (int) ($deviceAsset['id'] ?? 0)) {
            throw new InvalidArgumentException('The reserved courier device does not match this replacement.');
        }
        if (!$alreadyAppliedDevice) {
            $requireUsableAsset(
                $deviceAsset,
                'Device',
                $courierRequest && (int) ($courierRequest['device_id'] ?? 0) === (int) ($deviceAsset['id'] ?? 0),
                $customerId
            );
        }
        $assetModelId = (int) ($deviceAsset['device_model_id'] ?? 0);
        if ($assetModelId <= 0) {
            throw new InvalidArgumentException('The selected IMEI is not linked to a valid Device Model.');
        }
        $newDeviceId = (int) $deviceAsset['id'];
        $newDeviceModelId = $assetModelId;
        $newImeiValue = $newImeiNo;
    }

    if ($changesSim) {
        if ($newSimNo1 === $oldSimNo1) {
            throw new InvalidArgumentException('Select a different SIM for replacement.');
        }
        $simAsset = $resolveAsset($conn, 'sims', 'sim_no', $newSimNo1);
        if ($alreadyAppliedSim
            && (int) ($simAsset['id'] ?? 0) !== (int) ($vehicle['sim_id_1'] ?? 0)) {
            throw new InvalidArgumentException('The already-applied replacement SIM no longer matches the customer vehicle.');
        }
        if ($courierRequest && (int) ($courierRequest['sim_id'] ?? 0) !== (int) ($simAsset['id'] ?? 0)) {
            throw new InvalidArgumentException('The reserved courier SIM does not match this replacement.');
        }
        if (!$alreadyAppliedSim) {
            $requireUsableAsset(
                $simAsset,
                'SIM',
                $courierRequest && (int) ($courierRequest['sim_id'] ?? 0) === (int) ($simAsset['id'] ?? 0),
                $customerId
            );
        }
        $newSimId1 = (int) $simAsset['id'];
        $newSimValue1 = $newSimNo1;
    }

    $loadCurrentOwner = static function (mysqli $conn, string $assetColumn, int $assetId): ?array {
        $statement = $conn->prepare(
            "SELECT sa.owner_type, sa.owner_id,
                    (SELECT installation_status FROM dealers WHERE id = sa.owner_id AND sa.owner_type = 'dealer' LIMIT 1) AS owner_installation_status
             FROM stock_allocations sa
             WHERE sa.{$assetColumn} = ?
             ORDER BY sa.created_at DESC, sa.id DESC
             LIMIT 1 FOR UPDATE"
        );
        if (!$statement) {
            throw new RuntimeException('Unable to prepare current stock owner lookup.');
        }
        $statement->bind_param('i', $assetId);
        if (!$statement->execute()) {
            $statement->close();
            throw new RuntimeException('Unable to load current stock owner.');
        }
        $owner = $statement->get_result()->fetch_assoc() ?: null;
        $statement->close();
        return $owner;
    };
    $selectedDevice = $deviceAsset;
    if (!$selectedDevice && $oldDeviceId) {
        $selectedDevice = $loadCurrentOwner($conn, 'device_id', $oldDeviceId);
    }
    $selectedSim = $simAsset;
    if (!$selectedSim && $oldSimId1) {
        $selectedSim = $loadCurrentOwner($conn, 'sim_id', $oldSimId1);
    }
    $deviceOwnerKey = $ownerKey($selectedDevice);
    $simOwnerKey = $ownerKey($selectedSim);
    if ($deviceOwnerKey && $simOwnerKey && $deviceOwnerKey !== $simOwnerKey) {
        throw new InvalidArgumentException('The selected Device and SIM must belong to the same current owner.');
    }
    $currentOwner = $deviceOwnerKey ? $selectedDevice : ($simOwnerKey ? $selectedSim : null);
    if ($requiresReactivation) {
        if ($currentOwner && $installationPersonType !== 'Direct') {
            $ownerType = strtolower((string) $currentOwner['owner_type']);
            $expectedType = $ownerType === 'technician' ? 'Technician' : 'Dealer';
            $expectedPersonType = $expectedType === 'Dealer'
                ? (strtolower((string) ($currentOwner['owner_installation_status'] ?? '')) === 'offsite' ? 'Offsite Dealer' : 'Onsite Dealer')
                : 'Technician';
            if ((int) ($currentOwner['owner_id'] ?? 0) !== $installationPersonId
                || !in_array($installationPersonType, [$expectedType, $expectedPersonType], true)) {
                throw new InvalidArgumentException('Installation person must match the current Device or SIM owner.');
            }
        }

        $persistedPersonType = $installationPersonType === 'Direct'
            ? 'Direct'
            : ($installationPersonType === 'Technician' ? 'Technician' : 'Dealer');
        if ($installationPersonType === 'Technician') {
            $personStmt = $conn->prepare('SELECT id FROM technicians WHERE id = ? LIMIT 1');
            if (!$personStmt) {
                throw new RuntimeException('Unable to prepare Installation Person validation.');
            }
            $personStmt->bind_param('i', $installationPersonId);
        } elseif ($installationPersonType === 'Direct') {
            $personStmt = null;
        } else {
            $requiredStatus = $installationPersonType === 'Onsite Dealer' ? 'Onsite' : 'Offsite';
            $personStmt = $conn->prepare('SELECT id FROM dealers WHERE id = ? AND installation_status = ? LIMIT 1');
            if (!$personStmt) {
                throw new RuntimeException('Unable to prepare Installation Person validation.');
            }
            $personStmt->bind_param('is', $installationPersonId, $requiredStatus);
        }
        if ($personStmt) {
            if (!$personStmt->execute() || $personStmt->get_result()->num_rows === 0) {
                $personStmt->close();
                throw new InvalidArgumentException('Selected Installation Person does not exist or is not eligible.');
            }
            $personStmt->close();
        }

        $closureStmt = $leadClosureByType === 'Technician'
            ? $conn->prepare("SELECT id FROM technicians WHERE id = ? AND LOWER(COALESCE(status, 'active')) = 'active' LIMIT 1")
            : $conn->prepare(
                "SELECT u.id FROM users u
                 LEFT JOIN roles r ON r.id = u.role_id
                 WHERE u.id = ?
                   AND LOWER(COALESCE(u.status, 'active')) = 'active'
                   AND LOWER(COALESCE(r.status, 'active')) = 'active'
                   AND LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(r.role_name, ''), u.role, '')), ' ', ''), '_', ''), '-', '')) NOT IN ('dealer', 'technician')
                   AND NOT EXISTS (SELECT 1 FROM dealers d WHERE d.user_id = u.id)
                   AND NOT EXISTS (SELECT 1 FROM technicians t WHERE t.user_id = u.id)
                 LIMIT 1"
            );
        if (!$closureStmt) {
            throw new RuntimeException('Unable to prepare Lead Closure By validation.');
        }
        $closureId = $leadClosureByType === 'Technician'
            ? $leadClosureByTechnicianId
            : $leadClosureByUserId;
        $closureStmt->bind_param('i', $closureId);
        if (!$closureStmt->execute() || $closureStmt->get_result()->num_rows === 0) {
            $closureStmt->close();
            throw new InvalidArgumentException('Selected Lead Closure By person is inactive or does not exist.');
        }
        $closureStmt->close();
    } else {
        $persistedPersonType = $installationPersonType;
    }

    $oldInstallationPersonType = $oldInstallation['installation_person_type'] ?? null;
    $oldInstallationPersonId = $oldInstallation['installation_person_id'] ?? null;
    $oldClosureByType = $oldInstallation['lead_closure_by_type'] ?? 'ET Office';
    $oldClosureUserId = $oldInstallation['lead_closure_by_user_id'] ?? null;
    $oldClosureTechnicianId = $oldInstallation['lead_closure_by_technician_id'] ?? null;
    $oldInstallationDate = $oldInstallation['installation_date'] ?? null;
    $replacementInstallationPersonType = $requiresReactivation
        ? $persistedPersonType
        : $oldInstallationPersonType;
    $replacementInstallationPersonId = $requiresReactivation
        ? ($installationPersonId ?: null)
        : $oldInstallationPersonId;
    $replacementClosureUserId = $requiresReactivation
        ? $leadClosureByUserId
        : $oldClosureUserId;
    $replacementInstallationDate = $requiresReactivation
        ? $installationDate
        : ($oldInstallationDate ?? $renewal['installation_date'] ?? null);
    if ($requiresReactivation) {
        $installationFields = [
            'installation_person_type' => $persistedPersonType,
            'installation_person_id' => $installationPersonId ?: null,
            'lead_closure_by_type' => $leadClosureByType,
            'lead_closure_by_user_id' => $leadClosureByType === 'ET Office' ? $leadClosureByUserId : null,
            'lead_closure_by_technician_id' => $leadClosureByType === 'Technician' ? $leadClosureByTechnicianId : null,
            'installation_date' => $installationDate
        ];
        if ($oldInstallation) {
            $installationRecordId = (int) $oldInstallation['id'];
            writeChangedFields($conn, $installationRecordId, 'Customer Installation', $oldInstallation, $installationFields, $currentUser);
            $saveInstallation = $conn->prepare(
                'UPDATE customer_installations
                 SET installation_person_type = ?, installation_person_id = NULLIF(?, 0),
                     lead_closure_by_type = ?, lead_closure_by_user_id = NULLIF(?, 0),
                     lead_closure_by_technician_id = NULLIF(?, 0),
                     installation_date = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            if (!$saveInstallation) {
                throw new RuntimeException('Unable to prepare replacement installation update.');
            }
            $saveInstallation->bind_param('sisiisi', $persistedPersonType, $installationPersonId, $leadClosureByType, $leadClosureByUserId, $leadClosureByTechnicianId, $installationDate, $installationRecordId);
        } else {
            $saveInstallation = $conn->prepare(
                'INSERT INTO customer_installations
                    (customer_id, vehicle_id, installation_person_type, installation_person_id,
                     lead_closure_by_type, lead_closure_by_user_id, lead_closure_by_technician_id, installation_date)
                 VALUES (?, ?, ?, NULLIF(?, 0), ?, NULLIF(?, 0), NULLIF(?, 0), ?)'
            );
            if (!$saveInstallation) {
                throw new RuntimeException('Unable to prepare replacement installation insert.');
            }
            $saveInstallation->bind_param('iisisiis', $customerId, $vehicleId, $persistedPersonType, $installationPersonId, $leadClosureByType, $leadClosureByUserId, $leadClosureByTechnicianId, $installationDate);
        }
        if (!$saveInstallation->execute()) {
            $error = $saveInstallation->error;
            $saveInstallation->close();
            throw new RuntimeException('Unable to save replacement installation details: ' . $error);
        }
        if (!$oldInstallation) {
            $installationRecordId = (int) $saveInstallation->insert_id;
            writeCreatedFields($conn, $installationRecordId, 'Customer Installation', $installationFields, $currentUser);
        }
        $saveInstallation->close();

        if (!$renewal) {
            throw new InvalidArgumentException('Deactive SIM renewal details were not found.');
        }
        $renewalId = (int) $renewal['id'];
        $nextRenewalDate = renewalAddCalendarMonths($installationDate, $replacementValidityMonths);
        $renewalUpdate = $conn->prepare(
            "UPDATE customer_renewals
             SET sim_status = 'Active', validity_months = ?, installation_date = ?,
                 next_renewal_date = ?, last_renewed_date = ?, safe_custody_date = NULL
             WHERE id = ?"
        );
        if (!$renewalUpdate) {
            throw new RuntimeException('Unable to prepare renewal reactivation update.');
        }
        $renewalUpdate->bind_param(
            'isssi',
            $replacementValidityMonths,
            $installationDate,
            $nextRenewalDate,
            $installationDate,
            $renewalId
        );
        if (!$renewalUpdate->execute()) {
            $error = $renewalUpdate->error;
            $renewalUpdate->close();
            throw new RuntimeException('Unable to reactivate replacement renewal: ' . $error);
        }
        $renewalUpdate->close();
        $renewalActorId = (int) ($currentUser['auth_user_id'] ?? $currentUser['user_id'] ?? 0);
        if (!renewalHistoryInsert(
            $conn,
            $renewal,
            'Reactivate SIM',
            $renewalActorId > 0 ? $renewalActorId : null,
            'Active',
            $replacementValidityMonths,
            $nextRenewalDate,
            [],
            'SIM reactivated through device/SIM replacement.',
            $installationDate
        )) {
            throw new RuntimeException('Unable to record SIM reactivation history.');
        }
    }

    $vehicleAssignments = [];
    if ($changesDevice) {
        $vehicleAssignments[] = 'device_id = ?';
        $vehicleAssignments[] = 'device_model_id = ?';
        $vehicleAssignments[] = 'imei_no = ?';
    }
    if ($changesSim) {
        $vehicleAssignments[] = 'sim_id_1 = ?';
        $vehicleAssignments[] = 'sim_no_1 = ?';
    }
    if ($requiresReactivation) {
        $vehicleAssignments[] = 'validity_months = ?';
    }
    $vehicleValues = [];
    if ($changesDevice) {
        array_push($vehicleValues, $newDeviceId, $newDeviceModelId, $newImeiValue);
    }
    if ($changesSim) {
        array_push($vehicleValues, $newSimId1, $newSimValue1);
    }
    if ($requiresReactivation) {
        $vehicleValues[] = $replacementValidityMonths;
    }
    $vehicleValues[] = $vehicleId;
    $vehicleFields = [];
    if ($changesDevice) {
        $vehicleFields = [
            'device_id' => $newDeviceId,
            'device_model_id' => $newDeviceModelId,
            'imei_no' => $newImeiValue
        ];
    }
    if ($changesSim) {
        $vehicleFields['sim_id_1'] = $newSimId1;
        $vehicleFields['sim_no_1'] = $newSimValue1;
    }
    if ($requiresReactivation) {
        $vehicleFields['validity_months'] = $replacementValidityMonths;
    }
    writeChangedFields($conn, $vehicleId, 'Customer Vehicle Details', $vehicle, $vehicleFields, $currentUser);
    $vehicleSql = 'UPDATE customer_vehicle_details SET ' . implode(', ', $vehicleAssignments)
        . ', updated_at = CURRENT_TIMESTAMP WHERE id = ?';
    $vehicleUpdate = $conn->prepare($vehicleSql);
    if (!$vehicleUpdate) {
        throw new RuntimeException('Unable to prepare vehicle replacement update.');
    }
    $bindValues($vehicleUpdate, $vehicleValues);
    if (!$vehicleUpdate->execute()) {
        $error = $vehicleUpdate->error;
        $vehicleUpdate->close();
        throw new RuntimeException('Unable to update vehicle asset mapping: ' . $error);
    }
    $vehicleUpdate->close();

    $returnAsset = static function (mysqli $conn, string $assetType, ?int $assetId): void {
        if (!$assetId) {
            return;
        }
        $column = $assetType === 'device' ? 'device_id' : 'sim_id';
        $table = $assetType === 'device' ? 'devices' : 'sims';
        $assignmentSql = $assetType === 'device'
            ? 'SELECT id FROM customer_vehicle_details
               WHERE device_id = ? OR BINARY imei_no = BINARY (SELECT imei_no FROM devices WHERE id = ? LIMIT 1)
               LIMIT 1 FOR UPDATE'
            : 'SELECT id FROM customer_vehicle_details
               WHERE sim_id_1 = ? OR sim_id_2 = ?
                  OR BINARY sim_no_1 = BINARY (SELECT sim_no FROM sims WHERE id = ? LIMIT 1)
                  OR BINARY sim_no_2 = BINARY (SELECT sim_no FROM sims WHERE id = ? LIMIT 1)
               LIMIT 1 FOR UPDATE';
        $assignmentStmt = $conn->prepare($assignmentSql);
        if (!$assignmentStmt) {
            throw new RuntimeException('Unable to prepare returned asset assignment check.');
        }
        if ($assetType === 'device') {
            $assignmentStmt->bind_param('ii', $assetId, $assetId);
        } else {
            $assignmentStmt->bind_param('iiii', $assetId, $assetId, $assetId, $assetId);
        }
        if (!$assignmentStmt->execute()) {
            $assignmentStmt->close();
            throw new RuntimeException('Unable to verify returned asset assignment.');
        }
        $stillAssigned = $assignmentStmt->get_result()->num_rows > 0;
        $assignmentStmt->close();
        if ($stillAssigned) {
            return;
        }
        $allocationStmt = $conn->prepare(
            "SELECT owner_type, owner_id FROM stock_allocations WHERE {$column} = ? ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE"
        );
        if (!$allocationStmt) {
            throw new RuntimeException('Unable to prepare returned stock lookup.');
        }
        $allocationStmt->bind_param('i', $assetId);
        if (!$allocationStmt->execute()) {
            $allocationStmt->close();
            throw new RuntimeException('Unable to load returned stock allocation.');
        }
        $allocation = $allocationStmt->get_result()->fetch_assoc() ?: null;
        $allocationStmt->close();
        $status = $allocation ? 'allocated' : 'available';
        $statusStmt = $conn->prepare("UPDATE {$table} SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        if (!$statusStmt) {
            throw new RuntimeException('Unable to prepare returned asset status update.');
        }
        $statusStmt->bind_param('si', $status, $assetId);
        if (!$statusStmt->execute()) {
            $statusStmt->close();
            throw new RuntimeException('Unable to return the replaced asset to stock.');
        }
        $statusStmt->close();
        $deviceId = $assetType === 'device' ? $assetId : 0;
        $simId = $assetType === 'sim' ? $assetId : 0;
        $ownerType = (string) ($allocation['owner_type'] ?? '');
        $ownerId = (int) ($allocation['owner_id'] ?? 0);
        $note = 'Returned to stock after customer vehicle replacement.';
        $historyStmt = $conn->prepare(
            "INSERT INTO stock_transactions
                (device_id, sim_id, from_owner_type, from_owner_id, transaction_type, transaction_date, notes)
             VALUES (NULLIF(?, 0), NULLIF(?, 0), NULLIF(?, ''), NULLIF(?, 0), 'RETURN', CURDATE(), ?)"
        );
        if (!$historyStmt) {
            throw new RuntimeException('Unable to prepare returned stock history record.');
        }
        $historyStmt->bind_param('iisis', $deviceId, $simId, $ownerType, $ownerId, $note);
        if (!$historyStmt->execute()) {
            $historyStmt->close();
            throw new RuntimeException('Unable to record the returned asset in stock history.');
        }
        $historyStmt->close();
    };

    $consumeAsset = static function (mysqli $conn, string $assetType, ?int $assetId): void {
        if (!$assetId) {
            return;
        }
        $column = $assetType === 'device' ? 'device_id' : 'sim_id';
        $table = $assetType === 'device' ? 'devices' : 'sims';
        $allocationStmt = $conn->prepare(
            "SELECT owner_type, owner_id FROM stock_allocations WHERE {$column} = ? ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE"
        );
        if (!$allocationStmt) {
            throw new RuntimeException('Unable to prepare replacement stock allocation lookup.');
        }
        $allocationStmt->bind_param('i', $assetId);
        if (!$allocationStmt->execute()) {
            $allocationStmt->close();
            throw new RuntimeException('Unable to load replacement stock allocation.');
        }
        $allocation = $allocationStmt->get_result()->fetch_assoc() ?: null;
        $allocationStmt->close();
        if ($allocation) {
            $ownerType = (string) $allocation['owner_type'];
            $ownerId = (int) $allocation['owner_id'];
            $existingUse = $conn->prepare(
                "SELECT id FROM stock_transactions
                 WHERE {$column} = ? AND from_owner_type = ? AND from_owner_id = ?
                   AND transaction_type = 'USE' AND usage_type = 'ET' LIMIT 1"
            );
            if (!$existingUse) {
                throw new RuntimeException('Unable to prepare replacement stock usage lookup.');
            }
            $existingUse->bind_param('isi', $assetId, $ownerType, $ownerId);
            if (!$existingUse->execute()) {
                $existingUse->close();
                throw new RuntimeException('Unable to check replacement stock usage history.');
            }
            $hasUse = $existingUse->get_result()->num_rows > 0;
            $existingUse->close();
            if (!$hasUse) {
                $note = 'Customer vehicle replacement';
                $useStmt = $conn->prepare(
                    "INSERT INTO stock_transactions
                        ({$column}, from_owner_type, from_owner_id, transaction_type, usage_type, transaction_date, notes)
                     VALUES (?, ?, ?, 'USE', 'ET', CURDATE(), ?)"
                );
                if (!$useStmt) {
                    throw new RuntimeException('Unable to prepare replacement stock usage record.');
                }
                $useStmt->bind_param('isis', $assetId, $ownerType, $ownerId, $note);
                if (!$useStmt->execute()) {
                    $useStmt->close();
                    throw new RuntimeException('Unable to record replacement stock usage.');
                }
                $useStmt->close();
            }
        }
        $statusStmt = $conn->prepare("UPDATE {$table} SET status = 'used', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        if (!$statusStmt) {
            throw new RuntimeException('Unable to prepare replacement asset status update.');
        }
        $statusStmt->bind_param('i', $assetId);
        if (!$statusStmt->execute()) {
            $statusStmt->close();
            throw new RuntimeException('Unable to mark the replacement asset as used.');
        }
        $statusStmt->close();
    };

    if ($changesDevice && !$alreadyAppliedDevice && $oldDeviceId && $oldDeviceId !== $newDeviceId) {
        $consumeAsset($conn, 'device', $oldDeviceId);
    }
    if ($changesSim && !$alreadyAppliedSim && $oldSimId1 && $oldSimId1 !== $newSimId1) {
        $returnAsset($conn, 'sim', $oldSimId1);
    }
    if ($changesDevice) {
        $consumeAsset($conn, 'device', $newDeviceId);
    }
    if ($changesSim) {
        $consumeAsset($conn, 'sim', $newSimId1);
    }

    $oldPaymentStatus = $replacementTotalAmount <= 0
        ? 'Not Paid'
        : ($replacementAmountPaid >= $replacementTotalAmount ? 'Paid' : ($replacementAmountPaid > 0 ? 'Partially Paid' : 'Not Paid'));
    $replacementAmountPending = max(0, round($replacementTotalAmount - $replacementAmountPaid, 2));
    $actorId = (int) ($currentUser['auth_user_id'] ?? $currentUser['user_id'] ?? 0);
    $actorName = trim((string) ($currentUser['username'] ?? 'User'));
    $newDeviceSnapshotId = $newDeviceId;
    $newDeviceSnapshotModelId = $newDeviceModelId;
    $newSimSnapshotId1 = $newSimId1;
    $newSimSnapshotId2 = $oldSimId2;
    $newSimSnapshotNo2 = $oldSimNo2;
    $replacementValues = [
        $requestKey, $customerId, $vehicleId, $replacementType, $replacementDate, $actorId ?: null, $actorName,
        $oldDeviceId, $oldDeviceModelId, $oldImeiNo, $newDeviceSnapshotId, $newDeviceSnapshotModelId, $newImeiValue,
        $oldSimId1, $oldSimNo1, $newSimSnapshotId1, $newSimValue1,
        $oldSimId2, $oldSimNo2, $newSimSnapshotId2, $newSimSnapshotNo2,
        $oldInstallationPersonType, $oldInstallationPersonId, $oldClosureUserId, $oldInstallationDate,
        $replacementInstallationPersonType, $replacementInstallationPersonId,
        $replacementClosureUserId, $replacementInstallationDate,
        $replacementTotalAmount, $replacementAmountPaid, $replacementAmountPending, $oldPaymentStatus
    ];
    $replacementStmt = $conn->prepare(
        'INSERT INTO customer_vehicle_replacements (
            request_key, customer_id, vehicle_id, replacement_type, replacement_date,
            replaced_by_user_id, replaced_by_name, old_device_id, old_device_model_id, old_imei_no,
            new_device_id, new_device_model_id, new_imei_no, old_sim_id_1, old_sim_no_1,
            new_sim_id_1, new_sim_no_1, old_sim_id_2, old_sim_no_2, new_sim_id_2, new_sim_no_2,
            old_installation_person_type, old_installation_person_id, old_lead_closure_by_user_id, old_installation_date,
            new_installation_person_type, new_installation_person_id, new_lead_closure_by_user_id, new_installation_date,
            replacement_total_amount, replacement_amount_paid, replacement_amount_pending, replacement_payment_status
         ) VALUES (' . implode(', ', array_fill(0, count($replacementValues), '?')) . ')'
    );
    if (!$replacementStmt) {
        throw new RuntimeException('Unable to prepare replacement history record.');
    }
    $bindValues($replacementStmt, $replacementValues);
    if (!$replacementStmt->execute()) {
        $error = $replacementStmt->error;
        $replacementStmt->close();
        throw new RuntimeException('Unable to save replacement history: ' . $error);
    }
    $replacementId = (int) $replacementStmt->insert_id;
    $replacementStmt->close();

    $paymentDeviceCharge = $replacementType === 'Both Change (Device + SIM)'
        ? (float) $replacementDeviceCharge
        : ($replacementType === 'Device Change' ? $replacementTotalAmount : 0.0);
    $paymentSimCharge = $replacementType === 'Both Change (Device + SIM)'
        ? (float) $replacementSimCharge
        : ($replacementType === 'SIM Change' ? $replacementTotalAmount : 0.0);
    $paymentStatus = $replacementTotalAmount <= 0
        ? 'Not Paid'
        : ($replacementAmountPaid >= $replacementTotalAmount
            ? 'Paid'
            : ($replacementAmountPaid > 0 ? 'Partially Paid' : 'Not Paid'));
    $customerPaymentFields = [
        'total_sale_amount' => $replacementTotalAmount,
        'transaction_id' => $transactionId !== '' ? $transactionId : null,
        'payment_mode' => $paymentMode !== '' ? $paymentMode : null,
        'device_charge' => $paymentDeviceCharge,
        'software_charge' => 0,
        'technician_charge' => 0,
        'sim_charge' => $paymentSimCharge,
        'courier_charge' => 0,
        'total_amount' => $replacementTotalAmount,
        'amount_paid' => $replacementAmountPaid,
        'amount_pending' => $replacementAmountPending,
        'payment_status' => $paymentStatus
    ];

    if ($existingCustomerPayment) {
        $paymentId = (int) $existingCustomerPayment['id'];
        $oldAmountPaid = round((float) ($existingCustomerPayment['amount_paid'] ?? 0), 2);
        if ($oldAmountPaid > 0) {
            $historyTotalStmt = $conn->prepare(
                'SELECT COALESCE(SUM(amount), 0) AS recorded_amount
                 FROM customer_payment_transactions
                 WHERE payment_id = ?'
            );
            if (!$historyTotalStmt) {
                throw new RuntimeException('Unable to prepare previous payment history check.');
            }
            $historyTotalStmt->bind_param('i', $paymentId);
            if (!$historyTotalStmt->execute()) {
                $historyTotalStmt->close();
                throw new RuntimeException('Unable to check previous payment history.');
            }
            $recordedAmount = (float) ($historyTotalStmt->get_result()->fetch_assoc()['recorded_amount'] ?? 0);
            $historyTotalStmt->close();

            $missingOldPayment = round($oldAmountPaid - $recordedAmount, 2);
            if ($missingOldPayment > 0.005) {
                $oldPaymentMode = trim((string) ($existingCustomerPayment['payment_mode'] ?? '')) ?: 'Cash';
                $oldTransactionId = trim((string) ($existingCustomerPayment['transaction_id'] ?? ''));
                $oldPaymentDate = substr((string) $existingCustomerPayment['created_at'], 0, 10);
                $oldPaymentStatus = (string) ($existingCustomerPayment['payment_status'] ?? 'Paid');
                $oldPaymentRequestKey = 'replacement-opening-' . $replacementId;
                $oldPaymentNotes = 'Previously recorded customer payment before vehicle replacement.';
                $oldCreatedBy = $actorId ?: null;
                $oldPaymentValues = [
                    $paymentId,
                    $customerId,
                    $oldPaymentRequestKey,
                    $missingOldPayment,
                    $oldPaymentMode,
                    $oldTransactionId,
                    $oldPaymentDate,
                    $oldPaymentStatus,
                    $oldPaymentNotes,
                    $oldCreatedBy
                ];
                $oldPaymentHistoryStmt = $conn->prepare(
                    "INSERT INTO customer_payment_transactions
                        (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
                         payment_date, payment_status, notes, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), ?, ?, ?, ?)"
                );
                if (!$oldPaymentHistoryStmt) {
                    throw new RuntimeException('Unable to prepare missing previous payment history.');
                }
                $bindValues($oldPaymentHistoryStmt, $oldPaymentValues);
                if (!$oldPaymentHistoryStmt->execute()) {
                    $error = $oldPaymentHistoryStmt->error;
                    $oldPaymentHistoryStmt->close();
                    throw new RuntimeException('Unable to preserve previous payment history: ' . $error);
                }
                $oldPaymentHistoryStmt->close();
            }
        }

        $paymentUpdateValues = array_values($customerPaymentFields);
        $paymentUpdateValues[] = $paymentId;
        $paymentUpdateStmt = $conn->prepare(
            'UPDATE customer_payments
             SET total_sale_amount = ?, transaction_id = ?, payment_mode = ?,
                 device_charge = ?, software_charge = ?, technician_charge = ?, sim_charge = ?,
                 courier_charge = ?, total_amount = ?, amount_paid = ?, amount_pending = ?,
                 payment_status = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if (!$paymentUpdateStmt) {
            throw new RuntimeException('Unable to prepare replacement payment update.');
        }
        $bindValues($paymentUpdateStmt, $paymentUpdateValues);
        if (!$paymentUpdateStmt->execute()) {
            $error = $paymentUpdateStmt->error;
            $paymentUpdateStmt->close();
            throw new RuntimeException('Unable to update customer payment details: ' . $error);
        }
        $paymentUpdateStmt->close();
        writeChangedFields($conn, $paymentId, 'Customer Payment', $existingCustomerPayment, $customerPaymentFields, $currentUser);
    } else {
        $paymentValues = [$customerId, $vehicleId];
        foreach ($customerPaymentFields as $value) {
            $paymentValues[] = $value;
        }
        $paymentInsertStmt = $conn->prepare(
            'INSERT INTO customer_payments (
                customer_id, vehicle_id, total_sale_amount, transaction_id, payment_mode,
                device_charge, software_charge, technician_charge, sim_charge, courier_charge,
                total_amount, amount_paid, amount_pending, payment_status
             ) VALUES (' . implode(', ', array_fill(0, count($paymentValues), '?')) . ')'
        );
        if (!$paymentInsertStmt) {
            throw new RuntimeException('Unable to prepare replacement customer payment.');
        }
        $bindValues($paymentInsertStmt, $paymentValues);
        if (!$paymentInsertStmt->execute()) {
            $error = $paymentInsertStmt->error;
            $paymentInsertStmt->close();
            throw new RuntimeException('Unable to create replacement customer payment: ' . $error);
        }
        $paymentId = (int) $paymentInsertStmt->insert_id;
        $paymentInsertStmt->close();
        writeCreatedFields($conn, $paymentId, 'Customer Payment', [
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId
        ] + $customerPaymentFields, $currentUser);
    }

    reserveTransactionId($conn, $transactionId, 'customer_payments', (string) $paymentId);

    if ($replacementAmountPaid > 0) {
        $paymentRequestKey = $requestKey . '-payment';
        $createdById = $actorId ?: null;
        $paymentValues = [
            $replacementId,
            $paymentRequestKey,
            $replacementAmountPaid,
            $paymentMode,
            $transactionId !== '' ? $transactionId : null,
            $paymentDate,
            'Paid',
            $notes !== '' ? $notes : null,
            $createdById,
            $actorName
        ];
        $replacementPaymentStmt = $conn->prepare(
            'INSERT INTO customer_vehicle_replacement_payments (
                replacement_id, request_key, amount, payment_mode, transaction_id,
                payment_date, payment_status, notes, created_by_user_id, created_by_name
             ) VALUES (' . implode(', ', array_fill(0, count($paymentValues), '?')) . ')'
        );
        if (!$replacementPaymentStmt) {
            throw new RuntimeException('Unable to prepare replacement payment history.');
        }
        $bindValues($replacementPaymentStmt, $paymentValues);
        if (!$replacementPaymentStmt->execute()) {
            $error = $replacementPaymentStmt->error;
            $replacementPaymentStmt->close();
            throw new RuntimeException('Unable to save replacement payment: ' . $error);
        }
        $replacementPaymentId = (int) $replacementPaymentStmt->insert_id;
        $replacementPaymentStmt->close();

        $replacementHistoryRequestKey = 'replacement-payment-' . $replacementId;
        $replacementHistoryNotes = $notes !== ''
            ? 'Vehicle replacement payment: ' . $notes
            : 'Vehicle replacement payment.';
        $replacementHistoryValues = [
            $paymentId,
            $customerId,
            $replacementHistoryRequestKey,
            $replacementAmountPaid,
            $paymentMode,
            $transactionId,
            $paymentDate,
            $paymentStatus,
            $replacementHistoryNotes,
            $actorId ?: null
        ];
        $replacementHistoryStmt = $conn->prepare(
            "INSERT INTO customer_payment_transactions
                (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
                 payment_date, payment_status, notes, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), ?, ?, ?, ?)"
        );
        if (!$replacementHistoryStmt) {
            throw new RuntimeException('Unable to prepare replacement payment installment history.');
        }
        $bindValues($replacementHistoryStmt, $replacementHistoryValues);
        if (!$replacementHistoryStmt->execute()) {
            $error = $replacementHistoryStmt->error;
            $replacementHistoryStmt->close();
            throw new RuntimeException('Unable to record replacement payment in installment history: ' . $error);
        }
        $replacementHistoryStmt->close();
    }

    if ($isApprovalApply) {
        $approvedSubmission = $conn->prepare(
            "UPDATE customer_payment_verification_submissions
             SET status = 'Approved', linked_customer_id = ?, linked_vehicle_id = ?,
                 decided_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status = 'Applying' AND reviewer_user_id = ?"
        );
        if (!$approvedSubmission) {
            throw new RuntimeException('Unable to prepare replacement approval completion.');
        }
        $reviewerId = (int) ($currentUser['user_id'] ?? 0);
        $approvedSubmission->bind_param('iiii', $customerId, $vehicleId, $approvalSubmissionId, $reviewerId);
        if (!$approvedSubmission->execute() || $approvedSubmission->affected_rows !== 1) {
            $approvedSubmission->close();
            throw new RuntimeException('Unable to finalize replacement approval.');
        }
        $approvedSubmission->close();
        insertCustomerPaymentVerificationHistory(
            $conn,
            $approvalSubmissionId,
            'Applying',
            'Approved',
            null,
            $reviewerId
        );
        if ($isLegacyReplacementCourier
            && $courierVerificationId !== $approvalSubmissionId
            && $courierVerificationRow
            && $courierVerificationRow['status'] === 'Applying'
            && (int) ($courierVerificationRow['reviewer_user_id'] ?? 0) === $reviewerId) {
            $completeCourierVerification = $conn->prepare(
                "UPDATE customer_payment_verification_submissions
                 SET status = 'Approved', linked_customer_id = ?, linked_vehicle_id = ?,
                     decided_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'Applying' AND reviewer_user_id = ?"
            );
            if (!$completeCourierVerification) {
                throw new RuntimeException('Unable to prepare legacy courier verification completion.');
            }
            $completeCourierVerification->bind_param('iiii', $customerId, $vehicleId, $courierVerificationId, $reviewerId);
            if (!$completeCourierVerification->execute() || $completeCourierVerification->affected_rows !== 1) {
                $completeCourierVerification->close();
                throw new RuntimeException('Unable to complete the linked courier verification.');
            }
            $completeCourierVerification->close();
            insertCustomerPaymentVerificationHistory(
                $conn,
                $courierVerificationId,
                'Applying',
                'Approved',
                null,
                $reviewerId
            );
        }
    }
    $conn->commit();
    $conn->close();
    sendResponse(true, $isApprovalApply
        ? 'Vehicle replacement approved and applied.'
        : 'Vehicle replacement saved successfully.', [
        'replacement_id' => $replacementId,
        'vehicle_id' => $vehicleId,
        'replacement_type' => $replacementType,
        'status' => $isApprovalApply ? 'Approved' : 'Pending Verification'
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], $e instanceof InvalidArgumentException ? 400 : 500);
}
