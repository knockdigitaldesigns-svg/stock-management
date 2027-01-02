<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/date.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';
require_once '../../utils/courier_request_details.php';
require_once '../../utils/courier_payment_validation.php';
require_once '../../utils/courier_customer_validation.php';
require_once '../../utils/courier_customer_verification.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, "Method not allowed", [], [], 405);
}

$currentUser = authenticate();
ensurePermissionDefinitions(['courier.edit', 'courier.approve', 'courier.view']);
$userId = (int) ($currentUser['user_id'] ?? 0);
$canEditCourier = userHasPermission($userId, 'courier.edit');
$canApproveCourier = userHasPermission($userId, 'courier.approve');
if (!$canEditCourier && !$canApproveCourier) {
    sendResponse(false, 'Unauthorized: You do not have permission to edit or approve courier requests.', [], [], 403);
}

$data = json_decode(file_get_contents("php://input"));
if (!$data || !is_object($data)) {
    sendResponse(false, "Invalid request data", [], [], 400);
}

$id = (int)($data->id ?? 0);
if ($id <= 0) {
    sendResponse(false, "Courier Request ID is required", [], [], 400);
}

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, "Database connection failed", [], [], 500);
}

require_once __DIR__ . '/setup_table.php';

// Fetch existing request
$conn->begin_transaction();
$fetchStmt = $conn->prepare("SELECT * FROM courier_requests WHERE id = ? FOR UPDATE");
$fetchStmt->bind_param("i", $id);
$fetchStmt->execute();
$existing = $fetchStmt->get_result()->fetch_assoc();
$fetchStmt->close();

if (!$existing) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, "Courier request not found", [], [], 404);
}
if (($existing['recipient_verification_status'] ?? null) === 'Pending') {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Courier details cannot be edited while recipient verification is pending.', [], [], 409);
}
if (($existing['recipient_verification_status'] ?? null) === 'Rejected') {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'A courier rejected during recipient verification cannot be edited or allocated again.', [], [], 409);
}
$isPendingCustomerDeviceAssignment = $existing['approval_status'] === 'Pending Approval'
    && $existing['courier_to_person'] === 'Customer'
    && in_array($existing['asset_type'], ['device', 'both'], true)
    && (int)($existing['device_model_id'] ?? 0) > 0
    && (int)($existing['device_id'] ?? 0) <= 0;
if (
    $existing['approval_status'] !== 'Approved'
    && !$canEditCourier
    && !($canApproveCourier && $isPendingCustomerDeviceAssignment)
) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Only users with courier edit permission can change requests before approval.', [], [], 403);
}

try {
    $courierDetails = courierRequestDetails($data, $existing);
} catch (InvalidArgumentException $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 400);
}

$currentApprovalStatus = $existing['approval_status'];
$isApprovedEdit = $currentApprovalStatus === 'Approved';
$storedWorkflowData = json_decode((string) ($existing['new_customer_data'] ?? ''), true);
$verificationLink = is_array($storedWorkflowData)
    ? ($storedWorkflowData['_verification'] ?? [])
    : [];
$verificationSubmissionId = (int) ($verificationLink['submission_id'] ?? 0);
$activationEditRequested = filter_var($data->activate_later_edit ?? false, FILTER_VALIDATE_BOOLEAN);
$isActivateLaterEdit = $activationEditRequested
    && $isApprovedEdit
    && (int) ($existing['is_new_customer'] ?? 0) === 1
    && ($existing['courier_to_person'] ?? '') === 'Customer'
    && ($existing['courier_status'] ?? '') === 'Reached'
    && $verificationSubmissionId <= 0
    && !empty($storedWorkflowData['activate_later']);
if ($activationEditRequested && !$isActivateLaterEdit) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'This courier request is no longer waiting for Activate Later details.', [], [], 409);
}
$isApprovedLinkedVerificationEdit = $isApprovedEdit && $verificationSubmissionId > 0;
$newTrackingId = trim((string)($data->tracking_id ?? $existing['tracking_id']));
$newCourierSendVia = trim((string)($data->courier_send_via ?? $existing['courier_send_via']));
$validSendVias = ['St Courier', 'ST Courier', 'Professional', 'Delhivery', 'DTDC', 'Trackon'];
if (!empty($newCourierSendVia) && !in_array($newCourierSendVia, $validSendVias, true)) {
    $conn->close();
    sendResponse(false, "Courier Send Via must be St Courier, Professional, Delhivery, DTDC, or Trackon.", [], [], 400);
}

$newDeviceCount = (int)($data->device_count ?? $existing['device_count'] ?? 1);
if ($newDeviceCount < 1) $newDeviceCount = 1;

$newSimCount = (int)($data->sim_count ?? $existing['sim_count'] ?? 1);
if ($newSimCount < 1) $newSimCount = 1;

$newCourierStatus = trim((string)($data->courier_status ?? $existing['courier_status']));
if (!in_array($newCourierStatus, ['Pending', 'Reached', 'Not Reached'], true)) {
    $newCourierStatus = $existing['courier_status'] ?: 'Pending';
}
if ($newCourierStatus === 'Reached' && $currentApprovalStatus !== 'Approved') {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Courier approval is required before marking the request Reached.', [], [], 400);
}
if (
    $currentApprovalStatus === 'Approved'
    && $existing['courier_to_person'] === 'Customer'
    && $newCourierStatus === 'Reached'
    && $existing['courier_status'] !== 'Reached'
) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Use Courier tracking update to mark an approved customer request Reached so verification can be created.', [], [], 400);
}
$newCourierReason = trim((string)($data->courier_reason ?? $existing['courier_reason']));
$newNotes = trim((string)($data->notes ?? $existing['notes']));
$newSoftware = trim((string)($data->software ?? $existing['software']));
$newRequestDate = trim((string)($data->request_date ?? $data->date ?? $existing['request_date']));
$newCourierDate = trim((string)($data->courier_date ?? $existing['courier_date']));

if (isFutureDate($newRequestDate) || isFutureDate($newCourierDate)) {
    $conn->close();
    sendResponse(false, "Future dates are not allowed", [], [], 400);
}

// Check if request is Approved
// For Pending Approval or Rejected requests
$newCourierTo = trim((string)($data->courier_to_person ?? $existing['courier_to_person']));
if (!in_array($newCourierTo, ['Dealer', 'Technician', 'Customer'], true)) {
    $newCourierTo = 'Dealer';
}

$newIsNewCustomer = $newCourierTo === 'Customer'
    && filter_var($data->is_new_customer ?? ($existing['is_new_customer'] ?? false), FILTER_VALIDATE_BOOLEAN);
if ($isActivateLaterEdit && (
    $newCourierTo !== 'Customer'
    || !$newIsNewCustomer
    || !isset($data->new_customer_data)
    || $newCourierStatus !== 'Reached'
)) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Activate Later edits must keep this reached new-customer courier request intact.', [], [], 400);
}
$newDealerId = $newCourierTo === 'Dealer' ? (int)($data->dealer_id ?? $existing['dealer_id']) : null;
$newTechnicianId = $newCourierTo === 'Technician' ? (int)($data->technician_id ?? $existing['technician_id']) : null;
$newCustomerId = $newCourierTo === 'Customer' && !$newIsNewCustomer
    ? (int)($data->customer_id ?? $existing['customer_id'])
    : null;
$newCustomerDataJson = $existing['new_customer_data'];
$newCustomerData = null;
if ($newCourierTo === 'Customer' && isset($data->new_customer_data)) {
    $newCustomerData = json_decode(json_encode($data->new_customer_data), true) ?: [];
    $storedReplacementData = is_array($storedWorkflowData)
        && ($storedWorkflowData['source'] ?? '') === 'customer_vehicle_replacement'
        ? $storedWorkflowData
        : null;
    if ($storedReplacementData !== null) {
        $newCustomerData['source'] = 'customer_vehicle_replacement';
        $newCustomerData['replacement'] = $storedReplacementData['replacement'] ?? [];
        $newCustomerData['replacement_display'] = $storedReplacementData['replacement_display'] ?? [];
        $replacementInfo = $newCustomerData['replacement'];
        $replacementSubmitterId = (int) (
            $replacementInfo['submitted_by_user_id']
            ?? $replacementInfo['lead_closure_by_user_id']
            ?? 0
        );
        if ($replacementSubmitterId <= 0
            && is_array($newCustomerData['vehicles'][0] ?? null)) {
            $replacementSubmitterId = (int) (
                $newCustomerData['vehicles'][0]['installation']['lead_closure_by_user_id'] ?? 0
            );
        }
        $replacementSubmitterName = (string) (
            $replacementInfo['submitted_by_name']
            ?? $storedReplacementData['replacement_display']['Lead Closure By']
            ?? ''
        );
        $replacementOldInstallationDate = (string) (
            $replacementInfo['existing_installation_date']
            ?? $storedReplacementData['replacement_display']['Existing Installation Date']
            ?? ''
        );
        if ($replacementOldInstallationDate === ''
            && is_array($newCustomerData['vehicles'][0] ?? null)) {
            $replacementOldInstallationDate = (string) (
                $newCustomerData['vehicles'][0]['installation']['installation_date'] ?? ''
            );
        }
        $replacementVehicleCount = (int) ($newCustomerData['vehicle_count'] ?? 1);
        $replacementVehicles = is_array($newCustomerData['vehicles'] ?? null)
            ? $newCustomerData['vehicles']
            : [];
        $replacementStep2 = is_array($storedReplacementData['step2'] ?? null)
            ? $storedReplacementData['step2']
            : [];
        if (!$replacementStep2 && is_array($replacementVehicles[0] ?? null)) {
            $firstReplacementVehicle = $replacementVehicles[0];
            $replacementStep2 = [
                'vehicle_record_id' => (int) (
                    $replacementInfo['vehicle_id']
                    ?? $firstReplacementVehicle['vehicle_record_id']
                    ?? 0
                ),
                'vehicle_no' => (string) ($firstReplacementVehicle['vehicle_no'] ?? ''),
                'vehicle_type_id' => (int) ($firstReplacementVehicle['vehicle_type_id'] ?? 0),
                'device_model_id' => (int) ($firstReplacementVehicle['device_model_id'] ?? 0),
                'imei_no' => (string) ($firstReplacementVehicle['imei_no'] ?? ''),
                'sim_no_1' => (string) ($firstReplacementVehicle['sim_no_1'] ?? ''),
                'sim_no_2' => (string) ($firstReplacementVehicle['sim_no_2'] ?? ''),
                'validity_id' => (int) ($firstReplacementVehicle['validity_id'] ?? 0),
                'append_vehicle' => false
            ];
        }
        $newCustomerData['step2'] = $replacementStep2;
        $replacementTotal = (float) ($replacementInfo['replacement_total_amount'] ?? 0);
        $replacementPaid = (float) ($replacementInfo['replacement_amount_paid'] ?? 0);
        $replacementPending = (float) (
            $replacementInfo['replacement_amount_pending']
            ?? max(0, $replacementTotal - $replacementPaid)
        );
        $replacementStatus = (string) (
            $replacementInfo['replacement_payment_status']
            ?? ($replacementTotal <= 0
                ? 'Not Paid'
                : ($replacementPaid >= $replacementTotal
                    ? 'Paid'
                    : ($replacementPaid > 0 ? 'Partially Paid' : 'Not Paid')))
        );
        $replacementType = (string) ($replacementInfo['replacement_type'] ?? '');
        $replacementDeviceCharge = (float) (
            $replacementInfo['replacement_device_charge']
            ?? (in_array($replacementType, ['Device Change', 'Both Change (Device + SIM)'], true)
                ? $replacementTotal
                : 0)
        );
        $replacementSimCharge = (float) (
            $replacementInfo['replacement_sim_charge']
            ?? ($replacementType === 'SIM Change' ? $replacementTotal : 0)
        );
        $replacementPaymentMode = trim((string) ($replacementInfo['payment_mode'] ?? ''));
        $replacementTransactionId = trim((string) ($replacementInfo['transaction_id'] ?? ''));
        $replacementPaymentDate = trim((string) (
            $replacementInfo['payment_date']
            ?? $replacementInfo['replacement_date']
            ?? date('Y-m-d')
        ));
        if ($replacementPaymentDate === '') {
            $replacementPaymentDate = trim((string) ($replacementInfo['replacement_date'] ?? date('Y-m-d')));
        }
        $replacementPaymentEntries = [];
        if ($replacementPaid > 0) {
            $replacementPaymentEntries[] = [
                'request_key' => 'replacement-' . substr(
                    hash('sha256', (string) ($replacementInfo['request_key'] ?? $id)),
                    0,
                    24
                ),
                'transaction_type' => $replacementPaymentMode === 'Cash' ? 'none' : 'new',
                'transaction_id' => $replacementPaymentMode === 'Cash' ? '' : $replacementTransactionId,
                'original_transaction_amount' => $replacementPaymentMode === 'Cash' ? null : $replacementPaid,
                'allocation_amount' => $replacementPaid,
                'amount' => $replacementPaid,
                'payment_mode' => $replacementPaymentMode,
                'payment_date' => $replacementPaymentDate
            ];
        }
        foreach ($replacementVehicles as &$replacementVehicle) {
            $replacementVehicle['installation'] = [
                'installation_person_type' => 'Direct',
                'installation_person_id' => null,
                'lead_closure_by_type' => 'ET Office',
                'lead_closure_by_user_id' => $replacementSubmitterId,
                'lead_closure_by_name' => $replacementSubmitterName,
                'installation_date' => $replacementOldInstallationDate
            ];
            $replacementVehicle['payment_part1'] = [
                'total_sale_amount' => $replacementTotal,
                'payment_mode' => $replacementPaymentMode,
                'transaction_id' => $replacementTransactionId,
                'payment_date' => $replacementPaymentDate
            ];
            $replacementVehicle['payment_part2'] = [
                'total_sale_amount' => $replacementTotal,
                'device_charge' => $replacementDeviceCharge,
                'software_charge' => 0,
                'technician_charge' => 0,
                'sim_charge' => $replacementSimCharge,
                'courier_charge' => 0,
                'total_amount' => $replacementTotal,
                'amount_paid' => $replacementPaid,
                'amount_pending' => $replacementPending,
                'payment_status' => $replacementStatus,
                'payment_mode' => $replacementPaymentMode,
                'transaction_id' => $replacementTransactionId,
                'payment_date' => $replacementPaymentDate,
                'transaction_entries' => $replacementPaymentEntries
            ];
        }
        unset($replacementVehicle);
        $newCustomerData['vehicle_count'] = $replacementVehicleCount;
        $newCustomerData['vehicles'] = $replacementVehicles;
        $newCustomerData['step3'] = $replacementVehicles[0]['installation'] ?? [];
        $newCustomerData['step4'] = [
            'totalSaleAmount' => $replacementTotal,
            'paymentMode' => $replacementPaymentMode,
            'transactionId' => $replacementTransactionId
        ];
        $newCustomerData['step5'] = [
            'totalAmount' => $replacementTotal,
            'amountPaid' => $replacementPaid,
            'amountPending' => $replacementPending,
            'paymentStatus' => $replacementStatus,
            'paymentMode' => $replacementPaymentMode,
            'transactionId' => $replacementTransactionId,
            'transaction_entries' => $replacementPaymentEntries,
            'deviceCharge' => $replacementDeviceCharge,
            'softwareCharge' => 0,
            'technicianCharge' => 0,
            'simCharge' => $replacementSimCharge,
            'courierCharge' => 0
        ];
        $newCustomerData['replacement']['replacement_device_charge'] = $replacementDeviceCharge;
        $newCustomerData['replacement']['replacement_sim_charge'] = $replacementSimCharge;
        $newCustomerData['replacement']['replacement_amount_pending'] = $replacementPending;
        $newCustomerData['replacement']['replacement_payment_status'] = $replacementStatus;
    }
    try {
        $newCustomerData = mapCourierSoftwareToCustomerPlatform($conn, $newCustomerData, $newSoftware);
        if ($newIsNewCustomer) {
            $step1 = $newCustomerData['step1'];
            $step1 = validateCourierNewCustomerProfile($step1);
            $newCustomerData['step1'] = array_merge($newCustomerData['step1'], $step1);
        }
        if ($isActivateLaterEdit) {
            if (!$newIsNewCustomer || trim((string) ($newCustomerData['step1']['username'] ?? '')) === '') {
                throw new InvalidArgumentException('Username is required to submit this customer for verification.');
            }
            unset($newCustomerData['activate_later'], $newCustomerData['_verification']);
        }
    } catch (InvalidArgumentException $e) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, $e->getMessage(), [], [], 400);
    }
    if ($newIsNewCustomer) {
        $step1 = $newCustomerData['step1'];
        $platformId = $step1['platform_id'];
        $platformStmt = $conn->prepare("SELECT id FROM platforms WHERE id = ? AND status = 'Active' LIMIT 1");
        $platformStmt->bind_param('i', $platformId);
        $platformStmt->execute();
        $validPlatform = $platformStmt->get_result()->fetch_assoc();
        $platformStmt->close();
        if (!$validPlatform) {
            $conn->close();
            sendResponse(false, 'Select an active Platform for the new customer.', [], [], 400);
        }
        if ($isActivateLaterEdit) {
            $username = trim((string) $step1['username']);
            $primaryMobile = trim((string) $step1['primary_mobile_no']);
            $duplicateStmt = $conn->prepare(
                'SELECT id FROM customers
                 WHERE platform_id = ?
                   AND LOWER(TRIM(username)) = LOWER(?)
                   AND TRIM(primary_mobile_no) != ?
                 LIMIT 1'
            );
            if (!$duplicateStmt) {
                $conn->rollback();
                $conn->close();
                sendResponse(false, 'Unable to prepare customer username validation.', [], [], 500);
            }
            $duplicateStmt->bind_param('iss', $platformId, $username, $primaryMobile);
            if (!$duplicateStmt->execute()) {
                $duplicateStmt->close();
                $conn->rollback();
                $conn->close();
                sendResponse(false, 'Unable to validate the customer username.', [], [], 500);
            }
            $hasUsernameConflict = $duplicateStmt->get_result()->num_rows > 0;
            $duplicateStmt->close();
            if ($hasUsernameConflict) {
                $conn->rollback();
                $conn->close();
                sendResponse(false, 'Username already exists with a different mobile number.', [], [], 409);
            }
        }
    }
    $newCustomerDataJson = json_encode($newCustomerData);
} elseif (
    in_array($newCourierTo, ['Dealer', 'Technician'], true)
    && isset($data->new_customer_data)
    && is_object($data->new_customer_data)
) {
    $newCustomerDataJson = json_encode($data->new_customer_data);
}

try {
    $paymentWorkflowData = $newCustomerData;
    if ($paymentWorkflowData === null) {
        $paymentWorkflowData = isset($data->new_customer_data) && is_object($data->new_customer_data)
            ? json_decode(json_encode($data->new_customer_data), true)
            : json_decode((string) ($existing['new_customer_data'] ?? ''), true);
    }
    validateCourierPaymentWorkflow($paymentWorkflowData, $newCourierTo, $conn);
} catch (InvalidArgumentException $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 400);
}

$verificationRevisionSnapshot = null;
$reopenApprovedVerification = false;
if ($verificationSubmissionId > 0) {
    if ($newCourierTo !== 'Customer') {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'A customer verification request cannot change recipient type.', [], [], 400);
    }
    $verificationStmt = $conn->prepare(
        'SELECT status, existing_customer_id, linked_customer_id, linked_vehicle_id,
                linked_payment_id, reviewer_user_id, rejection_reason, decided_at, submission_data
         FROM customer_payment_verification_submissions
         WHERE id = ? FOR UPDATE'
    );
    if (!$verificationStmt) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to prepare the linked verification lookup.', [], [], 500);
    }
    $verificationStmt->bind_param('i', $verificationSubmissionId);
    if (!$verificationStmt->execute()) {
        $verificationStmt->close();
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to load the linked verification request.', [], [], 500);
    }
    $verificationRow = $verificationStmt->get_result()->fetch_assoc();
    $verificationStmt->close();
    $reopenApprovedVerification = $isApprovedEdit
        && ($verificationRow['status'] ?? '') === 'Approved';
    if (!$verificationRow || (
        $verificationRow['status'] !== 'Pending Verification'
        && !$reopenApprovedVerification
    )) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Only pending verification requests or approved courier edits can be edited.', [], [], 400);
    }

    $originalSubmissionData = json_decode((string) $verificationRow['submission_data'], true);
    if (!is_array($originalSubmissionData)
        || ($originalSubmissionData['source'] ?? '') !== 'courier') {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'The linked courier verification data is invalid.', [], [], 500);
    }
    $linkedRequestIds = array_values(array_unique(array_filter(
        array_map(
            'intval',
            is_array($originalSubmissionData['courier_request_ids'] ?? null)
                ? $originalSubmissionData['courier_request_ids']
                : []
        ),
        static function (int $requestId): bool {
            return $requestId > 0;
        }
    )));
    if (!in_array($id, $linkedRequestIds, true)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'This courier request is not linked to the customer verification.', [], [], 409);
    }

    if ($reopenApprovedVerification) {
        if ($newCustomerData === null) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Customer details are required to reopen the approved verification.', [], [], 400);
        }
        $verificationCustomerId = (int) ($verificationRow['linked_customer_id'] ?? 0);
        if ($verificationCustomerId <= 0) {
            $verificationCustomerId = (int) ($verificationRow['existing_customer_id'] ?? 0);
        }
        if ($verificationCustomerId <= 0) {
            $verificationCustomerId = (int) ($existing['customer_id'] ?? 0);
        }
        if ($verificationCustomerId <= 0) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'The approved verification has no linked customer to update safely.', [], [], 409);
        }
        $verificationRevisionSnapshot = [
            'submission_id' => $verificationSubmissionId,
            'status' => (string) $verificationRow['status'],
            'existing_customer_id' => (int) ($verificationRow['existing_customer_id'] ?? 0),
            'linked_customer_id' => (int) ($verificationRow['linked_customer_id'] ?? 0),
            'linked_vehicle_id' => (int) ($verificationRow['linked_vehicle_id'] ?? 0),
            'linked_payment_id' => (int) ($verificationRow['linked_payment_id'] ?? 0),
            'reviewer_user_id' => (int) ($verificationRow['reviewer_user_id'] ?? 0),
            'rejection_reason' => $verificationRow['rejection_reason'],
            'decided_at' => $verificationRow['decided_at'],
            'submission_data' => $originalSubmissionData
        ];
    }

    if ($newCustomerData !== null) {
        $newCustomerData['_verification'] = $verificationLink;
        $newCustomerDataJson = json_encode($newCustomerData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($newCustomerDataJson === false) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Updated courier workflow data could not be encoded.', [], [], 400);
        }
        $submissionData = $originalSubmissionData;
        if ($reopenApprovedVerification) {
            $submissionData['existing_customer_id'] = $verificationCustomerId;
            $submissionData['linked_customer_id'] = $verificationCustomerId;
            $submissionData['linked_vehicle_id'] = (int) ($verificationRow['linked_vehicle_id'] ?? 0) ?: null;
            $submissionData['linked_payment_id'] = (int) ($verificationRow['linked_payment_id'] ?? 0) ?: null;
            $submissionData['customer_changed'] = true;
            $submissionData['_reopened_approved_verification'] = true;
            unset($submissionData['_rejection_snapshot']);
            $finalizedRequestIds = array_values(array_filter(
                array_map('intval', is_array($submissionData['courier_finalized_request_ids'] ?? null)
                    ? $submissionData['courier_finalized_request_ids']
                    : []),
                static function (int $requestId) use ($id): bool {
                    return $requestId > 0 && $requestId !== $id;
                }
            ));
            $submissionData['courier_finalized_request_ids'] = $finalizedRequestIds;
        }
        $submissionData['step1'] = $newCustomerData['step1'] ?? [];
        $submissionData['customer'] = $submissionData['step1'];
        unset($submissionData['payment_part1'], $submissionData['payment_part2']);
        $submittedVehicles = $newCustomerData['vehicles'] ?? null;
        if (is_array($submittedVehicles) && $submittedVehicles) {
            $previousVehicles = is_array($submissionData['vehicles'] ?? null)
                ? $submissionData['vehicles']
                : [];
            $submissionVehicles = [];
            foreach (array_values($submittedVehicles) as $vehicleIndex => $vehicle) {
                if (!is_array($vehicle)) {
                    $conn->rollback();
                    $conn->close();
                    sendResponse(false, 'Courier vehicle details are invalid.', [], [], 400);
                }
                $previousVehicle = $previousVehicles[$vehicleIndex] ?? [];
                if ($reopenApprovedVerification) {
                    $vehicle['vehicle_record_id'] = (int)($previousVehicle['vehicle_record_id'] ?? 0) ?: null;
                    $vehicle['payment_id'] = (int)($previousVehicle['payment_id'] ?? 0) ?: null;
                }
                $vehicle['changed'] = array_replace(
                    is_array($vehicle['changed'] ?? null) ? $vehicle['changed'] : [],
                    ['vehicle' => true, 'installation' => true, 'paymentPart1' => true, 'paymentPart2' => true]
                );
                $submissionVehicles[] = $vehicle;
            }
            $submissionData['vehicle_count'] = (int)($newCustomerData['vehicle_count'] ?? count($submissionVehicles));
            $submissionData['vehicles'] = $submissionVehicles;
            $firstVehicle = $submissionVehicles[0];
            $submissionData['step2'] = [
                'vehicle_no' => $firstVehicle['vehicle_no'] ?? '',
                'vehicle_type_id' => $firstVehicle['vehicle_type_id'] ?? 0,
                'device_model_id' => $firstVehicle['device_model_id'] ?? 0,
                'imei_no' => $firstVehicle['imei_no'] ?? '',
                'sim_no_1' => $firstVehicle['sim_no_1'] ?? '',
                'sim_no_2' => $firstVehicle['sim_no_2'] ?? '',
                'validity_id' => $firstVehicle['validity_id'] ?? 0
            ];
            $submissionData['step3'] = $firstVehicle['installation'] ?? [];
            if (is_array($firstVehicle['payment_part1'] ?? null)) {
                $submissionData['payment_part1'] = $firstVehicle['payment_part1'];
            }
            if (is_array($firstVehicle['payment_part2'] ?? null)) {
                $submissionData['payment_part2'] = $firstVehicle['payment_part2'];
            }
        } else {
        foreach (['step2', 'step3', 'step4', 'step5'] as $workflowStep) {
            if (array_key_exists($workflowStep, $newCustomerData)) {
                $submissionData[$workflowStep] = $newCustomerData[$workflowStep];
            }
        }
        $step2 = is_array($newCustomerData['step2'] ?? null) ? $newCustomerData['step2'] : [];
        $step3 = is_array($newCustomerData['step3'] ?? null) ? $newCustomerData['step3'] : [];
        $step4 = is_array($newCustomerData['step4'] ?? null) ? $newCustomerData['step4'] : [];
        $step5 = is_array($newCustomerData['step5'] ?? null) ? $newCustomerData['step5'] : [];
        $hasPaymentData = hasCourierPaymentData($step4, $step5);
        if ($hasPaymentData && courierPaymentTotalSaleAmount($step4, $step5) <= 0) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Total Sale Amount is required when entering payment details.', [], [], 400);
        }
        if ($hasPaymentData) {
            $submissionData['payment_part1'] = $step4;
            $submissionData['payment_part2'] = buildCourierPaymentPart2($step4, $step5);
        }
        if (hasCourierWorkflowStepData($step2)) {
            $vehicle = is_array($submissionData['vehicles'][0] ?? null)
                ? $submissionData['vehicles'][0]
                : [];
            $vehicle = array_replace($vehicle, [
                'vehicle_no' => (string) ($step2['vehicle_no'] ?? ''),
                'vehicle_type_id' => (int) ($step2['vehicle_type_id'] ?? 0),
                'device_model_id' => (int) ($step2['device_model_id'] ?? 0),
                'imei_no' => (string) ($step2['imei_no'] ?? ''),
                'sim_no_1' => (string) ($step2['sim_no_1'] ?? ''),
                'sim_no_2' => (string) ($step2['sim_no_2'] ?? ''),
                'validity_id' => (int) ($step2['validity_id'] ?? 0)
            ]);
            $vehicle['changed'] = array_replace(
                is_array($vehicle['changed'] ?? null) ? $vehicle['changed'] : [],
                [
                    'vehicle' => true,
                    'installation' => hasCourierWorkflowStepData($step3),
                    'paymentPart1' => $hasPaymentData,
                    'paymentPart2' => $hasPaymentData
                ]
            );
            if (hasCourierWorkflowStepData($step3)) {
                $vehicle['installation'] = $step3;
            }
            if ($hasPaymentData) {
                $vehicle['payment_part1'] = $step4;
                $vehicle['payment_part2'] = buildCourierPaymentPart2($step4, $step5);
            }
            if ($reopenApprovedVerification) {
                $vehicle['vehicle_record_id'] = (int) ($verificationRow['linked_vehicle_id'] ?? 0) ?: null;
                $vehicle['payment_id'] = (int) ($verificationRow['linked_payment_id'] ?? 0) ?: null;
            }
            $submissionData['vehicles'] = [$vehicle];
        } else {
            unset($submissionData['vehicles']);
        }
        }
        unset($submissionData['courier'], $submissionData['courier_request_code']);
        $submissionJson = json_encode($submissionData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($submissionJson === false || strlen($submissionJson) > 2000000) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Updated courier verification details are too large or could not be encoded.', [], [], 400);
        }
        if ($reopenApprovedVerification) {
            $updateVerification = $conn->prepare(
                "UPDATE customer_payment_verification_submissions
                 SET status = 'Pending Verification', existing_customer_id = NULLIF(?, 0),
                     reviewer_user_id = NULL, rejection_reason = NULL, decided_at = NULL,
                     submission_data = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'Approved'"
            );
        } else {
            $updateVerification = $conn->prepare(
                'UPDATE customer_payment_verification_submissions
                 SET submission_data = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = \'Pending Verification\''
            );
        }
        if (!$updateVerification) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Unable to prepare the linked verification update.', [], [], 500);
        }
        if ($reopenApprovedVerification) {
            $updateVerification->bind_param(
                'isi',
                $verificationCustomerId,
                $submissionJson,
                $verificationSubmissionId
            );
        } else {
            $updateVerification->bind_param('si', $submissionJson, $verificationSubmissionId);
        }
        if (!$updateVerification->execute()) {
            $updateVerification->close();
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Unable to update the linked customer verification request.', [], [], 500);
        }
        $updateVerification->close();
    }
}

$newAssetType = trim((string)($data->asset_type ?? $existing['asset_type']));
$deviceInput = isset($data->devices) && is_array($data->devices) && count($data->devices) > 0
    ? $data->devices[0]
    : $data;
$simInput = isset($data->sims) && is_array($data->sims) && count($data->sims) > 0
    ? $data->sims[0]
    : $data;
$newDeviceModelId = (int)($deviceInput->device_model_id ?? $data->device_model_id ?? 0);
$newDeviceId = (int)($deviceInput->device_id ?? $data->device_id ?? 0);
$newSimType = trim((string)($simInput->sim_type ?? $data->sim_type ?? ''));
$newSimId = (int)($simInput->sim_id ?? $data->sim_id ?? 0);
$newDeviceVehicleIndex = (int)($deviceInput->vehicle_index ?? 0);
$newSimVehicleIndex = (int)($simInput->vehicle_index ?? 0);

if ($isActivateLaterEdit && (
    $newSoftware !== (string) ($existing['software'] ?? '')
    || $newAssetType !== (string) ($existing['asset_type'] ?? '')
    || $newDeviceModelId !== (int) ($existing['device_model_id'] ?? 0)
    || $newDeviceId !== (int) ($existing['device_id'] ?? 0)
    || $newSimType !== (string) ($existing['sim_type'] ?? '')
    || $newSimId !== (int) ($existing['sim_id'] ?? 0)
)) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Allocated courier assets cannot be changed while activating this customer.', [], [], 400);
}

if ($newCourierTo === 'Customer' && $newCustomerData !== null) {
    $workflowVehicles = $newCustomerData['vehicles'] ?? [];
    $vehicleCount = (int)($newCustomerData['vehicle_count'] ?? count($workflowVehicles));
    if (!$workflowVehicles || $vehicleCount <= 0 || count($workflowVehicles) !== $vehicleCount) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Total Vehicle Count must match the submitted vehicle details.', [], [], 400);
    }
    if ($newDeviceId > 0 && ($newDeviceVehicleIndex < 0 || $newDeviceVehicleIndex >= $vehicleCount)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Device must be assigned to a valid vehicle.', [], [], 400);
    }
    if ($newSimId > 0 && ($newSimVehicleIndex < 0 || $newSimVehicleIndex >= $vehicleCount)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'SIM must be assigned to a valid vehicle.', [], [], 400);
    }
}

if ($verificationSubmissionId > 0 && (
    $newAssetType !== $existing['asset_type']
    || $newDeviceId !== (int) ($existing['device_id'] ?? 0)
    || $newSimId !== (int) ($existing['sim_id'] ?? 0)
)) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, 'Assets on a customer courier request cannot change after verification submission. Create a new request for different assets.', [], [], 400);
}

if ($newAssetType === 'device' || $newAssetType === 'both') {
    if ($newDeviceModelId <= 0 || $newDeviceId <= 0) {
        $conn->close();
        sendResponse(false, "Device Model and IMEI No are required for Device asset type.", [], [], 400);
    }
} else {
    $newDeviceModelId = null;
    $newDeviceId = null;
}

if ($newAssetType === 'sim' || $newAssetType === 'both') {
    if ($newSimType === '' || $newSimId <= 0) {
        $conn->close();
        sendResponse(false, "SIM Type and SIM No are required for SIM asset type.", [], [], 400);
    }
} else {
    $newSimType = null;
    $newSimId = null;
}

try {
    $originalDeviceAllocationId = null;
    $originalSimAllocationId = null;
    if ($isApprovedEdit && !$isActivateLaterEdit) {
        $originalOwnerType = strtolower((string) $existing['courier_to_person']);
        $originalOwnerId = (int) ($existing['dealer_id']
            ?? $existing['technician_id']
            ?? $existing['customer_id']
            ?? 0);
        $findAllocationId = static function (string $assetColumn, int $assetId) use (
            $conn,
            $originalOwnerType,
            $originalOwnerId
        ): ?int {
            if ($assetId <= 0 || $originalOwnerId <= 0) {
                return null;
            }
            $allocationStmt = $conn->prepare(
                "SELECT id FROM stock_allocations
                 WHERE owner_type = ? AND owner_id = ? AND `$assetColumn` = ?
                 ORDER BY id DESC LIMIT 1 FOR UPDATE"
            );
            if (!$allocationStmt) {
                throw new Exception('Unable to prepare the original courier allocation lookup: ' . $conn->error);
            }
            $allocationStmt->bind_param('sii', $originalOwnerType, $originalOwnerId, $assetId);
            if (!$allocationStmt->execute()) {
                $error = $allocationStmt->error;
                $allocationStmt->close();
                throw new Exception('Unable to load the original courier allocation: ' . $error);
            }
            $allocation = $allocationStmt->get_result()->fetch_assoc();
            $allocationStmt->close();
            return $allocation ? (int) $allocation['id'] : null;
        };
        $originalDeviceId = (int) ($existing['device_id'] ?? 0);
        $originalSimId = (int) ($existing['sim_id'] ?? 0);
        $originalDeviceAllocationId = $findAllocationId('device_id', $originalDeviceId);
        $originalSimAllocationId = $findAllocationId('sim_id', $originalSimId);
        foreach ([
            ['devices', $originalDeviceId, $originalDeviceAllocationId],
            ['sims', $originalSimId, $originalSimAllocationId]
        ] as [$inventoryTable, $assetId, $allocationId]) {
            if ($assetId <= 0 || $allocationId !== null) {
                continue;
            }
            $inventoryStmt = $conn->prepare("SELECT status FROM `$inventoryTable` WHERE id = ? FOR UPDATE");
            if (!$inventoryStmt) {
                throw new Exception('Unable to verify the existing courier asset: ' . $conn->error);
            }
            $inventoryStmt->bind_param('i', $assetId);
            if (!$inventoryStmt->execute()) {
                $error = $inventoryStmt->error;
                $inventoryStmt->close();
                throw new Exception('Unable to verify the existing courier asset: ' . $error);
            }
            $inventory = $inventoryStmt->get_result()->fetch_assoc();
            $inventoryStmt->close();
            if (!$inventory) {
                throw new Exception('An existing courier asset could not be found; no edit was saved.');
            }
            if (in_array($inventory['status'], ['allocated', 'used'], true)) {
                throw new Exception('The existing allocated courier asset could not be matched to its stock allocation; no edit was saved.');
            }
        }

        $originalRequest = $existing;
        $assignmentSnapshotStmt = $conn->prepare(
            'SELECT asset_type, vehicle_index, customer_vehicle_id, stock_allocation_id
             FROM courier_request_asset_assignments WHERE request_id = ?'
        );
        if (!$assignmentSnapshotStmt) {
            throw new Exception('Unable to prepare the original courier asset assignment snapshot.');
        }
        $assignmentSnapshotStmt->bind_param('i', $id);
        if (!$assignmentSnapshotStmt->execute()) {
            $assignmentSnapshotStmt->close();
            throw new Exception('Unable to load the original courier asset assignments.');
        }
        $originalRequest['_asset_assignments'] = $assignmentSnapshotStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $assignmentSnapshotStmt->close();
        if ($verificationRevisionSnapshot !== null) {
            $originalRequest['_verification_revision'] = $verificationRevisionSnapshot;
        }
        $originalRequestJson = json_encode($originalRequest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($originalRequestJson === false) {
            throw new Exception('The approved courier request could not be saved for approval review.');
        }
        $revisionStmt = $conn->prepare(
            'INSERT INTO courier_request_edit_revisions
                (request_id, original_request_data, original_device_allocation_id,
                 original_sim_allocation_id, created_by_user_id)
             VALUES (?, ?, NULLIF(?, 0), NULLIF(?, 0), ?)'
        );
        if (!$revisionStmt) {
            throw new Exception('Unable to prepare the approved courier edit revision: ' . $conn->error);
        }
        $revisionStmt->bind_param(
            'isiii',
            $id,
            $originalRequestJson,
            $originalDeviceAllocationId,
            $originalSimAllocationId,
            $userId
        );
        if (!$revisionStmt->execute()) {
            $error = $revisionStmt->error;
            $revisionStmt->close();
            throw new Exception('Unable to save the approved courier edit revision: ' . $error);
        }
        $revisionStmt->close();
    }

    // 1. Release old device reservation if device changed
    if ((int)$existing['device_id'] > 0 && (int)$existing['device_id'] !== $newDeviceId) {
        if ($existing['approval_status'] === 'Pending Approval') {
            $otherDevOwner = $conn->prepare("SELECT id FROM courier_requests WHERE device_id = ? AND approval_status = 'Pending Approval' AND id != ? LIMIT 1");
            $otherDevOwner->bind_param("ii", $existing['device_id'], $id);
            $otherDevOwner->execute();
            $hasOtherDevOwner = $otherDevOwner->get_result()->num_rows > 0;
            $otherDevOwner->close();
            if (!$hasOtherDevOwner) {
                $relDev = $conn->prepare("UPDATE devices SET status = 'available' WHERE id = ? AND status = 'reserved'");
                $relDev->bind_param("i", $existing['device_id']);
                if (!$relDev->execute()) {
                    throw new Exception("Failed to release Device reservation: " . $relDev->error);
                }
                $relDev->close();
            }
        }
    }

    // 2. Release old SIM reservation if SIM changed
    if ((int)$existing['sim_id'] > 0 && (int)$existing['sim_id'] !== $newSimId) {
        if ($existing['approval_status'] === 'Pending Approval') {
            $otherSimOwner = $conn->prepare("SELECT id FROM courier_requests WHERE sim_id = ? AND approval_status = 'Pending Approval' AND id != ? LIMIT 1");
            $otherSimOwner->bind_param("ii", $existing['sim_id'], $id);
            $otherSimOwner->execute();
            $hasOtherSimOwner = $otherSimOwner->get_result()->num_rows > 0;
            $otherSimOwner->close();
            if (!$hasOtherSimOwner) {
                $relSim = $conn->prepare("UPDATE sims SET status = 'available' WHERE id = ? AND status = 'reserved'");
                $relSim->bind_param("i", $existing['sim_id']);
                if (!$relSim->execute()) {
                    throw new Exception("Failed to release SIM reservation: " . $relSim->error);
                }
                $relSim->close();
            }
        }
    }

    // 3. Verify and Reserve new Device if changed or resubmitting
    if ($newDeviceId && ((int)$existing['device_id'] !== $newDeviceId || $currentApprovalStatus === 'Rejected')) {
        $devCheck = $conn->prepare("SELECT status FROM devices WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $devCheck->bind_param("i", $newDeviceId);
        $devCheck->execute();
        $devRes = $devCheck->get_result()->fetch_assoc();
        $devCheck->close();

        if (!$devRes) throw new Exception("Selected Device not found");

        $pendingCheck = $conn->prepare("SELECT id FROM courier_requests WHERE device_id = ? AND approval_status = 'Pending Approval' AND id != ? LIMIT 1");
        $pendingCheck->bind_param("ii", $newDeviceId, $id);
        $pendingCheck->execute();
        $otherDeviceOwner = $pendingCheck->get_result()->fetch_assoc();
        $pendingCheck->close();

        if ($otherDeviceOwner) {
            throw new Exception("This Device/SIM is already reserved in a pending Courier request.");
        }

        $samePendingReservation = $currentApprovalStatus === 'Pending Approval'
            && (int)$existing['device_id'] === $newDeviceId
            && $devRes['status'] === 'reserved';
        if ($devRes['status'] !== 'available' && !$samePendingReservation) {
            throw new Exception("Selected Device is already {$devRes['status']}");
        }

        if ($devRes['status'] === 'available') {
            $updDev = $conn->prepare("UPDATE devices SET status = 'reserved' WHERE id = ? AND status = 'available'");
            $updDev->bind_param("i", $newDeviceId);
            if (!$updDev->execute() || $updDev->affected_rows !== 1) {
                throw new Exception("Selected Device is no longer available to reserve.");
            }
            $updDev->close();
        }
    }

    // 4. Verify and Reserve new SIM if changed or resubmitting
    if ($newSimId && ((int)$existing['sim_id'] !== $newSimId || $currentApprovalStatus === 'Rejected')) {
        $simCheck = $conn->prepare("SELECT status FROM sims WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $simCheck->bind_param("i", $newSimId);
        $simCheck->execute();
        $simRes = $simCheck->get_result()->fetch_assoc();
        $simCheck->close();

        if (!$simRes) throw new Exception("Selected SIM not found");

        $pendingSimCheck = $conn->prepare("SELECT id FROM courier_requests WHERE sim_id = ? AND approval_status = 'Pending Approval' AND id != ? LIMIT 1");
        $pendingSimCheck->bind_param("ii", $newSimId, $id);
        $pendingSimCheck->execute();
        $otherSimOwner = $pendingSimCheck->get_result()->fetch_assoc();
        $pendingSimCheck->close();

        if ($otherSimOwner) {
            throw new Exception("This Device/SIM is already reserved in a pending Courier request.");
        }

        $samePendingReservation = $currentApprovalStatus === 'Pending Approval'
            && (int)$existing['sim_id'] === $newSimId
            && $simRes['status'] === 'reserved';
        if ($simRes['status'] !== 'available' && !$samePendingReservation) {
            throw new Exception("Selected SIM is already {$simRes['status']}");
        }

        if ($simRes['status'] === 'available') {
            $updSim = $conn->prepare("UPDATE sims SET status = 'reserved' WHERE id = ? AND status = 'available'");
            $updSim->bind_param("i", $newSimId);
            if (!$updSim->execute() || $updSim->affected_rows !== 1) {
                throw new Exception("Selected SIM is no longer available to reserve.");
            }
            $updSim->close();
        }
    }

    // If rejected request is edited, reset approval_status to 'Pending Approval'
    $newApprovalStatus = ($currentApprovalStatus === 'Rejected' || $isApprovedEdit)
        ? 'Pending Approval'
        : $currentApprovalStatus;

    $updSql = "
        UPDATE courier_requests SET
            courier_to_person = ?,
            dealer_id = NULLIF(?, 0),
            technician_id = NULLIF(?, 0),
            customer_id = NULLIF(?, 0),
            is_new_customer = ?,
            new_customer_data = ?,
            asset_type = ?,
            device_count = ?,
            device_model_id = NULLIF(?, 0),
            device_id = NULLIF(?, 0),
            sim_count = ?,
            sim_type = ?,
            sim_id = NULLIF(?, 0),
            software = ?,
            request_date = ?,
            notes = ?,
            courier_date = ?,
            tracking_id = ?,
            courier_send_via = ?,
            courier_status = ?,
            courier_reason = ?,
            approval_status = ?
        WHERE id = ?
    ";
    $updStmt = $conn->prepare($updSql);
    $updStmt->bind_param(
        "siiiissiiiisisssssssssi",
        $newCourierTo,
        $newDealerId,
        $newTechnicianId,
        $newCustomerId,
        $newIsNewCustomer,
        $newCustomerDataJson,
        $newAssetType,
        $newDeviceCount,
        $newDeviceModelId,
        $newDeviceId,
        $newSimCount,
        $newSimType,
        $newSimId,
        $newSoftware,
        $newRequestDate,
        $newNotes,
        $newCourierDate,
        $newTrackingId,
        $newCourierSendVia,
        $newCourierStatus,
        $newCourierReason,
        $newApprovalStatus,
        $id
    );
    if (!$updStmt->execute()) {
        throw new Exception("Failed to update courier request: " . $updStmt->error);
    }
    $updStmt->close();
    if ($newCourierTo === 'Customer') {
        foreach ([
            ['device', $newDeviceId, $newDeviceVehicleIndex],
            ['sim', $newSimId, $newSimVehicleIndex]
        ] as [$assignedType, $assignedAssetId, $vehicleIndex]) {
            if ($assignedAssetId <= 0) {
                $removeAssignment = $conn->prepare(
                    'DELETE FROM courier_request_asset_assignments WHERE request_id = ? AND asset_type = ?'
                );
                $removeAssignment->bind_param('is', $id, $assignedType);
                if (!$removeAssignment->execute()) {
                    $removeAssignment->close();
                    throw new Exception('Unable to remove the courier asset vehicle assignment.');
                }
                $removeAssignment->close();
                continue;
            }
            $assignmentStmt = $conn->prepare(
                'INSERT INTO courier_request_asset_assignments
                    (request_id, asset_type, vehicle_index)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE vehicle_index = VALUES(vehicle_index)'
            );
            if (!$assignmentStmt) {
                throw new Exception('Unable to prepare courier asset vehicle assignment.');
            }
            $assignmentStmt->bind_param('isi', $id, $assignedType, $vehicleIndex);
            if (!$assignmentStmt->execute()) {
                $assignmentStmt->close();
                throw new Exception('Unable to update courier asset vehicle assignment.');
            }
            $assignmentStmt->close();
        }
    }
    if ($verificationSubmissionId > 0 && $newCustomerDataJson !== null) {
        $linkedRequestIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($verificationLink['request_ids'] ?? null) ? $verificationLink['request_ids'] : []),
            static function (int $requestId): bool {
                return $requestId > 0;
            }
        )));
        if ($linkedRequestIds) {
            $linkedIdsSql = implode(',', $linkedRequestIds);
            $syncWorkflow = $conn->prepare(
                "UPDATE courier_requests SET new_customer_data = ?
                 WHERE id IN ({$linkedIdsSql}) AND approval_status IN ('Pending Approval', 'Approved')"
            );
            $syncWorkflow->bind_param('s', $newCustomerDataJson);
            if (!$syncWorkflow->execute()) {
                $syncWorkflow->close();
                throw new Exception('Unable to synchronize linked courier workflow data.');
            }
            $syncWorkflow->close();
        }
    }
    saveCourierRequestDetails($conn, $id, $courierDetails);
    if (!empty($existing['request_code']) && $newCustomerDataJson !== null) {
        $syncGroupWorkflow = $conn->prepare(
            'UPDATE courier_requests SET new_customer_data = ?
             WHERE request_code = ? AND id <> ?'
        );
        if (!$syncGroupWorkflow) {
            throw new Exception('Unable to prepare courier group workflow synchronization.');
        }
        $syncGroupWorkflow->bind_param('ssi', $newCustomerDataJson, $existing['request_code'], $id);
        if (!$syncGroupWorkflow->execute()) {
            $syncGroupWorkflow->close();
            throw new Exception('Unable to synchronize courier workflow data across the request group.');
        }
        $syncGroupWorkflow->close();
    }

    if ($isActivateLaterEdit) {
        if (!empty($existing['request_code'])) {
            $groupStmt = $conn->prepare(
                'SELECT * FROM courier_requests WHERE request_code = ? ORDER BY id FOR UPDATE'
            );
            if (!$groupStmt) {
                throw new RuntimeException('Unable to prepare Activate Later courier group lookup.');
            }
            $groupStmt->bind_param('s', $existing['request_code']);
        } else {
            $groupStmt = $conn->prepare('SELECT * FROM courier_requests WHERE id = ? FOR UPDATE');
            if (!$groupStmt) {
                throw new RuntimeException('Unable to prepare Activate Later courier request lookup.');
            }
            $groupStmt->bind_param('i', $id);
        }
        if (!$groupStmt->execute()) {
            $groupStmt->close();
            throw new RuntimeException('Unable to load the courier requests for verification.');
        }
        $courierRows = $groupStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $groupStmt->close();
        if (!$courierRows) {
            throw new RuntimeException('No courier requests were found for verification.');
        }
        foreach ($courierRows as $courierRow) {
            if (($courierRow['courier_status'] ?? '') !== 'Reached'
                || (int) ($courierRow['is_new_customer'] ?? 0) !== 1) {
                throw new RuntimeException('Every request in this group must be a reached new-customer courier.');
            }
        }

        $submitterUserId = (int) ($courierRows[0]['requested_by_user_id'] ?? 0);
        createCourierCustomerVerification(
            $conn,
            $courierRows,
            $submitterUserId > 0 ? $submitterUserId : $userId
        );

        $pendingUpdate = $conn->prepare(
            "UPDATE courier_requests SET approval_status = 'Pending Approval',
             updated_at = CURRENT_TIMESTAMP WHERE id = ?"
        );
        if (!$pendingUpdate) {
            throw new RuntimeException('Unable to prepare courier verification status update.');
        }
        foreach ($courierRows as $courierRow) {
            $courierRequestId = (int) $courierRow['id'];
            $pendingUpdate->bind_param('i', $courierRequestId);
            if (!$pendingUpdate->execute()) {
                $pendingUpdate->close();
                throw new RuntimeException('Unable to update courier verification status.');
            }
            if ($courierRequestId !== $id) {
                writeChangedFields($conn, $courierRequestId, 'Courier', $courierRow, [
                    'approval_status' => 'Pending Approval'
                ], $currentUser);
            }
        }
        $pendingUpdate->close();
    }

    // Audit Log
    $actionName = ($existing['courier_status'] !== $newCourierStatus) ? 'Courier Status Changed' : 'Courier Request Edited';
    writeChangedFields($conn, $id, 'Courier', $existing, [
        'courier_to_person' => $newCourierTo,
        'dealer_id' => $newDealerId,
        'technician_id' => $newTechnicianId,
        'customer_id' => $newCustomerId,
        'is_new_customer' => $newIsNewCustomer,
        'asset_type' => $newAssetType,
        'device_count' => $newDeviceCount,
        'device_model_id' => $newDeviceModelId,
        'device_id' => $newDeviceId,
        'sim_count' => $newSimCount,
        'sim_type' => $newSimType,
        'sim_id' => $newSimId,
        'software' => $newSoftware,
        'request_date' => $newRequestDate,
        'notes' => $newNotes,
        'courier_date' => $newCourierDate,
        'tracking_id' => $newTrackingId,
        'courier_send_via' => $newCourierSendVia,
        'courier_status' => $newCourierStatus,
        'courier_reason' => $newCourierReason,
        'approval_status' => $newApprovalStatus,
        ...$courierDetails
    ], $currentUser);

    $conn->commit();
    $conn->close();

    sendResponse(
        true,
        $isActivateLaterEdit
            ? 'Customer details submitted for verification.'
            : ($isApprovedEdit
            ? ($isApprovedLinkedVerificationEdit
                ? 'Courier edit submitted for Admin verification. The original request remains protected until review.'
                : 'Courier edit submitted for Admin approval. The existing allocation remains unchanged until approval.')
            : 'Courier request updated successfully.')
    );

} catch (Exception $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
