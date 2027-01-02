<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';
require_once '../../utils/payment_modes.php';
require_once '../../utils/transaction_ids.php';
require_once '../../utils/courier_payment_validation.php';
require_once '../../utils/customer_payment_verification.php';
require_once '../../utils/courier_customer_verification.php';
require_once '../../utils/courier_customer_validation.php';
require_once '../../utils/courier_request_revision.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, "Method not allowed", [], [], 405);
}

$currentUser = authenticate();
ensurePermissionDefinitions(['courier.approve', 'courier.view']);

if (!userHasPermission((int) ($currentUser['user_id'] ?? 0), 'courier.approve')) {
    sendResponse(false, "Unauthorized: Only authorized Admin users can approve courier requests.", [], [], 403);
}

$data = json_decode(file_get_contents("php://input"));
$id = (int)($data->id ?? 0);
$requestedVerificationId = (int)($data->verification_submission_id ?? 0);
$recipientVerificationAction = strtolower(trim((string) ($data->recipient_verification_action ?? '')));
$reviewerUserId = (int) ($currentUser['user_id'] ?? 0);
if ($id <= 0) {
    sendResponse(false, "Courier Request ID is required", [], [], 400);
}
if ($recipientVerificationAction !== ''
    && !in_array($recipientVerificationAction, ['approve', 'reject'], true)) {
    sendResponse(false, 'Invalid recipient verification action.', [], [], 400);
}

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, "Database connection failed", [], [], 500);
}

require_once __DIR__ . '/setup_table.php';

// Begin the transaction before locking the request and its assets.
$conn->begin_transaction();

// 1. Fetch courier request with FOR UPDATE lock
$fetchStmt = $conn->prepare("SELECT * FROM courier_requests WHERE id = ? FOR UPDATE");
$fetchStmt->bind_param("i", $id);
$fetchStmt->execute();
$request = $fetchStmt->get_result()->fetch_assoc();
$fetchStmt->close();

if (!$request) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, "Courier request not found", [], [], 404);
}

$editRevision = null;
try {
    $editRevision = loadCourierRequestEditRevision($conn, $id, true);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 500);
}

if ($recipientVerificationAction !== '') {
    $recipientWorkflow = json_decode((string) ($request['new_customer_data'] ?? ''), true);
    if (is_array($recipientWorkflow)
        && !empty($recipientWorkflow['_verification']['submission_id'])) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Customer-linked courier verification must be completed from its customer verification request.', [], [], 409);
    }
    if (!in_array($request['courier_to_person'], ['Dealer', 'Technician'], true)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Recipient verification is only available for dealer and technician couriers.', [], [], 400);
    }
    if ($request['approval_status'] !== 'Approved'
        || $request['courier_status'] !== 'Reached'
        || $request['recipient_verification_status'] !== 'Pending'
        || $editRevision) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'This courier must be approved, marked Reached, and awaiting recipient verification.', [], [], 409);
    }

    if ($recipientVerificationAction === 'reject') {
        try {
            foreach ([
                ['device_id', 'devices'],
                ['sim_id', 'sims']
            ] as [$assetColumn, $assetTable]) {
                $assetId = (int) ($request[$assetColumn] ?? 0);
                if ($assetId <= 0) {
                    continue;
                }
                $otherReservation = $conn->prepare(
                    "SELECT id
                     FROM courier_requests
                     WHERE {$assetColumn} = ? AND id <> ?
                       AND (approval_status = 'Pending Approval'
                            OR (approval_status = 'Approved' AND recipient_verification_status = 'Pending'))
                     LIMIT 1"
                );
                if (!$otherReservation) {
                    throw new RuntimeException('Unable to check other courier reservations.');
                }
                $otherReservation->bind_param('ii', $assetId, $id);
                if (!$otherReservation->execute()) {
                    $otherReservation->close();
                    throw new RuntimeException('Unable to check other courier reservations.');
                }
                $hasOtherReservation = $otherReservation->get_result()->num_rows > 0;
                $otherReservation->close();
                if ($hasOtherReservation) {
                    continue;
                }
                $releaseAsset = $conn->prepare(
                    "UPDATE {$assetTable} SET status = 'available' WHERE id = ? AND status = 'reserved'"
                );
                if (!$releaseAsset) {
                    throw new RuntimeException('Unable to prepare rejected courier asset release.');
                }
                $releaseAsset->bind_param('i', $assetId);
                if (!$releaseAsset->execute()) {
                    $releaseAsset->close();
                    throw new RuntimeException('Unable to release rejected courier asset.');
                }
                $releaseAsset->close();
            }

            $rejectVerification = $conn->prepare(
                "UPDATE courier_requests
                 SET recipient_verification_status = 'Rejected',
                     recipient_verified_by_user_id = ?, recipient_verified_at = CURRENT_TIMESTAMP,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND recipient_verification_status = 'Pending'"
            );
            if (!$rejectVerification) {
                throw new RuntimeException('Unable to prepare recipient verification rejection.');
            }
            $rejectVerification->bind_param('ii', $reviewerUserId, $id);
            if (!$rejectVerification->execute() || $rejectVerification->affected_rows !== 1) {
                $rejectVerification->close();
                throw new RuntimeException('Unable to reject recipient verification.');
            }
            $rejectVerification->close();
            writeAudit(
                $conn,
                $id,
                'Courier',
                'Recipient Verification Rejected — Asset Released',
                'recipient_verification_status',
                'Pending',
                'Rejected',
                $currentUser
            );
            $conn->commit();
            $conn->close();
            sendResponse(true, 'Recipient verification rejected. The courier asset was released to available stock.');
        } catch (Throwable $error) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, $error->getMessage(), [], [], 500);
        }
    }
}

$requestWorkflowData = json_decode((string) ($request['new_customer_data'] ?? ''), true);
$requestWorkflowData = is_array($requestWorkflowData) ? $requestWorkflowData : [];
$requestWorkflowData = normalizeCourierReplacementWorkflowPaymentEntries($requestWorkflowData);
$assetCountsByVehicleIndex = [];
$verificationLink = $requestWorkflowData['_verification'] ?? [];
$verificationSubmissionId = (int) ($verificationLink['submission_id'] ?? 0);
$isRecipientVerificationApproval = $recipientVerificationAction === 'approve';
$linkedRequestIds = array_values(array_unique(array_filter(
    array_map('intval', is_array($verificationLink['request_ids'] ?? null) ? $verificationLink['request_ids'] : []),
    static function (int $requestId): bool {
        return $requestId > 0;
    }
)));

if ($verificationSubmissionId > 0) {
    if ($requestedVerificationId !== $verificationSubmissionId || !in_array($id, $linkedRequestIds, true)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'This customer courier request must be approved from its linked verification request.', [], [], 403);
    }
    $verificationStmt = $conn->prepare(
        'SELECT status, reviewer_user_id, existing_customer_id, linked_customer_id, linked_vehicle_id,
                linked_payment_id, submission_data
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
    if (!$verificationRow) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Linked customer verification request was not found.', [], [], 404);
    }

    if (!empty($request['is_new_customer']) && (int) ($verificationRow['linked_customer_id'] ?? 0) <= 0) {
        try {
            $requestWorkflowData = mapCourierSoftwareToCustomerPlatform(
                $conn,
                $requestWorkflowData,
                (string) ($request['software'] ?? '')
            );
            $repairStep1 = is_array($requestWorkflowData['step1'] ?? null)
                ? $requestWorkflowData['step1']
                : [];
            $repairCustomer = validateCourierNewCustomerProfile($repairStep1);
            $repairPlatformId = (int) $repairCustomer['platform_id'];
            $repairUsername = $repairCustomer['username'];
            $repairMobile = $repairCustomer['primary_mobile_no'];

            $repairLookup = $conn->prepare(
                'SELECT id FROM customers
                 WHERE platform_id = ? AND LOWER(TRIM(username)) = LOWER(?) AND TRIM(primary_mobile_no) = ?
                 ORDER BY id ASC LIMIT 1 FOR UPDATE'
            );
            $repairLookup->bind_param('iss', $repairPlatformId, $repairUsername, $repairMobile);
            $repairLookup->execute();
            $repairCustomerRow = $repairLookup->get_result()->fetch_assoc();
            $repairLookup->close();

            if ($repairCustomerRow) {
                $repairCustomerId = (int) $repairCustomerRow['id'];
                $repairApprovalStatus = $conn->prepare(
                    "UPDATE customers SET verification_status = 'Approved', updated_at = CURRENT_TIMESTAMP WHERE id = ?"
                );
                $repairApprovalStatus->bind_param('i', $repairCustomerId);
                if (!$repairApprovalStatus->execute()) {
                    $repairApprovalStatus->close();
                    throw new Exception('Unable to approve the existing courier customer record.');
                }
                $repairApprovalStatus->close();
            } else {
                $repairPlatform = $conn->prepare(
                    "SELECT id FROM platforms WHERE id = ? AND status = 'Active' LIMIT 1"
                );
                $repairPlatform->bind_param('i', $repairPlatformId);
                $repairPlatform->execute();
                $activePlatform = $repairPlatform->get_result()->fetch_assoc();
                $repairPlatform->close();
                if (!$activePlatform) {
                    throw new InvalidArgumentException('Select an active Platform by editing this courier request.');
                }

                $repairSecondaryMobile = $repairCustomer['secondary_mobile_no'] !== ''
                    ? $repairCustomer['secondary_mobile_no']
                    : null;
                $repairEmail = $repairCustomer['email'] !== '' ? $repairCustomer['email'] : null;
                $repairInsert = $conn->prepare(
                    "INSERT INTO customers (
                        platform_id, username, primary_mobile_no, secondary_mobile_no,
                        email, location, pincode, status, verification_status,
                        verification_submission_id
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, 'Active', 'Approved', ?)"
                );
                $repairInsert->bind_param(
                    'issssssi',
                    $repairPlatformId,
                    $repairUsername,
                    $repairMobile,
                    $repairSecondaryMobile,
                    $repairEmail,
                    $repairCustomer['location'],
                    $repairCustomer['pincode'],
                    $verificationSubmissionId
                );
                if (!$repairInsert->execute()) {
                    throw new Exception('Failed to create the missing courier customer: ' . $repairInsert->error);
                }
                $repairCustomerId = (int) $repairInsert->insert_id;
                $repairInsert->close();
            }

            $repairLink = $conn->prepare(
                'UPDATE customer_payment_verification_submissions
                 SET linked_customer_id = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $repairLink->bind_param('ii', $repairCustomerId, $verificationSubmissionId);
            if (!$repairLink->execute()) {
                throw new Exception('Failed to link the courier customer record.');
            }
            $repairLink->close();
            $verificationRow['linked_customer_id'] = $repairCustomerId;
        } catch (Throwable $repairError) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, $repairError->getMessage(), [], [], 400);
        }
    }

    $verifiedSubmissionData = json_decode((string) $verificationRow['submission_data'], true);
    if (!is_array($verifiedSubmissionData)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Linked customer verification data is invalid.', [], [], 500);
    }
    $verifiedRequestIds = is_array($verifiedSubmissionData['courier_request_ids'] ?? null)
        ? array_map('intval', $verifiedSubmissionData['courier_request_ids'])
        : [];
    $replacementPayload = is_array($verifiedSubmissionData['replacement'] ?? null)
        ? $verifiedSubmissionData['replacement']
        : [];
    $isReplacementVerification = ($verifiedSubmissionData['source'] ?? '') === 'customer_vehicle_replacement'
        && !empty($replacementPayload['via_courier'])
        && (int) ($replacementPayload['courier_request_id'] ?? 0) === $id;
    if (!$isReplacementVerification && ($verifiedSubmissionData['source'] ?? '') === 'courier') {
        $legacyContext = resolveCourierReplacementContext($conn, $verifiedSubmissionData);
        if ($legacyContext && (int) $legacyContext['courier_request_id'] === $id) {
            $legacyReplacementId = (int) $legacyContext['replacement_submission_id'];
            $legacyReplacementStmt = $conn->prepare(
                'SELECT submission_data FROM customer_payment_verification_submissions
                 WHERE id = ? LIMIT 1 FOR UPDATE'
            );
            if (!$legacyReplacementStmt) {
                $conn->rollback();
                $conn->close();
                sendResponse(false, 'Unable to prepare legacy replacement verification lookup.', [], [], 500);
            }
            $legacyReplacementStmt->bind_param('i', $legacyReplacementId);
            if (!$legacyReplacementStmt->execute()) {
                $legacyReplacementStmt->close();
                $conn->rollback();
                $conn->close();
                sendResponse(false, 'Unable to load the linked legacy replacement verification.', [], [], 500);
            }
            $legacyReplacementData = json_decode(
                (string) ($legacyReplacementStmt->get_result()->fetch_assoc()['submission_data'] ?? ''),
                true
            );
            $legacyReplacementStmt->close();
            $replacementPayload = is_array($legacyReplacementData['replacement'] ?? null)
                ? $legacyReplacementData['replacement']
                : [];
            $isReplacementVerification = ($legacyReplacementData['source'] ?? '') === 'customer_vehicle_replacement'
                && !empty($replacementPayload['via_courier'])
                && (int) ($replacementPayload['vehicle_id'] ?? 0) === (int) $legacyContext['vehicle_id'];
        }
    }
    if ($isReplacementVerification
        && ($request['approval_status'] !== 'Approved' || $request['courier_status'] !== 'Reached')) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'The replacement must be courier-approved and marked Reached before asset allocation.', [], [], 409);
    }
    if ((!$isReplacementVerification && ($verifiedSubmissionData['source'] ?? '') !== 'courier')
        || !in_array($id, $verifiedRequestIds, true)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Courier request does not match the linked verification submission.', [], [], 403);
    }
    $validAssetRequestIds = array_values(array_filter($verifiedRequestIds, static function (int $requestId): bool {
        return $requestId > 0;
    }));
    if ($validAssetRequestIds) {
        $requestIdList = implode(',', $validAssetRequestIds);
        $assignmentCounts = $conn->query(
            "SELECT vehicle_index, asset_type, COUNT(*) AS asset_count
             FROM courier_request_asset_assignments
             WHERE request_id IN ({$requestIdList})
             GROUP BY vehicle_index, asset_type"
        );
        if (!$assignmentCounts) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Unable to load courier asset-to-vehicle assignments.', [], [], 500);
        }
        $assetCountsByVehicleIndex = [];
        while ($assignmentCount = $assignmentCounts->fetch_assoc()) {
            $vehicleIndex = (int)($assignmentCount['vehicle_index'] ?? 0);
            $assetType = (string)($assignmentCount['asset_type'] ?? '');
            $assetCountsByVehicleIndex[$vehicleIndex][$assetType] = (int)$assignmentCount['asset_count'];
        }
    }
    $verificationStateAllowsCommit = $request['approval_status'] === 'Approved'
        ? in_array($verificationRow['status'], ['Applying', 'Approved'], true)
        : $verificationRow['status'] === 'Applying';
    if (!$verificationStateAllowsCommit
        || (int) ($verificationRow['reviewer_user_id'] ?? 0) !== (int) ($currentUser['user_id'] ?? 0)) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'A Super Admin must start this verification approval before courier assets can be committed.', [], [], 403);
    }
    $finalizedRequestIds = array_values(array_unique(array_filter(
        array_map('intval', is_array($verifiedSubmissionData['courier_finalized_request_ids'] ?? null)
            ? $verifiedSubmissionData['courier_finalized_request_ids']
            : []),
        static function (int $requestId): bool {
            return $requestId > 0;
        }
    )));
    if (in_array($id, $finalizedRequestIds, true)) {
        $conn->commit();
        $conn->close();
        sendResponse(true, 'Courier assets for this request are already committed.');
    }

}

if ($request['approval_status'] === 'Approved'
    && $verificationSubmissionId <= 0
    && !$isRecipientVerificationApproval) {
    $conn->commit();
    $conn->close();
    sendResponse(true, 'Courier request is already approved.');
}
if ($request['approval_status'] !== 'Pending Approval'
    && !($request['approval_status'] === 'Approved'
        && ($verificationSubmissionId > 0 || $isRecipientVerificationApproval))) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, "Courier request is already {$request['approval_status']}.", [], [], 400);
}

if (($request['courier_to_person'] === 'Customer' && $verificationSubmissionId <= 0)
    || (in_array($request['courier_to_person'], ['Dealer', 'Technician'], true)
        && $verificationSubmissionId <= 0
        && $request['approval_status'] === 'Pending Approval'
        && !$editRevision)) {
    try {
        if ($editRevision) {
            reconcileCourierRequestRevisionAllocation(
                $conn,
                $editRevision,
                'device_id',
                !empty($request['device_id']) ? (int) $request['device_id'] : null,
                null,
                null
            );
            reconcileCourierRequestRevisionAllocation(
                $conn,
                $editRevision,
                'sim_id',
                !empty($request['sim_id']) ? (int) $request['sim_id'] : null,
                null,
                null
            );
            reserveCourierRequestRevisionAsset($conn, 'device', (int) ($request['device_id'] ?? 0));
            reserveCourierRequestRevisionAsset($conn, 'sim', (int) ($request['sim_id'] ?? 0));
        }

        $requestCode = trim((string) ($request['request_code'] ?? ''));
            if ($requestCode !== '') {
            $groupStmt = $conn->prepare('SELECT id FROM courier_requests WHERE request_code = ? ORDER BY id FOR UPDATE');
                if (!$groupStmt) {
                    throw new Exception('Unable to prepare courier group lookup.');
                }
                $groupStmt->bind_param('s', $requestCode);
            } else {
                $groupStmt = $conn->prepare('SELECT id FROM courier_requests WHERE id = ? FOR UPDATE');
                if (!$groupStmt) {
                    throw new Exception('Unable to prepare courier request group lookup.');
                }
                $groupStmt->bind_param('i', $id);
            }
            if (!$groupStmt->execute()) {
            throw new Exception('Unable to load the courier request group.');
        }
        $groupIds = array_map('intval', array_column($groupStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));
        $groupStmt->close();
        if (!$groupIds) {
            throw new Exception('Courier request group not found.');
        }
        $recipientVerificationRequired = in_array($request['courier_to_person'], ['Dealer', 'Technician'], true);
        $approvalUpdate = $conn->prepare($recipientVerificationRequired
            ? "UPDATE courier_requests
               SET approval_status = 'Approved', recipient_verification_status = 'Pending',
                   recipient_verified_by_user_id = NULL, recipient_verified_at = NULL,
                   recipient_verification_reason = NULL, updated_at = CURRENT_TIMESTAMP
               WHERE id = ? AND approval_status = 'Pending Approval'"
            : "UPDATE courier_requests SET approval_status = 'Approved', updated_at = CURRENT_TIMESTAMP
               WHERE id = ? AND approval_status = 'Pending Approval'"
        );
        if (!$approvalUpdate) {
            throw new Exception('Unable to prepare courier approval update.');
        }
        foreach ($groupIds as $groupId) {
            $approvalUpdate->bind_param('i', $groupId);
            if (!$approvalUpdate->execute()) {
                throw new Exception('Unable to approve the courier request group.');
            }
            writeAudit(
                $conn,
                $groupId,
                'Courier',
                'Admin Approved — Awaiting Delivery',
                'approval_status',
                'Pending Approval',
                'Approved',
                $currentUser
            );
        }
        $approvalUpdate->close();
        if ($editRevision) {
            deleteCourierRequestEditRevision($conn, $id);
        }
        $conn->commit();
        $conn->close();
        sendResponse(
            true,
            $recipientVerificationRequired
                ? 'Courier approved for delivery. Dealer/technician stock allocation will wait for reached-item verification.'
                : 'Courier request approved. Customer records and inventory allocation will remain pending until verification approval.'
        );
    } catch (Throwable $error) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, $error->getMessage(), [], [], 500);
    }
}

$courierTo = $request['courier_to_person'];
$owner_type = strtolower($courierTo);
$isNewCustomer = !empty($request['is_new_customer']);
$owner_id = 0;
if ($verificationSubmissionId > 0 && $request['courier_to_person'] === 'Customer') {
    $owner_id = (int) (
        $verificationRow['linked_customer_id']
        ?? $verificationRow['existing_customer_id']
        ?? $request['customer_id']
        ?? 0
    );
    $isNewCustomer = $owner_id <= 0 && !empty($request['is_new_customer']);
    if ($owner_id <= 0 && !$isNewCustomer) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Customer approval must be committed before courier assets can be allocated.', [], [], 409);
    }
}

if ($owner_type === 'technician') {
    $owner_id = (int)$request['technician_id'];
} elseif ($owner_type === 'dealer') {
    $owner_id = (int)$request['dealer_id'];
} elseif ($owner_type === 'customer' && !$isNewCustomer && $verificationSubmissionId <= 0) {
    $owner_id = (int)$request['customer_id'];
}

if (!$isNewCustomer && $owner_id <= 0) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, "Recipient owner ID not found for this request.", [], [], 400);
}

$device_id = !empty($request['device_id']) ? (int)$request['device_id'] : null;
$sim_id = !empty($request['sim_id']) ? (int)$request['sim_id'] : null;
if (
    $request['approval_status'] === 'Pending Approval'
    && $request['courier_to_person'] === 'Customer'
    && in_array($request['asset_type'], ['device', 'both'], true)
) {
    $requestCode = trim((string)($request['request_code'] ?? ''));
    $missingDeviceSql = $requestCode !== ''
        ? "SELECT id FROM courier_requests
           WHERE request_code = ?
             AND approval_status = 'Pending Approval'
             AND courier_to_person = 'Customer'
             AND device_model_id > 0
             AND (device_id IS NULL OR device_id = 0)
           LIMIT 1"
        : "SELECT id FROM courier_requests
           WHERE id = ?
             AND approval_status = 'Pending Approval'
             AND courier_to_person = 'Customer'
             AND device_model_id > 0
             AND (device_id IS NULL OR device_id = 0)
           LIMIT 1";
    $missingDeviceStmt = $conn->prepare($missingDeviceSql);
    if (!$missingDeviceStmt) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to verify that customer courier devices have IMEIs assigned.', [], [], 500);
    }
    if ($requestCode !== '') {
        $missingDeviceStmt->bind_param('s', $requestCode);
    } else {
        $missingDeviceStmt->bind_param('i', $id);
    }
    if (!$missingDeviceStmt->execute()) {
        $missingDeviceStmt->close();
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to verify that customer courier devices have IMEIs assigned.', [], [], 500);
    }
    $hasUnassignedDevice = $missingDeviceStmt->get_result()->num_rows > 0;
    $missingDeviceStmt->close();
    if ($hasUnassignedDevice) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Edit every customer courier device row and select its IMEI before approval.', [], [], 409);
    }
}
$allocation_date = !empty($request['courier_date']) ? $request['courier_date'] : $request['request_date'];
$software = $request['software'] ?? '';
$notes = $request['notes'] ?? '';
$allocationPayment = [
    'enabled' => false,
    'sale_amount' => 0.0,
    'device_charge' => 0.0,
    'sim_charge' => 0.0,
    'shared_charges' => 0.0,
    'amount_paid' => 0.0,
    'payment_mode' => null,
    'transaction_id' => null
];
$customerVehicleId = $verificationSubmissionId > 0
    ? (int) (
        $verificationRow['linked_vehicle_id']
        ?? ($isReplacementVerification ? ($replacementPayload['vehicle_id'] ?? 0) : 0)
    )
    : null;
$paymentId = $verificationSubmissionId > 0
    ? (int) ($verificationRow['linked_payment_id'] ?? 0)
    : 0;
$assetVehicleIndexes = ['device' => 0, 'sim' => 0];
$assetVehicleIds = ['device' => (int)($customerVehicleId ?? 0), 'sim' => (int)($customerVehicleId ?? 0)];
$assetPaymentData = ['device' => null, 'sim' => null];
if ($verificationSubmissionId > 0 && $request['courier_to_person'] === 'Customer') {
    $assignmentStmt = $conn->prepare(
        'SELECT asset_type, vehicle_index
         FROM courier_request_asset_assignments
         WHERE request_id = ?'
    );
    if (!$assignmentStmt) {
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to prepare courier asset assignment lookup.', [], [], 500);
    }
    $assignmentStmt->bind_param('i', $id);
    if (!$assignmentStmt->execute()) {
        $assignmentStmt->close();
        $conn->rollback();
        $conn->close();
        sendResponse(false, 'Unable to load courier asset vehicle assignments.', [], [], 500);
    }
    $requestAssignments = $assignmentStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $assignmentStmt->close();
    $verifiedVehicles = is_array($verifiedSubmissionData['vehicles'] ?? null)
        ? $verifiedSubmissionData['vehicles']
        : [];
    foreach ($requestAssignments as $assignment) {
        $assetType = (string)$assignment['asset_type'];
        $vehicleIndex = (int)($assignment['vehicle_index'] ?? 0);
        $vehicle = $isReplacementVerification
            ? ['vehicle_record_id' => (int) ($replacementPayload['vehicle_id'] ?? 0)]
            : ($verifiedVehicles[$vehicleIndex] ?? null);
        $vehicleId = is_array($vehicle)
            ? (int)($vehicle['vehicle_record_id'] ?? 0)
            : 0;
        if (!in_array($assetType, ['device', 'sim'], true) || $vehicleId <= 0) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'A courier asset is not linked to its permanent customer vehicle.', [], [], 409);
        }
        $assetVehicleIndexes[$assetType] = $vehicleIndex;
        $assetVehicleIds[$assetType] = $vehicleId;
        $assetPaymentData[$assetType] = $vehicle;
        $assetPaymentId = (int)($vehicle['payment_id'] ?? 0);
        if ($assetPaymentId > 0) {
            $paymentId = $assetPaymentId;
        }
        $linkAssignment = $conn->prepare(
            'UPDATE courier_request_asset_assignments
             SET customer_vehicle_id = ?
             WHERE request_id = ? AND asset_type = ?'
        );
        if (!$linkAssignment) {
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Unable to prepare the permanent courier vehicle link.', [], [], 500);
        }
        $linkAssignment->bind_param('iis', $vehicleId, $id, $assetType);
        if (!$linkAssignment->execute()) {
            $linkAssignment->close();
            $conn->rollback();
            $conn->close();
            sendResponse(false, 'Unable to link the courier asset to its permanent vehicle.', [], [], 500);
        }
        $linkAssignment->close();
    }
    if ($assetVehicleIds['device'] > 0) {
        $customerVehicleId = $assetVehicleIds['device'];
    } elseif ($assetVehicleIds['sim'] > 0) {
        $customerVehicleId = $assetVehicleIds['sim'];
    }
}
$reuseOriginalDeviceAllocation = false;
$reuseOriginalSimAllocation = false;

try {
    validateCourierPaymentWorkflow(
        $requestWorkflowData,
        (string)$request['courier_to_person'],
        $conn
    );

    // 2. Verify selected Device is available or reserved by this request.
    if ($device_id) {
        $devStmt = $conn->prepare("SELECT id, status FROM devices WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $devStmt->bind_param("i", $device_id);
        $devStmt->execute();
        $devRow = $devStmt->get_result()->fetch_assoc();
        $devStmt->close();

        if (!$devRow) {
            throw new Exception("Device associated with this request was not found.");
        }

        $devOwnerStmt = $conn->prepare("SELECT id FROM courier_requests WHERE id = ? AND device_id = ? LIMIT 1");
        $devOwnerStmt->bind_param("ii", $id, $device_id);
        $devOwnerStmt->execute();
        $deviceReservationOwner = $devOwnerStmt->get_result()->fetch_assoc();
        $devOwnerStmt->close();

        $otherDevOwnerStmt = $conn->prepare(
            "SELECT id FROM courier_requests
             WHERE device_id = ? AND id != ?
               AND (approval_status = 'Pending Approval'
                    OR (approval_status = 'Approved' AND recipient_verification_status = 'Pending'))
             LIMIT 1"
        );
        $otherDevOwnerStmt->bind_param("ii", $device_id, $id);
        $otherDevOwnerStmt->execute();
        $otherDeviceReservation = $otherDevOwnerStmt->get_result()->fetch_assoc();
        $otherDevOwnerStmt->close();

        if ($devRow['status'] === 'reserved' && (!$deviceReservationOwner || $otherDeviceReservation)) {
            throw new Exception("Device is no longer available in stock (reserved by another request or transaction).");
        }
        $isOriginalDeviceAllocation = $editRevision
            && (int) ($editRevision['original_device_allocation_id'] ?? 0) > 0
            && $device_id === (int) ($editRevision['original_request']['device_id'] ?? 0);
        if ($devRow['status'] !== 'available' && $devRow['status'] !== 'reserved' && !$isOriginalDeviceAllocation) {
            throw new Exception("Device is no longer available in stock (current status: {$devRow['status']}).");
        }
        if ($devRow['status'] === 'available' && $otherDeviceReservation) {
            throw new Exception("Device is reserved by another courier request.");
        }
    }

    // 3. Verify selected SIM is available or reserved by this request.
    if ($sim_id) {
        $simStmt = $conn->prepare("SELECT id, status, sim_validity_id FROM sims WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $simStmt->bind_param("i", $sim_id);
        $simStmt->execute();
        $simRow = $simStmt->get_result()->fetch_assoc();
        $simStmt->close();

        if (!$simRow) {
            throw new Exception("SIM associated with this request was not found.");
        }

        $simOwnerStmt = $conn->prepare("SELECT id FROM courier_requests WHERE id = ? AND sim_id = ? LIMIT 1");
        $simOwnerStmt->bind_param("ii", $id, $sim_id);
        $simOwnerStmt->execute();
        $simReservationOwner = $simOwnerStmt->get_result()->fetch_assoc();
        $simOwnerStmt->close();

        $otherSimOwnerStmt = $conn->prepare(
            "SELECT id FROM courier_requests
             WHERE sim_id = ? AND id != ?
               AND (approval_status = 'Pending Approval'
                    OR (approval_status = 'Approved' AND recipient_verification_status = 'Pending'))
             LIMIT 1"
        );
        $otherSimOwnerStmt->bind_param("ii", $sim_id, $id);
        $otherSimOwnerStmt->execute();
        $otherSimReservation = $otherSimOwnerStmt->get_result()->fetch_assoc();
        $otherSimOwnerStmt->close();

        if ($simRow['status'] === 'reserved' && (!$simReservationOwner || $otherSimReservation)) {
            throw new Exception("SIM is no longer available in stock (reserved by another request or transaction).");
        }
        $isOriginalSimAllocation = $editRevision
            && (int) ($editRevision['original_sim_allocation_id'] ?? 0) > 0
            && $sim_id === (int) ($editRevision['original_request']['sim_id'] ?? 0);
        if ($simRow['status'] !== 'available' && $simRow['status'] !== 'reserved' && !$isOriginalSimAllocation) {
            throw new Exception("SIM is no longer available in stock (current status: {$simRow['status']}).");
        }
        if ($simRow['status'] === 'available' && $otherSimReservation) {
            throw new Exception("SIM is reserved by another courier request.");
        }
    }

    // Apply submitted workflow details for both new and existing customers.
    $hasCustomerWorkflow = $verificationSubmissionId <= 0
        && $owner_type === 'customer'
        && !empty($request['new_customer_data']);
    if ($isNewCustomer || $hasCustomerWorkflow) {
        $newCustomerData = $requestWorkflowData;
        $step1 = $newCustomerData['step1'] ?? [];
        if ($isNewCustomer) {
        $validatedCustomer = validateCourierNewCustomerProfile($step1);
        $username = $validatedCustomer['username'];
        $primaryMobile = $validatedCustomer['primary_mobile_no'];
        $platformId = $validatedCustomer['platform_id'];

        // Check if customer already exists (same username + same mobile)
        $chkCust = $conn->prepare("SELECT id FROM customers WHERE platform_id = ? AND LOWER(TRIM(username)) = LOWER(?) AND TRIM(primary_mobile_no) = ? ORDER BY id ASC LIMIT 1");
        $chkCust->bind_param("iss", $platformId, $username, $primaryMobile);
        $chkCust->execute();
        $existingCust = $chkCust->get_result()->fetch_assoc();
        $chkCust->close();

        if ($existingCust) {
            $owner_id = (int)$existingCust['id'];
            $existingApprovalStatus = $conn->prepare(
                "UPDATE customers SET verification_status = 'Approved', updated_at = CURRENT_TIMESTAMP WHERE id = ?"
            );
            $existingApprovalStatus->bind_param('i', $owner_id);
            if (!$existingApprovalStatus->execute()) {
                $existingApprovalStatus->close();
                throw new Exception('Unable to approve the existing customer record.');
            }
            $existingApprovalStatus->close();
        } else {
            // Check username conflict with different mobile
            $chkDiff = $conn->prepare("SELECT id FROM customers WHERE platform_id = ? AND LOWER(TRIM(username)) = LOWER(?) AND TRIM(primary_mobile_no) != ? LIMIT 1");
            $chkDiff->bind_param("iss", $platformId, $username, $primaryMobile);
            $chkDiff->execute();
            if ($chkDiff->get_result()->num_rows > 0) {
                $chkDiff->close();
                throw new Exception("Username already exists with a different mobile number in Customer records.");
            }
            $chkDiff->close();

            // Insert Customer
            $platformStmt = $conn->prepare("SELECT id FROM platforms WHERE id = ? AND status = 'Active' LIMIT 1");
            $platformStmt->bind_param('i', $platformId);
            $platformStmt->execute();
            $validPlatform = $platformStmt->get_result()->fetch_assoc();
            $platformStmt->close();
            if (!$validPlatform) {
                throw new Exception('Select an active Platform by editing this courier request before approving the new customer.');
            }
            $secMobile = $validatedCustomer['secondary_mobile_no'] !== '' ? $validatedCustomer['secondary_mobile_no'] : null;
            $email = $validatedCustomer['email'] !== '' ? $validatedCustomer['email'] : null;
            $location = $validatedCustomer['location'];
            $pincode = $validatedCustomer['pincode'];

            $insCust = $conn->prepare("
                INSERT INTO customers (
                    platform_id, username, primary_mobile_no, secondary_mobile_no,
                    email, location, pincode, status, verification_status,
                    verification_submission_id
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, 'Active', 'Approved', NULLIF(?, 0))
            ");
            $insCust->bind_param(
                "issssssi",
                $platformId,
                $username,
                $primaryMobile,
                $secMobile,
                $email,
                $location,
                $pincode,
                $verificationSubmissionId
            );
            if (!$insCust->execute()) {
                throw new Exception("Failed to create customer: " . $insCust->error);
            }
            $owner_id = $insCust->insert_id;
            $insCust->close();

            writeCreatedFields($conn, $owner_id, 'Customer', [
                'platform_id' => $platformId,
                'username' => $username,
                'primary_mobile_no' => $primaryMobile,
                'status' => 'Active'
            ], $currentUser);
        }
        }

        // Insert Vehicle Details if present
        $step2 = $newCustomerData['step2'] ?? [];
        $vehicleNo = trim((string)($step2['vehicle_no'] ?? ''));
        $vTypeId = !empty($step2['vehicle_type_id']) ? (int)$step2['vehicle_type_id'] : null;
        $vDevModelId = !empty($step2['device_model_id']) ? (int)$step2['device_model_id'] : (int)($request['device_model_id'] ?? 0);
        $vImeiNo = trim((string)($step2['imei_no'] ?? ''));
        $vSim1 = trim((string)($step2['sim_no_1'] ?? ''));
        $vSim2 = trim((string)($step2['sim_no_2'] ?? ''));
        $vSim2 = $vSim2 !== '' ? $vSim2 : null;
        $vValidityId = !empty($step2['validity_id']) ? (int)$step2['validity_id'] : null;
        if ($vImeiNo === '' && (int)($request['device_id'] ?? 0) > 0) {
            $deviceLookup = $conn->prepare('SELECT imei_no FROM devices WHERE id = ? LIMIT 1');
            if ($deviceLookup) {
                $deviceId = (int) $request['device_id'];
                $deviceLookup->bind_param('i', $deviceId);
                if ($deviceLookup->execute()) {
                    $deviceRow = $deviceLookup->get_result()->fetch_assoc();
                    $vImeiNo = (string) ($deviceRow['imei_no'] ?? '');
                }
                $deviceLookup->close();
            }
        }
        if ($vSim1 === '' && (int)($request['sim_id'] ?? 0) > 0) {
            $simLookup = $conn->prepare('SELECT sim_no FROM sims WHERE id = ? LIMIT 1');
            if ($simLookup) {
                $simId = (int) $request['sim_id'];
                $simLookup->bind_param('i', $simId);
                if ($simLookup->execute()) {
                    $simRow = $simLookup->get_result()->fetch_assoc();
                    $vSim1 = (string) ($simRow['sim_no'] ?? '');
                }
                $simLookup->close();
            }
        }
        $vValidityMonths = 0;
        if ($vValidityId) {
            $validityStmt = $conn->prepare('SELECT months FROM sim_validities WHERE id = ? LIMIT 1');
            $validityStmt->bind_param('i', $vValidityId);
            $validityStmt->execute();
            $validityRow = $validityStmt->get_result()->fetch_assoc();
            $validityStmt->close();
            $vValidityMonths = (int) ($validityRow['months'] ?? 0);
        }

        if ($vehicleNo !== '' || $vImeiNo !== '') {
            if ($vSim1 === '') {
                throw new Exception('SIM No 1 is required for customer vehicle details.');
            }
            if (!preg_match('/^(?:\d{10}|\d{13})$/', $vSim1)) {
                throw new Exception('SIM No 1 must contain exactly 10 or 13 digits.');
            }
            if ($vSim2 !== null && !preg_match('/^(?:\d{10}|\d{13})$/', $vSim2)) {
                throw new Exception('SIM No 2 must contain exactly 10 or 13 digits.');
            }
            if ($vSim2 !== null && $vSim1 === $vSim2) {
                throw new Exception('SIM No 1 and SIM No 2 cannot be the same.');
            }
            $chkVehTable = $conn->query("SHOW TABLES LIKE 'customer_vehicle_details'");
            if ($chkVehTable && $chkVehTable->num_rows > 0) {
                $existingVehicleStmt = $conn->prepare("
                    SELECT id
                    FROM customer_vehicle_details
                    WHERE customer_id = ?
                      AND ((? <> '' AND vehicle_no = ?) OR (? <> '' AND imei_no = ?))
                    FOR UPDATE
                ");
                $existingVehicleStmt->bind_param("issss", $owner_id, $vehicleNo, $vehicleNo, $vImeiNo, $vImeiNo);
                $existingVehicleStmt->execute();
                $existingVehicles = $existingVehicleStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $existingVehicleStmt->close();
                if (count($existingVehicles) > 1) {
                    throw new Exception('The submitted vehicle or IMEI matches multiple customer vehicle records. Verify the customer data before approval.');
                }
                if ($existingVehicles) {
                    $customerVehicleId = (int)$existingVehicles[0]['id'];
                } else {
                    $insVeh = $conn->prepare("
                        INSERT INTO customer_vehicle_details (
                            customer_id, vehicle_no, vehicle_type_id, device_model_id, imei_no, sim_no_1, sim_no_2, validity_months
                        ) VALUES (?, ?, NULLIF(?, 0), NULLIF(?, 0), ?, NULLIF(?, ''), ?, NULLIF(?, 0))
                    ");
                    $insVeh->bind_param("isiisssi", $owner_id, $vehicleNo, $vTypeId, $vDevModelId, $vImeiNo, $vSim1, $vSim2, $vValidityMonths);
                    if (!$insVeh->execute()) {
                        throw new Exception('Failed to create customer vehicle details: ' . $insVeh->error);
                    }
                    $customerVehicleId = (int) $insVeh->insert_id;
                    $insVeh->close();
                }
            }
        }

        // Insert Installation Details if present
        $step3 = $newCustomerData['step3'] ?? [];
        $requestedInstPersonType = !empty($step3['installation_person_type']) ? trim($step3['installation_person_type']) : null;
        $instPersonId = !empty($step3['installation_person_id']) ? (int)$step3['installation_person_id'] : null;
        $instPersonType = null;
        if ($instPersonId) {
            if ($requestedInstPersonType === 'Technician') {
                $instPersonStmt = $conn->prepare('SELECT id FROM technicians WHERE id = ? LIMIT 1');
                $instPersonStmt->bind_param('i', $instPersonId);
                $instPersonStmt->execute();
                $validInstPerson = $instPersonStmt->get_result()->fetch_assoc();
                $instPersonStmt->close();
                $instPersonType = 'Technician';
            } elseif (in_array($requestedInstPersonType, ['Onsite Dealer', 'Offsite Dealer'], true)) {
                $expectedInstallationStatus = $requestedInstPersonType === 'Onsite Dealer' ? 'Onsite' : 'Offsite';
                $instPersonStmt = $conn->prepare('SELECT id FROM dealers WHERE id = ? AND LOWER(TRIM(installation_status)) = LOWER(?) LIMIT 1');
                $instPersonStmt->bind_param('is', $instPersonId, $expectedInstallationStatus);
                $instPersonStmt->execute();
                $validInstPerson = $instPersonStmt->get_result()->fetch_assoc();
                $instPersonStmt->close();
                $instPersonType = 'Dealer';
            } else {
                throw new Exception('Invalid installation person type for the selected person.');
            }

            if (!$validInstPerson) {
                throw new Exception('Selected installation person does not exist or does not match the selected type.');
            }
        } elseif ($requestedInstPersonType === 'Direct') {
            $instPersonType = 'Direct';
        } elseif ($requestedInstPersonType === 'Technician') {
            $instPersonType = 'Technician';
        } elseif (in_array($requestedInstPersonType, ['Onsite Dealer', 'Offsite Dealer'], true)) {
            $instPersonType = 'Dealer';
        }
        $instDate = !empty($step3['installation_date']) ? $step3['installation_date'] : null;
        $leadClosureId = !empty($step3['lead_closure_id']) ? (int)$step3['lead_closure_id'] : null;
        $leadClosureByUserId = !empty($step3['lead_closure_by_user_id'])
            ? (int) $step3['lead_closure_by_user_id']
            : null;
        if ($leadClosureId) {
            $leadClosureStmt = $conn->prepare("SELECT id FROM lead_closures WHERE id = ? AND (status IS NULL OR status = '' OR LOWER(status) = 'active') LIMIT 1");
            $leadClosureStmt->bind_param('i', $leadClosureId);
            $leadClosureStmt->execute();
            $validLeadClosure = $leadClosureStmt->get_result()->fetch_assoc();
            $leadClosureStmt->close();
            if (!$validLeadClosure) {
                throw new Exception('Selected lead closure is inactive or does not exist.');
            }
        }
        if ($leadClosureByUserId) {
            $closureUserStmt = $conn->prepare(
                "SELECT u.id
                 FROM users u
                 LEFT JOIN roles r ON r.id = u.role_id
                 WHERE u.id = ?
                   AND LOWER(COALESCE(u.status, 'active')) = 'active'
                   AND LOWER(COALESCE(r.status, 'active')) = 'active'
                   AND LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(r.role_name, ''), u.role, '')), ' ', ''), '_', ''), '-', '')) NOT IN ('dealer', 'technician')
                   AND NOT EXISTS (SELECT 1 FROM dealers d WHERE d.user_id = u.id)
                   AND NOT EXISTS (SELECT 1 FROM technicians t WHERE t.user_id = u.id)
                 LIMIT 1"
            );
            if (!$closureUserStmt) {
                throw new Exception('Failed to validate Lead Closure By user.');
            }
            $closureUserStmt->bind_param('i', $leadClosureByUserId);
            if (!$closureUserStmt->execute()) {
                $closureUserStmt->close();
                throw new Exception('Failed to validate Lead Closure By user.');
            }
            $validClosureUser = $closureUserStmt->get_result()->fetch_assoc();
            $closureUserStmt->close();
            if (!$validClosureUser) {
                throw new Exception('Selected Lead Closure By user is inactive or does not exist.');
            }
        }

        if ($customerVehicleId !== null && $instPersonType !== null &&
            ($instPersonId || $instDate || $leadClosureId || $leadClosureByUserId)) {
            $chkInstTable = $conn->query("SHOW TABLES LIKE 'customer_installations'");
            if ($chkInstTable && $chkInstTable->num_rows > 0) {
                $existingInstallationStmt = $conn->prepare("
                    SELECT id
                    FROM customer_installations
                    WHERE customer_id = ?
                      AND installation_person_type = ?
                      AND installation_person_id <=> NULLIF(?, 0)
                      AND installation_date <=> ?
                      AND lead_closure_id <=> NULLIF(?, 0)
                      AND lead_closure_by_user_id <=> NULLIF(?, 0)
                    LIMIT 1
                    FOR UPDATE
                ");
                $existingInstallationStmt->bind_param("isisii", $owner_id, $instPersonType, $instPersonId, $instDate, $leadClosureId, $leadClosureByUserId);
                $existingInstallationStmt->execute();
                $existingInstallation = $existingInstallationStmt->get_result()->fetch_assoc();
                $existingInstallationStmt->close();
                if (!$existingInstallation) {
                    $insInst = $conn->prepare("
                        INSERT INTO customer_installations (
                            customer_id, installation_person_type, installation_person_id, installation_date,
                            lead_closure_id, lead_closure_by_user_id
                        ) VALUES (?, ?, NULLIF(?, 0), ?, NULLIF(?, 0), NULLIF(?, 0))
                    ");
                    $insInst->bind_param("isisii", $owner_id, $instPersonType, $instPersonId, $instDate, $leadClosureId, $leadClosureByUserId);
                    if (!$insInst->execute()) {
                        throw new Exception('Failed to create customer installation details: ' . $insInst->error);
                    }
                    $insInst->close();
                }
            }
        }

        // Insert Payment Details if present
        $step4 = $newCustomerData['step4'] ?? [];
        $step5 = $newCustomerData['step5'] ?? [];
        $totalSaleAmount = isset($step4['totalSaleAmount'])
            ? (float)$step4['totalSaleAmount']
            : (float)($step5['totalAmount'] ?? 0);
        $pMode = !empty($step4['paymentMode'])
            ? trim($step4['paymentMode'])
            : (!empty($step5['paymentMode']) ? trim($step5['paymentMode']) : null);
        $txId = normalizeTransactionId(
            !empty($step4['transactionId'])
                ? $step4['transactionId']
                : ($step5['transactionId'] ?? '')
        );
        if ($pMode && !in_array($pMode, getPaymentModes(), true)) throw new Exception('Invalid payment mode.');
        if ($txId !== '' && !$pMode) throw new Exception('Payment Mode is required when Transaction ID is entered.');
        if ($pMode && $pMode !== 'Cash' && $txId === '') throw new Exception('Transaction ID is required for the selected Payment Mode.');
        $amountPaid = isset($step5['amountPaid']) && $step5['amountPaid'] !== ''
            ? (float)$step5['amountPaid']
            : 0.0;
        $deviceCharge = (float)($step5['deviceCharge'] ?? 0);
        $softwareCharge = (float)($step5['softwareCharge'] ?? 0);
        $technicianCharge = (float)($step5['technicianCharge'] ?? 0);
        $simCharge = (float)($step5['simCharge'] ?? 0);
        $courierCharge = (float)($step5['courierCharge'] ?? 0);
        if ($totalSaleAmount < 0 || $amountPaid < 0 ||
            $deviceCharge < 0 || $softwareCharge < 0 || $technicianCharge < 0 ||
            $simCharge < 0 || $courierCharge < 0) {
            throw new Exception('Payment amounts and charges cannot be negative.');
        }
        $totalCharges = round(
            $deviceCharge + $softwareCharge + $technicianCharge + $simCharge + $courierCharge,
            2
        );
        if ($totalCharges > 0 && ($totalSaleAmount <= 0 || abs($totalCharges - $totalSaleAmount) > 0.005)) {
            throw new Exception('Total charges must equal Total Sale Amount.');
        }
        foreach ([
            'Device Charge' => $deviceCharge,
            'Software Charge' => $softwareCharge,
            'Technician Charge' => $technicianCharge,
            'SIM Charge' => $simCharge,
            'Courier Charge' => $courierCharge
        ] as $chargeName => $chargeValue) {
            if ($chargeValue > $totalSaleAmount) {
                throw new Exception($chargeName . ' cannot exceed Total Sale Amount.');
            }
        }
        $totalAmount = $totalCharges > 0
            ? $totalCharges
            : ($totalSaleAmount > 0 ? $totalSaleAmount : 0.0);
        if ($amountPaid > $totalAmount) {
            throw new Exception('Amount Paid cannot exceed Total Amount.');
        }
        $amountPending = $totalAmount > 0 ? round(max(0.0, $totalAmount - $amountPaid), 2) : 0.0;
        $requestedPaymentStatus = trim((string)($step5['paymentStatus'] ?? ''));
        $pendingOnly = $totalCharges <= 0 && $totalSaleAmount > 0 &&
            $amountPaid <= 0 && !$pMode && $txId === '';
        $pStatus = $pendingOnly
            ? 'Pending'
            : ($totalAmount <= 0
                ? 'Pending'
                : ($amountPaid <= 0
                ? ($requestedPaymentStatus === 'Pending' ? 'Pending' : 'Not Paid')
                : ($amountPaid < $totalAmount ? 'Partially Paid' : 'Paid')));

        if ($totalSaleAmount > 0 || $totalAmount > 0 || $amountPaid > 0) {
            $chkPayTable = $conn->query("SHOW TABLES LIKE 'customer_payments'");
            if ($chkPayTable && $chkPayTable->num_rows > 0) {
                $paymentVehicleId = (int)($customerVehicleId ?? 0);
                $paymentTransactionId = $txId !== '' ? $txId : null;
                $paymentMode = $pMode ?? '';
                $paymentWhere = $paymentVehicleId > 0 ? 'vehicle_id = ?' : 'customer_id = ?';
                $paymentTargetId = $paymentVehicleId > 0 ? $paymentVehicleId : $owner_id;
                $existingPaymentStmt = $conn->prepare("
                    SELECT *
                    FROM customer_payments
                    WHERE {$paymentWhere}
                    ORDER BY created_at DESC, id DESC
                    LIMIT 1
                    FOR UPDATE
                ");
                $existingPaymentStmt->bind_param('i', $paymentTargetId);
                $existingPaymentStmt->execute();
                $existingPayment = $existingPaymentStmt->get_result()->fetch_assoc();
                $existingPaymentStmt->close();

                if ($existingPayment) {
                    $paymentId = (int) $existingPayment['id'];
                    $paymentChanges = [
                        'total_sale_amount' => $totalSaleAmount,
                        'transaction_id' => $paymentTransactionId,
                        'payment_mode' => $pMode
                    ];
                    if ($totalAmount > 0) {
                        $paymentChanges += [
                            'device_charge' => $deviceCharge,
                            'software_charge' => $softwareCharge,
                            'technician_charge' => $technicianCharge,
                            'sim_charge' => $simCharge,
                            'courier_charge' => $courierCharge,
                            'total_amount' => $totalAmount,
                            'amount_paid' => $amountPaid,
                            'amount_pending' => $amountPending,
                            'payment_status' => $pStatus
                        ];
                    }
                    writeChangedFields($conn, $paymentId, 'Customer Payment', $existingPayment, $paymentChanges, $currentUser);
                    if ($totalAmount > 0) {
                        $updatePaymentStmt = $conn->prepare("
                            UPDATE customer_payments
                            SET total_sale_amount = ?, transaction_id = NULLIF(?, ''),
                                payment_mode = NULLIF(?, ''), device_charge = ?,
                                software_charge = ?, technician_charge = ?, sim_charge = ?,
                                courier_charge = ?, total_amount = ?, amount_paid = ?,
                                amount_pending = ?, payment_status = ?,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE id = ?
                        ");
                        $updatePaymentStmt->bind_param(
                            'dssddddddddsi',
                            $totalSaleAmount,
                            $paymentTransactionId,
                            $paymentMode,
                            $deviceCharge,
                            $softwareCharge,
                            $technicianCharge,
                            $simCharge,
                            $courierCharge,
                            $totalAmount,
                            $amountPaid,
                            $amountPending,
                            $pStatus,
                            $paymentId
                        );
                    } else {
                        $updatePaymentStmt = $conn->prepare("
                            UPDATE customer_payments
                            SET total_sale_amount = ?, transaction_id = NULLIF(?, ''),
                                payment_mode = NULLIF(?, ''), updated_at = CURRENT_TIMESTAMP
                            WHERE id = ?
                        ");
                        $updatePaymentStmt->bind_param(
                            'dssi',
                            $totalSaleAmount,
                            $paymentTransactionId,
                            $paymentMode,
                            $paymentId
                        );
                    }
                    if (!$updatePaymentStmt->execute()) {
                        throw new Exception('Failed to update customer payment details: ' . $updatePaymentStmt->error);
                    }
                    $updatePaymentStmt->close();
                } else {
                    $insPay = $conn->prepare("
                        INSERT INTO customer_payments (
                            customer_id, vehicle_id, total_sale_amount, transaction_id, payment_mode,
                            device_charge, software_charge, technician_charge, sim_charge, courier_charge,
                            total_amount, amount_paid, amount_pending, payment_status
                        ) VALUES (?, NULLIF(?, 0), ?, ?, NULLIF(?, ''),
                            ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $insPay->bind_param(
                        "iidssdddddddds",
                        $owner_id,
                        $paymentVehicleId,
                        $totalSaleAmount,
                        $paymentTransactionId,
                        $paymentMode,
                        $deviceCharge,
                        $softwareCharge,
                        $technicianCharge,
                        $simCharge,
                        $courierCharge,
                        $totalAmount,
                        $amountPaid,
                        $amountPending,
                        $pStatus
                    );
                    if (!$insPay->execute()) {
                        throw new Exception('Failed to create customer payment details: ' . $insPay->error);
                    }
                    $paymentId = (int) $insPay->insert_id;
                    $insPay->close();
                }
                reserveTransactionId($conn, (string) ($paymentTransactionId ?? ''), 'customer_payments', (string) $paymentId);
            }
        }
    }

    if (in_array($owner_type, ['dealer', 'technician'], true) && !empty($request['new_customer_data'])) {
        $requestWorkflowData = json_decode($request['new_customer_data'], true) ?: [];
        $paymentWorkflow = $requestWorkflowData['payment_workflow'] ?? [];
        $paymentStep1 = $paymentWorkflow['step4'] ?? [];
        $paymentStep2 = $paymentWorkflow['step5'] ?? [];
        $saleAmount = (float)($paymentStep1['totalSaleAmount'] ?? 0);
        $deviceCharge = (float)($paymentStep2['deviceCharge'] ?? 0);
        $softwareCharge = (float)($paymentStep2['softwareCharge'] ?? 0);
        $technicianCharge = (float)($paymentStep2['technicianCharge'] ?? 0);
        $simCharge = (float)($paymentStep2['simCharge'] ?? 0);
        $courierCharge = (float)($paymentStep2['courierCharge'] ?? 0);
        $amountPaid = (float)($paymentStep2['amountPaid'] ?? 0);
        $paymentMode = trim((string)($paymentStep1['paymentMode'] ?? ''));
        $transactionId = normalizeTransactionId((string)($paymentStep1['transactionId'] ?? ''));
        $paymentEntries = is_array($paymentStep2['transaction_entries'] ?? null)
            ? $paymentStep2['transaction_entries']
            : [];
        $firstPaymentEntry = is_array($paymentEntries[0] ?? null) ? $paymentEntries[0] : [];
        if (!empty($firstPaymentEntry['payment_mode'])) {
            $paymentMode = trim((string) ($firstPaymentEntry['payment_mode'] ?? $paymentMode));
        }
        if (!empty($firstPaymentEntry['transaction_id'])) {
            $transactionId = normalizeTransactionId((string) $firstPaymentEntry['transaction_id']);
        }
        $chargesTotal = round(
            $deviceCharge + $softwareCharge + $technicianCharge + $simCharge + $courierCharge,
            2
        );
        $hasPaymentData = $saleAmount > 0 || $chargesTotal > 0 || $amountPaid > 0 || $paymentMode !== '' || $transactionId !== '';

        if ($hasPaymentData) {
            if ($saleAmount <= 0 || min($deviceCharge, $softwareCharge, $technicianCharge, $simCharge, $courierCharge, $amountPaid) < 0) {
                throw new Exception('Courier payment amounts are invalid.');
            }
            if ($chargesTotal > 0 && abs($chargesTotal - $saleAmount) > 0.005) {
                throw new Exception('Total charges must equal Total Sale Amount.');
            }
            if ($amountPaid > ($chargesTotal > 0 ? $chargesTotal : $saleAmount)) {
                throw new Exception('Amount Paid cannot exceed Total Amount.');
            }
            if ($paymentMode !== '' && !in_array($paymentMode, getPaymentModes(), true)) {
                throw new Exception('Invalid payment mode.');
            }
            if ($transactionId !== '' && $paymentMode === '') {
                throw new Exception('Payment Mode is required when Transaction ID is entered.');
            }
            if ($paymentMode !== '' && $paymentMode !== 'Cash' && $transactionId === '') {
                throw new Exception('Transaction ID is required for the selected Payment Mode.');
            }

            $allocationPayment = [
                'enabled' => true,
                'sale_amount' => $saleAmount,
                'device_charge' => $deviceCharge,
                'sim_charge' => $simCharge,
                'shared_charges' => $softwareCharge + $technicianCharge + $courierCharge,
                'charges_total' => $chargesTotal,
                'total_amount' => $chargesTotal > 0 ? $chargesTotal : $saleAmount,
                'amount_paid' => $amountPaid,
                'payment_mode' => $paymentMode !== '' ? $paymentMode : null,
                'transaction_id' => $transactionId !== '' ? $transactionId : null
            ];
        }
    }

    // 4. Change Approval Status to Approved in courier_requests
    $requestCustomerId = $owner_type === 'customer' ? $owner_id : 0;
    $updReq = $conn->prepare("UPDATE courier_requests SET customer_id = NULLIF(?, 0), approval_status = 'Approved', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
    $updReq->bind_param("ii", $requestCustomerId, $id);
    if (!$updReq->execute()) {
        throw new Exception("Failed to update approval status: " . $updReq->error);
    }
    $updReq->close();

    $groupDeviceCount = $device_id ? 1 : 0;
    $groupSimCount = $sim_id ? 1 : 0;
    if (!empty($request['request_code'])) {
        $groupCountStmt = $conn->prepare("
            SELECT COUNT(device_id) AS device_count, COUNT(sim_id) AS sim_count
            FROM courier_requests
            WHERE request_code = ?
        ");
        $groupCountStmt->bind_param('s', $request['request_code']);
        $groupCountStmt->execute();
        $groupCounts = $groupCountStmt->get_result()->fetch_assoc();
        $groupCountStmt->close();
        $groupDeviceCount = max(0, (int)($groupCounts['device_count'] ?? 0));
        $groupSimCount = max(0, (int)($groupCounts['sim_count'] ?? 0));
    }
    $groupAssetCount = max(1, $groupDeviceCount + $groupSimCount);
    $paymentByAssetType = [
        'device' => $allocationPayment,
        'sim' => $allocationPayment
    ];
    $assetCountsForAllocation = [
        'device' => ['device' => $groupDeviceCount, 'sim' => $groupSimCount],
        'sim' => ['device' => $groupDeviceCount, 'sim' => $groupSimCount]
    ];
    if ($verificationSubmissionId > 0 && $request['courier_to_person'] === 'Customer') {
        foreach (['device', 'sim'] as $assetType) {
            $vehicle = $assetPaymentData[$assetType];
            if (!is_array($vehicle)) {
                continue;
            }
            $part1 = is_array($vehicle['payment_part1'] ?? null) ? $vehicle['payment_part1'] : [];
            $part2 = is_array($vehicle['payment_part2'] ?? null) ? $vehicle['payment_part2'] : [];
            $saleAmount = (float)($part1['total_sale_amount'] ?? $part1['totalSaleAmount'] ?? 0);
            $deviceCharge = (float)($part2['device_charge'] ?? $part2['deviceCharge'] ?? 0);
            $softwareCharge = (float)($part2['software_charge'] ?? $part2['softwareCharge'] ?? 0);
            $technicianCharge = (float)($part2['technician_charge'] ?? $part2['technicianCharge'] ?? 0);
            $simCharge = (float)($part2['sim_charge'] ?? $part2['simCharge'] ?? 0);
            $courierCharge = (float)($part2['courier_charge'] ?? $part2['courierCharge'] ?? 0);
            $totalAmount = (float)($part2['total_amount'] ?? $part2['totalAmount'] ?? 0);
            $amountPaid = (float)($part2['amount_paid'] ?? $part2['amountPaid'] ?? 0);
            $firstEntry = is_array($part2['transaction_entries'][0] ?? null)
                ? $part2['transaction_entries'][0]
                : [];
            $transactionId = normalizeTransactionId((string)($firstEntry['transaction_id'] ?? ''));
            $paymentMode = trim((string)($firstEntry['payment_mode'] ?? ''));
            $paymentByAssetType[$assetType] = [
                'enabled' => $saleAmount > 0,
                'sale_amount' => $saleAmount,
                'device_charge' => $deviceCharge,
                'sim_charge' => $simCharge,
                'shared_charges' => $softwareCharge + $technicianCharge + $courierCharge,
                'charges_total' => $totalAmount,
                'total_amount' => $totalAmount,
                'amount_paid' => $amountPaid,
                'payment_mode' => $paymentMode !== '' ? $paymentMode : null,
                'transaction_id' => $transactionId !== '' ? $transactionId : null
            ];
            $vehicleIndex = $assetVehicleIndexes[$assetType];
            $assetCountsForAllocation[$assetType] = $assetCountsByVehicleIndex[$vehicleIndex] ?? [
                'device' => 0,
                'sim' => 0
            ];
        }
    }
    $getAllocationPayment = static function (
        string $assetType,
        ?array $paymentOverride = null,
        ?array $assetCountsOverride = null
    ) use (
        $allocationPayment,
        $groupDeviceCount,
        $groupSimCount
    ): array {
        $payment = $paymentOverride ?? $allocationPayment;
        $deviceCount = (int)($assetCountsOverride['device'] ?? $groupDeviceCount);
        $simCount = (int)($assetCountsOverride['sim'] ?? $groupSimCount);
        $assetCount = max(1, $deviceCount + $simCount);
        if (!$payment['enabled']) {
            return ['asset_amount' => 0.0, 'total_amount' => 0.0, 'amount_paid' => 0.0, 'pending_amount' => 0.0, 'payment_status' => 'Not Paid'];
        }

        $hasChargeBreakdown = $payment['charges_total'] > 0;
        if ($assetType === 'device') {
            $assetAmount = $deviceCount > 0
                ? $payment['device_charge'] / $deviceCount
                    + ($simCount === 0 ? $payment['sim_charge'] / $deviceCount : 0.0)
                : 0.0;
        } else {
            $assetAmount = $simCount > 0
                ? $payment['sim_charge'] / $simCount
                    + ($deviceCount === 0 ? $payment['device_charge'] / $simCount : 0.0)
                : 0.0;
        }
        $sharedAmount = $payment['shared_charges'] / $assetCount;
        $lineTotal = $hasChargeBreakdown
            ? $assetAmount + $sharedAmount
            : $payment['total_amount'] / $assetCount;
        $lineTotal = round($lineTotal, 2);
        $paidAmount = $payment['total_amount'] > 0
            ? round(min($lineTotal, $payment['amount_paid'] * $lineTotal / $payment['total_amount']), 2)
            : 0.0;
        $pendingAmount = max(0.0, $lineTotal - $paidAmount);
        $status = $lineTotal <= 0
            ? 'Not Paid'
            : ($paidAmount <= 0 ? 'Not Paid' : ($paidAmount < $lineTotal ? 'Partially Paid' : 'Paid'));

        return [
            'asset_amount' => round($assetAmount, 2),
            'total_amount' => $lineTotal,
            'amount_paid' => $paidAmount,
            'pending_amount' => round($pendingAmount, 2),
            'payment_status' => $status
        ];
    };

    $linkStockAllocationToVehicle = static function (string $assetType, int $stockAllocationId) use (
        $conn,
        $id,
        $assetVehicleIndexes,
        $assetVehicleIds,
        $verificationSubmissionId
    ): void {
        if ($verificationSubmissionId <= 0 || $stockAllocationId <= 0) {
            return;
        }
        $vehicleId = (int)($assetVehicleIds[$assetType] ?? 0);
        if ($vehicleId <= 0) {
            throw new Exception('Courier stock allocation is missing its permanent vehicle link.');
        }
        $stmt = $conn->prepare(
            'INSERT INTO courier_request_asset_assignments
                (request_id, asset_type, vehicle_index, customer_vehicle_id, stock_allocation_id)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                vehicle_index = VALUES(vehicle_index),
                customer_vehicle_id = VALUES(customer_vehicle_id),
                stock_allocation_id = VALUES(stock_allocation_id)'
        );
        if (!$stmt) {
            throw new Exception('Unable to prepare courier stock allocation vehicle link.');
        }
        $vehicleIndex = (int)($assetVehicleIndexes[$assetType] ?? 0);
        $stmt->bind_param('isiii', $id, $assetType, $vehicleIndex, $vehicleId, $stockAllocationId);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new Exception('Unable to link courier stock allocation to its vehicle.');
        }
        $stmt->close();
    };

    if ($editRevision) {
        $reuseOriginalDeviceAllocation = reconcileCourierRequestRevisionAllocation(
            $conn,
            $editRevision,
            'device_id',
            $device_id,
            $owner_type,
            $owner_id,
            $allocation_date,
            (string) $software,
            (string) $notes
        );
        $reuseOriginalSimAllocation = reconcileCourierRequestRevisionAllocation(
            $conn,
            $editRevision,
            'sim_id',
            $sim_id,
            $owner_type,
            $owner_id,
            $allocation_date,
            (string) $software,
            (string) $notes
        );
        if ($reuseOriginalDeviceAllocation) {
            $linkStockAllocationToVehicle(
                'device',
                (int)($editRevision['original_device_allocation_id'] ?? 0)
            );
        }
        if ($reuseOriginalSimAllocation) {
            $linkStockAllocationToVehicle(
                'sim',
                (int)($editRevision['original_sim_allocation_id'] ?? 0)
            );
        }
    }

    // 5. Allocate Device to Owner (Dealer, Technician, or Customer)
    if ($device_id && !$reuseOriginalDeviceAllocation) {
        $devicePayment = $getAllocationPayment(
            'device',
            $paymentByAssetType['device'],
            $assetCountsForAllocation['device']
        );
        $deviceAmount = $devicePayment['asset_amount'];
        $totalAllocationAmount = $devicePayment['total_amount'];
        $paidAmount = $devicePayment['amount_paid'];
        $pendingAmount = $devicePayment['pending_amount'];
        $allocationStatus = $devicePayment['payment_status'];
        $paymentMode = $paymentByAssetType['device']['payment_mode'];
        $transactionId = $paymentByAssetType['device']['transaction_id'];
        $allocDevStmt = $conn->prepare("
            INSERT INTO stock_allocations (
                owner_type, owner_id, device_id, allocation_type, allocation_date,
                device_amount, total_amount, amount_paid, pending_amount,
                payment_status, payment_mode, transaction_id, software, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $allocDevStmt->bind_param(
            "siissddddsssss",
            $owner_type,
            $owner_id,
            $device_id,
            $owner_type,
            $allocation_date,
            $deviceAmount,
            $totalAllocationAmount,
            $paidAmount,
            $pendingAmount,
            $allocationStatus,
            $paymentMode,
            $transactionId,
            $software,
            $notes
        );
        if (!$allocDevStmt->execute()) {
            throw new Exception("Failed to create device stock allocation: " . $allocDevStmt->error);
        }
        $linkStockAllocationToVehicle('device', (int)$conn->insert_id);
        $allocDevStmt->close();

        // Update device status to 'allocated'
        $updDevStatus = $conn->prepare("UPDATE devices SET status = 'allocated' WHERE id = ?");
        $updDevStatus->bind_param("i", $device_id);
        if (!$updDevStatus->execute()) {
            throw new Exception("Failed to update device status to allocated: " . $updDevStatus->error);
        }
        $updDevStatus->close();
    }

    // 6. Allocate SIM to Owner (Dealer, Technician, or Customer)
    if ($sim_id && !$reuseOriginalSimAllocation) {
        $sim_validity_id = (int)($simRow['sim_validity_id'] ?? 0);
        $simPayment = $getAllocationPayment(
            'sim',
            $paymentByAssetType['sim'],
            $assetCountsForAllocation['sim']
        );
        $simAmount = $simPayment['asset_amount'];
        $totalAllocationAmount = $simPayment['total_amount'];
        $paidAmount = $simPayment['amount_paid'];
        $pendingAmount = $simPayment['pending_amount'];
        $allocationStatus = $simPayment['payment_status'];
        $paymentMode = $paymentByAssetType['sim']['payment_mode'];
        $transactionId = $paymentByAssetType['sim']['transaction_id'];
        $allocSimStmt = $conn->prepare("
            INSERT INTO stock_allocations (
                owner_type, owner_id, sim_id, allocation_type, allocation_date, 
                sim_given_date, sim_validity_id, sim_status, sim_amount,
                total_amount, amount_paid, pending_amount, payment_status,
                payment_mode, transaction_id, software, notes
            ) VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, 0), 'Available', ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $allocSimStmt->bind_param(
            "siisssiddddsssss",
            $owner_type,
            $owner_id,
            $sim_id,
            $owner_type,
            $allocation_date,
            $allocation_date,
            $sim_validity_id,
            $simAmount,
            $totalAllocationAmount,
            $paidAmount,
            $pendingAmount,
            $allocationStatus,
            $paymentMode,
            $transactionId,
            $software,
            $notes
        );
        if (!$allocSimStmt->execute()) {
            throw new Exception("Failed to create SIM stock allocation: " . $allocSimStmt->error);
        }
        $linkStockAllocationToVehicle('sim', (int)$conn->insert_id);
        $allocSimStmt->close();

        // Update SIM status to 'allocated'
        $updSimStatus = $conn->prepare("UPDATE sims SET status = 'allocated' WHERE id = ?");
        $updSimStatus->bind_param("i", $sim_id);
        if (!$updSimStatus->execute()) {
            throw new Exception("Failed to update SIM status to allocated: " . $updSimStatus->error);
        }
        $updSimStatus->close();
    }

    if ($isRecipientVerificationApproval) {
        $approveVerification = $conn->prepare(
            "UPDATE courier_requests
             SET recipient_verification_status = 'Approved',
                 recipient_verified_by_user_id = ?, recipient_verified_at = CURRENT_TIMESTAMP,
                 recipient_verification_reason = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND recipient_verification_status = 'Pending'"
        );
        if (!$approveVerification) {
            throw new Exception('Unable to prepare recipient verification approval.');
        }
        $approveVerification->bind_param('ii', $reviewerUserId, $id);
        if (!$approveVerification->execute() || $approveVerification->affected_rows !== 1) {
            $approveVerification->close();
            throw new Exception('Unable to approve recipient verification.');
        }
        $approveVerification->close();
        writeAudit(
            $conn,
            $id,
            'Courier',
            'Recipient Verification Approved — Asset Allocated',
            'recipient_verification_status',
            'Pending',
            'Approved',
            $currentUser
        );
    }

    // 7. Generic History Audit
    $auditMsg = $isRecipientVerificationApproval
        ? 'Recipient Verification Approved — Asset Allocated'
        : ($verificationSubmissionId > 0
            ? 'Verification Approved — Courier Assets Allocated'
            : ($isNewCustomer ? 'Admin Approved (New Customer Created)' : 'Admin Approved'));
    writeAudit(
        $conn,
        $id,
        'Courier',
        $auditMsg,
        'approval_status',
        $verificationSubmissionId > 0 ? 'Approved' : 'Pending Approval',
        'Approved',
        $currentUser
    );

    if ($verificationSubmissionId > 0) {
        $finalizedRequestIds[] = $id;
        $finalizedRequestIds = array_values(array_unique(array_filter(
            array_map('intval', $finalizedRequestIds),
            static function (int $requestId): bool {
                return $requestId > 0;
            }
        )));
        $allCourierRequestsFinalized = count(array_diff($linkedRequestIds, $finalizedRequestIds)) === 0;
        $verifiedSubmissionData['courier_finalized_request_ids'] = $finalizedRequestIds;
        $updatedSubmissionJson = json_encode($verifiedSubmissionData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($updatedSubmissionJson === false) {
            throw new Exception('Unable to save courier asset approval progress.');
        }
        if ($allCourierRequestsFinalized && !$isReplacementVerification) {
            $verificationUpdate = $conn->prepare(
                "UPDATE customer_payment_verification_submissions
                 SET status = 'Approved', linked_customer_id = ?, linked_vehicle_id = NULLIF(?, 0),
                     linked_payment_id = NULLIF(?, 0), submission_data = ?, decided_at = CURRENT_TIMESTAMP,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'Applying' AND reviewer_user_id = ?"
            );
            if (!$verificationUpdate) {
                throw new Exception('Unable to prepare customer verification completion.');
            }
            $linkedVehicleId = (int) ($customerVehicleId ?? 0);
            $verificationUpdate->bind_param(
                'iiisii',
                $owner_id,
                $linkedVehicleId,
                $paymentId,
                $updatedSubmissionJson,
                $verificationSubmissionId,
                $reviewerUserId
            );
            if (!$verificationUpdate->execute() || $verificationUpdate->affected_rows !== 1) {
                $verificationUpdate->close();
                throw new Exception('Unable to finalize customer verification approval.');
            }
            $verificationUpdate->close();

            $customerApprovalStatus = $conn->prepare(
                "UPDATE customers
                 SET verification_status = 'Approved',
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            if (!$customerApprovalStatus) {
                throw new Exception('Unable to prepare customer approval status update.');
            }
            $customerApprovalStatus->bind_param('i', $owner_id);
            if (!$customerApprovalStatus->execute()) {
                $customerApprovalStatus->close();
                throw new Exception('Unable to mark the courier customer as approved.');
            }
            $customerApprovalStatus->close();

            insertCustomerPaymentVerificationHistory(
                $conn,
                $verificationSubmissionId,
                'Applying',
                'Approved',
                null,
                $reviewerUserId
            );
        } else {
            $verificationProgress = $conn->prepare(
                'UPDATE customer_payment_verification_submissions
                 SET linked_customer_id = ?, linked_vehicle_id = NULLIF(?, 0),
                     linked_payment_id = NULLIF(?, 0), submission_data = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = \'Applying\' AND reviewer_user_id = ?'
            );
            if (!$verificationProgress) {
                throw new Exception('Unable to prepare courier verification progress.');
            }
            $linkedVehicleId = (int) ($customerVehicleId ?? 0);
            $verificationProgress->bind_param(
                'iiisii',
                $owner_id,
                $linkedVehicleId,
                $paymentId,
                $updatedSubmissionJson,
                $verificationSubmissionId,
                $reviewerUserId
            );
            if (!$verificationProgress->execute()) {
                $verificationProgress->close();
                throw new Exception('Unable to save courier verification approval progress.');
            }
            $verificationProgress->close();
        }
    }

    if ($editRevision) {
        deleteCourierRequestEditRevision($conn, $id);
    }

    $conn->commit();
    $conn->close();

    sendResponse(
        true,
        $isRecipientVerificationApproval
            ? 'Recipient verification approved and asset allocated to ' . ucfirst($owner_type) . '.'
            : 'Courier request approved successfully and asset allocated to ' . ucfirst($owner_type) . '.'
    );

} catch (InvalidArgumentException $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 400);
} catch (Exception $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
