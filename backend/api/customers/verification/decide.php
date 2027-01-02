<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../utils/customer_payment_verification.php';
require_once '../../../utils/audit.php';
require_once '../../../utils/courier_request_revision.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
$reviewer = requireCustomerPaymentVerificationReviewer();
$reviewerId = (int) ($reviewer['user_id'] ?? 0);
$data = json_decode(file_get_contents('php://input'), true);
$submissionId = (int) ($data['submission_id'] ?? 0);
$action = strtolower(trim((string) ($data['action'] ?? '')));
$reason = trim((string) ($data['reason'] ?? ''));
$isAutoReject = $action === 'auto_reject';
$isForceReject = $action === 'reject_anyway';
if ($submissionId <= 0 || !in_array($action, ['approve', 'reject', 'auto_reject', 'reject_anyway'], true)) {
    sendResponse(false, 'A valid submission and decision are required.', [], [], 400);
}
requirePermission(in_array($action, ['approve', 'auto_reject'], true)
    ? 'customer_payment_verification.approve'
    : 'customer_payment_verification.reject');
if (in_array($action, ['reject', 'auto_reject', 'reject_anyway'], true) && $reason === '') {
    sendResponse(false, 'A rejection reason is required.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
try {
    $conn->begin_transaction();
    $stmt = $conn->prepare(
        'SELECT submitter_user_id, existing_customer_id, linked_customer_id, linked_vehicle_id,
                linked_payment_id, status, reviewer_user_id, rejection_reason, submission_data
         FROM customer_payment_verification_submissions
         WHERE id = ? FOR UPDATE'
    );
    $stmt->bind_param('i', $submissionId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        throw new RuntimeException('Verification submission not found.');
    }
    $oldStatus = (string) $row['status'];
    if ($isForceReject) {
        if (!in_array($oldStatus, ['Pending Verification', 'Applying'], true)) {
            throw new RuntimeException('Automatic rejection is available only for a pending or applying submission.');
        }
        $rejectedStatus = 'Rejected';
        $forceRejectStmt = $conn->prepare(
            'UPDATE customer_payment_verification_submissions
             SET status = ?, rejection_reason = ?, reviewer_user_id = ?,
                 decided_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if (!$forceRejectStmt) {
            throw new RuntimeException('Unable to prepare automatic verification rejection.');
        }
        $forceRejectStmt->bind_param('ssii', $rejectedStatus, $reason, $reviewerId, $submissionId);
        if (!$forceRejectStmt->execute()) {
            $forceRejectStmt->close();
            throw new RuntimeException('Unable to reject the failed verification approval.');
        }
        $forceRejectStmt->close();
        insertCustomerPaymentVerificationHistory(
            $conn,
            $submissionId,
            $oldStatus,
            $rejectedStatus,
            $reason,
            $reviewerId
        );
        $conn->commit();
        $conn->close();
        sendResponse(
            true,
            'Submission marked Rejected. Already-applied data may remain unchanged.',
            ['status' => $rejectedStatus]
        );
    }
    $submissionData = decodeCustomerPaymentSubmission((string) $row['submission_data']);
    $retryReplacement = is_array($submissionData['replacement'] ?? null)
        ? $submissionData['replacement']
        : [];
    $courierRequestIdsForRetry = array_values(array_unique(array_filter(
        array_map('intval', is_array($submissionData['courier_request_ids'] ?? null)
            ? $submissionData['courier_request_ids']
            : []),
        static function (int $requestId): bool {
            return $requestId > 0;
        }
    )));
    $isRetryableReplacementFailure = $oldStatus === 'Rejected'
        && strpos((string) ($row['rejection_reason'] ?? ''), 'Approval failed:') === 0
        && ($submissionData['source'] ?? '') === 'customer_vehicle_replacement'
        && filter_var($retryReplacement['via_courier'] ?? false, FILTER_VALIDATE_BOOLEAN)
        && count($courierRequestIdsForRetry) > 0;
    $isCourierSubmission = ($submissionData['source'] ?? '') === 'courier';
    $replacementUsesCourier = ($submissionData['source'] ?? '') === 'customer_vehicle_replacement'
        && filter_var($retryReplacement['via_courier'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if (($isCourierSubmission || $replacementUsesCourier)
        && !userHasPermission($reviewerId, 'courier.approve')) {
        throw new RuntimeException('Courier permission is required to decide this courier verification request.');
    }
    $isMarkerOnlyCustomerEdit = false;
    foreach (($submissionData['vehicles'] ?? []) as $submissionVehicle) {
        if (!is_array($submissionVehicle)) {
            continue;
        }
        $changedFields = is_array($submissionVehicle['changed']['fields'] ?? null)
            ? array_values(array_filter(array_map('strval', $submissionVehicle['changed']['fields'])))
            : [];
        if (!empty($submissionVehicle['changed']['vehicle'])
            && count($changedFields) > 0
            && count(array_diff($changedFields, ['is_relay', 'is_mines', 'is_ipl'])) === 0) {
            $isMarkerOnlyCustomerEdit = true;
            break;
        }
    }
    $courierRequestIds = [];
    if ($isCourierSubmission) {
        foreach (($submissionData['courier_request_ids'] ?? []) as $courierRequestId) {
            $courierRequestId = (int) $courierRequestId;
            if ($courierRequestId > 0) {
                $courierRequestIds[] = $courierRequestId;
            }
        }
        $courierRequestIds = array_values(array_unique($courierRequestIds));
        if (!$courierRequestIds) {
            throw new RuntimeException('Courier verification has no linked courier requests.');
        }
    }
    $reopenedApprovedVerification = !empty($submissionData['_reopened_approved_verification']);
    if ($oldStatus === 'Applying'
        && $reopenedApprovedVerification
        && $action !== 'approve'
        && !$isMarkerOnlyCustomerEdit) {
        throw new RuntimeException(
            'This customer update has started applying and cannot be safely rejected automatically. Resume approval to finish it.'
        );
    }
    if ($isAutoReject && $oldStatus !== 'Applying') {
        throw new RuntimeException('Only an Applying submission can be automatically rejected after an application failure.');
    }
    $submissionJson = null;
    $restoredVerificationRevision = null;
    $restoredCourierWorkflow = null;
    if ($action === 'approve') {
        if ($isRetryableReplacementFailure) {
            $retryStmt = $conn->prepare(
                "UPDATE customer_payment_verification_submissions
                 SET status = 'Applying', rejection_reason = NULL, reviewer_user_id = ?,
                     decided_at = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'Rejected'"
            );
            if (!$retryStmt) {
                throw new RuntimeException('Unable to prepare replacement approval retry.');
            }
            $retryStmt->bind_param('ii', $reviewerId, $submissionId);
            if (!$retryStmt->execute() || $retryStmt->affected_rows !== 1) {
                $retryStmt->close();
                throw new RuntimeException('Unable to restart the failed replacement approval.');
            }
            $retryStmt->close();
            insertCustomerPaymentVerificationHistory(
                $conn,
                $submissionId,
                'Rejected',
                'Applying',
                'Retrying replacement approval after a previous application failure.',
                $reviewerId
            );
            $conn->commit();
            $conn->close();
            sendResponse(true, 'Replacement approval retry started.', ['status' => 'Applying']);
        }
        if ($oldStatus === 'Approved') {
            $conn->commit();
            $conn->close();
            sendResponse(true, 'Submission is already approved.', ['status' => 'Approved']);
        }
        if ($oldStatus === 'Applying') {
            if ((int) ($row['reviewer_user_id'] ?? 0) !== $reviewerId) {
                $transfer = $conn->prepare(
                    "UPDATE customer_payment_verification_submissions
                     SET reviewer_user_id = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND status = 'Applying'"
                );
                if (!$transfer) {
                    throw new RuntimeException('Unable to assign approval to the Super Admin.');
                }
                $transfer->bind_param('ii', $reviewerId, $submissionId);
                if (!$transfer->execute()) {
                    $transfer->close();
                    throw new RuntimeException('Unable to assign approval to the Super Admin.');
                }
                $transfer->close();
                insertCustomerPaymentVerificationHistory(
                    $conn,
                    $submissionId,
                    'Applying',
                    'Applying',
                    'Approval resumed by Super Admin.',
                    $reviewerId
                );
            }
            $conn->commit();
            $conn->close();
            sendResponse(true, 'Approval can be resumed.', ['status' => 'Applying']);
        }
        if ($oldStatus !== 'Pending Verification' && $oldStatus !== 'Applying') {
            throw new RuntimeException('Only a pending submission can be approved.');
        }
        if ($oldStatus === 'Pending Verification'
            && (int) ($row['existing_customer_id'] ?? 0) > 0
            && !in_array(
                (string) ($submissionData['source'] ?? ''),
                ['customer_vehicle_addition', 'customer_vehicle_replacement'],
                true
            )) {
            $customerId = (int) $row['existing_customer_id'];
            $customerStmt = $conn->prepare(
                'SELECT id, platform_id, username, primary_mobile_no, secondary_mobile_no,
                        email, location, pincode, status, created_at, updated_at
                 FROM customers WHERE id = ? FOR UPDATE'
            );
            if (!$customerStmt) {
                throw new RuntimeException('Unable to capture existing customer details before approval.');
            }
            $customerStmt->bind_param('i', $customerId);
            if (!$customerStmt->execute()) {
                $error = $customerStmt->error;
                $customerStmt->close();
                throw new RuntimeException('Unable to capture existing customer details before approval: ' . $error);
            }
            $originalCustomer = $customerStmt->get_result()->fetch_assoc();
            $customerStmt->close();
            if (!$originalCustomer) {
                throw new RuntimeException('The existing customer record was not found before approval.');
            }
            $submissionData['_rejection_snapshot']['customer'] = $originalCustomer;
            $vehicleMarkerSnapshot = [];
            $vehicleDetailsSnapshot = [];
            $submissionVehicles = is_array($submissionData['vehicles'] ?? null)
                ? $submissionData['vehicles']
                : (!empty($submissionData['vehicle']) ? [$submissionData['vehicle']] : []);
            foreach ($submissionVehicles as $submissionVehicle) {
                if (!is_array($submissionVehicle)) {
                    continue;
                }
                $changedFields = is_array($submissionVehicle['changed']['fields'] ?? null)
                    ? array_values(array_filter(array_map('strval', $submissionVehicle['changed']['fields'])))
                    : [];
                $vehicleId = (int) ($submissionVehicle['vehicle_record_id'] ?? $submissionVehicle['id'] ?? 0);
                $changedVehicle = !empty($submissionVehicle['changed']['vehicle'])
                    || (!isset($submissionData['vehicles']) && !empty($submissionData['vehicle']));
                $markerOnly = $changedVehicle
                    && count($changedFields) > 0
                    && count(array_diff($changedFields, ['is_relay', 'is_mines', 'is_ipl'])) === 0;
                if (!$changedVehicle || $vehicleId <= 0) {
                    continue;
                }
                if (!$markerOnly) {
                    $vehicleDetailsStmt = $conn->prepare(
                        'SELECT * FROM customer_vehicle_details
                         WHERE id = ? AND customer_id = ? FOR UPDATE'
                    );
                    if (!$vehicleDetailsStmt) {
                        throw new RuntimeException('Unable to prepare the vehicle rollback snapshot.');
                    }
                    $vehicleDetailsStmt->bind_param('ii', $vehicleId, $customerId);
                    if (!$vehicleDetailsStmt->execute()) {
                        $vehicleDetailsStmt->close();
                        throw new RuntimeException('Unable to capture vehicle details before approval.');
                    }
                    $vehicleDetails = $vehicleDetailsStmt->get_result()->fetch_assoc();
                    $vehicleDetailsStmt->close();
                    if (!$vehicleDetails) {
                        throw new RuntimeException('The existing vehicle was not found before approval.');
                    }
                    $vehicleDetailsSnapshot[(string) $vehicleId] = $vehicleDetails;
                    continue;
                }
                $vehicleSnapshotStmt = $conn->prepare(
                    'SELECT id, is_relay, is_mines, is_ipl
                     FROM customer_vehicle_details
                     WHERE id = ? AND customer_id = ? FOR UPDATE'
                );
                if (!$vehicleSnapshotStmt) {
                    throw new RuntimeException('Unable to prepare vehicle marker rollback snapshot.');
                }
                $vehicleSnapshotStmt->bind_param('ii', $vehicleId, $customerId);
                if (!$vehicleSnapshotStmt->execute()) {
                    $vehicleSnapshotStmt->close();
                    throw new RuntimeException('Unable to capture vehicle marker values before approval.');
                }
                $vehicleMarker = $vehicleSnapshotStmt->get_result()->fetch_assoc();
                $vehicleSnapshotStmt->close();
                if ($vehicleMarker) {
                    $vehicleMarkerSnapshot[(string) $vehicleId] = [
                        'is_relay' => (int) ($vehicleMarker['is_relay'] ?? 0),
                        'is_mines' => (int) ($vehicleMarker['is_mines'] ?? 0),
                        'is_ipl' => (int) ($vehicleMarker['is_ipl'] ?? 0)
                    ];
                }
            }
            if ($vehicleMarkerSnapshot) {
                $submissionData['_rejection_snapshot']['vehicles'] = $vehicleMarkerSnapshot;
            }
            if ($vehicleDetailsSnapshot) {
                $submissionData['_rejection_snapshot']['vehicle_details'] = $vehicleDetailsSnapshot;
            }
            $submissionJson = json_encode($submissionData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($submissionJson === false) {
                throw new RuntimeException('Unable to save the existing customer rollback snapshot.');
            }
        }
        $newStatus = 'Applying';
        $storedReason = null;
        $message = 'Approval started. Complete the commit steps to finish approval.';
    } else {
        if ($oldStatus === 'Applying') {
            if ($isCourierSubmission) {
                $finalizedIds = array_map(
                    'intval',
                    is_array($submissionData['courier_finalized_request_ids'] ?? null)
                        ? $submissionData['courier_finalized_request_ids']
                        : []
                );
                if (array_intersect($courierRequestIds, $finalizedIds)) {
                    throw new RuntimeException('Courier assets have already been committed and this verification cannot be rejected safely. Resume approval instead.');
                }
            }
            if (!in_array(
                ($submissionData['source'] ?? ''),
                ['payment_installment', 'crm_installation', 'customer_vehicle_replacement'],
                true
            )) {
                rejectCustomerPaymentVerificationApplication(
                    $conn,
                    $submissionId,
                    (int) ($row['existing_customer_id'] ?? 0),
                    (int) ($row['linked_customer_id'] ?? 0),
                    (int) ($row['linked_vehicle_id'] ?? 0),
                    $submissionData
                );
            }
        } elseif ($oldStatus !== 'Pending Verification') {
            throw new RuntimeException('Only a pending or safely reversible approval can be rejected.');
        }
        if ($isCourierSubmission) {
            $idList = implode(',', array_map('intval', $courierRequestIds));
            $requestsStmt = $conn->prepare(
                "SELECT id, device_id, sim_id, approval_status
                 FROM courier_requests WHERE id IN ({$idList}) FOR UPDATE"
            );
            if (!$requestsStmt || !$requestsStmt->execute()) {
                throw new RuntimeException('Unable to lock the linked courier requests for rejection.');
            }
            $courierRows = $requestsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $requestsStmt->close();
            if (count($courierRows) !== count($courierRequestIds)) {
                throw new RuntimeException('A linked courier request could not be found.');
            }
            $restoredCourierEditIds = [];
            foreach ($courierRows as $courierRow) {
                if ($courierRow['approval_status'] === 'Pending Approval') {
                    $courierRequestId = (int) $courierRow['id'];
                    $editRevision = loadCourierRequestEditRevision($conn, $courierRequestId, true);
                    if ($editRevision) {
                        $revisionVerification = $editRevision['original_request']['_verification_revision'] ?? null;
                        if (
                            is_array($revisionVerification)
                            && (int) ($revisionVerification['submission_id'] ?? 0) === $submissionId
                        ) {
                            $restoredVerificationRevision = $revisionVerification;
                            $restoredCourierWorkflow = $editRevision['original_request']['new_customer_data'] ?? null;
                        }
                        restoreCourierRequestEditRevision(
                            $conn,
                            $courierRequestId,
                            $editRevision['original_request'],
                            $reviewer
                        );
                        deleteCourierRequestEditRevision($conn, $courierRequestId);
                        $restoredCourierEditIds[$courierRequestId] = true;
                        continue;
                    }
                }
                if ($courierRow['approval_status'] === 'Approved') {
                    continue;
                }
                if ($courierRow['approval_status'] === 'Pending Approval') {
                    $rejectRequest = $conn->prepare(
                        "UPDATE courier_requests SET approval_status = 'Rejected', updated_at = CURRENT_TIMESTAMP WHERE id = ?"
                    );
                    $courierRequestId = (int) $courierRow['id'];
                    $rejectRequest->bind_param('i', $courierRequestId);
                    if (!$rejectRequest->execute()) {
                        $rejectRequest->close();
                        throw new RuntimeException('Unable to reject a linked courier request.');
                    }
                    $rejectRequest->close();
                    writeAudit(
                        $conn,
                        $courierRequestId,
                        'Courier',
                        'Verification Rejected',
                        'approval_status',
                        'Pending Approval',
                        'Rejected',
                        $reviewer
                    );
                }
            }
            foreach ($courierRows as $courierRow) {
                $courierRequestId = (int) $courierRow['id'];
                if (
                    $courierRow['approval_status'] !== 'Pending Approval'
                    || isset($restoredCourierEditIds[$courierRequestId])
                ) {
                    continue;
                }
                foreach ([
                    ['devices', 'device_id', $courierRow['device_id'] ?? null],
                    ['sims', 'sim_id', $courierRow['sim_id'] ?? null]
                ] as [$table, $assetColumn, $assetId]) {
                    $assetId = (int) $assetId;
                    if ($assetId <= 0) {
                        continue;
                    }
                    $assetStmt = $conn->prepare(
                        "SELECT id FROM courier_requests
                         WHERE {$assetColumn} = ? AND approval_status = 'Pending Approval' LIMIT 1"
                    );
                    $assetStmt->bind_param('i', $assetId);
                    if (!$assetStmt->execute()) {
                        $assetStmt->close();
                        throw new RuntimeException('Unable to check remaining asset reservations.');
                    }
                    $hasOtherPendingRequest = $assetStmt->get_result()->num_rows > 0;
                    $assetStmt->close();
                    if (!$hasOtherPendingRequest) {
                        $releaseStmt = $conn->prepare(
                            "UPDATE {$table} SET status = 'available' WHERE id = ? AND status = 'reserved'"
                        );
                        $releaseStmt->bind_param('i', $assetId);
                        if (!$releaseStmt->execute()) {
                            $releaseStmt->close();
                            throw new RuntimeException('Unable to release a rejected courier asset reservation.');
                        }
                        $releaseStmt->close();
                    }
                }
            }
        }
        if (!empty($submissionData['legacy_customer_review'])
            && (int) ($row['linked_customer_id'] ?? 0) > 0) {
            $customerStatusStmt = $conn->prepare(
                "UPDATE customers SET verification_status = 'Rejected'
                 WHERE id = ? AND verification_submission_id = ?"
            );
            if (!$customerStatusStmt) {
                throw new RuntimeException('Unable to prepare the customer rejection status update.');
            }
            $linkedCustomerId = (int) $row['linked_customer_id'];
            $customerStatusStmt->bind_param('ii', $linkedCustomerId, $submissionId);
            if (!$customerStatusStmt->execute()) {
                $customerStatusStmt->close();
                throw new RuntimeException('Unable to update the customer rejection status.');
            }
            $customerStatusStmt->close();
        }
        if (($submissionData['source'] ?? '') === 'crm_installation') {
            $closureId = (int) ($submissionData['crm_closure_id'] ?? 0);
            $installationDeviceId = (int) ($submissionData['installation_device_id'] ?? 0);
            if ($closureId <= 0 || $installationDeviceId <= 0) {
                throw new RuntimeException('CRM installation verification is missing its device link.');
            }
            $rejectDevice = $conn->prepare(
                "UPDATE crm_closure_installation_devices
                 SET verification_status = 'Rejected', verification_rejection_reason = ?
                 WHERE id = ? AND closure_id = ? AND verification_submission_id = ?
                   AND installation_status = 'Completed'"
            );
            if (!$rejectDevice) {
                throw new RuntimeException('Unable to prepare CRM installation rejection update.');
            }
            $rejectDevice->bind_param('siii', $reason, $installationDeviceId, $closureId, $submissionId);
            if (!$rejectDevice->execute() || $rejectDevice->affected_rows !== 1) {
                $rejectDevice->close();
                throw new RuntimeException('The completed CRM installation device could not be returned for correction.');
            }
            $rejectDevice->close();

            $customerId = (int) ($row['linked_customer_id'] ?? $row['existing_customer_id'] ?? 0);
            if ($customerId > 0) {
                $customerStatusStmt = $conn->prepare(
                    "UPDATE customers SET verification_status = 'Rejected' WHERE id = ?"
                );
                if (!$customerStatusStmt) {
                    throw new RuntimeException('Unable to prepare CRM customer rejection status update.');
                }
                $customerStatusStmt->bind_param('i', $customerId);
                if (!$customerStatusStmt->execute()) {
                    $customerStatusStmt->close();
                    throw new RuntimeException('Unable to update CRM customer rejection status.');
                }
                $customerStatusStmt->close();
            }

            $closureStmt = $conn->prepare(
                "UPDATE crm_lead_closure_forms
                 SET submission_status = 'Installation In Progress', rejection_reason = ?
                 WHERE id = ?"
            );
            if (!$closureStmt) {
                throw new RuntimeException('Unable to prepare CRM installation return status update.');
            }
            $closureStmt->bind_param('si', $reason, $closureId);
            if (!$closureStmt->execute()) {
                $closureStmt->close();
                throw new RuntimeException('Unable to update CRM installation return status.');
            }
            $closureStmt->close();

            $creatorStmt = $conn->prepare(
                'SELECT COALESCE(NULLIF(l.assigned_user_id, 0), NULLIF(l.created_by_user_id, 0),
                                 cf.submitted_by_user_id) AS lead_owner_user_id,
                        l.lead_name
                 FROM crm_lead_closure_forms cf
                 INNER JOIN crm_leads l ON l.id = cf.lead_id
                 WHERE cf.id = ? LIMIT 1'
            );
            if (!$creatorStmt) {
                throw new RuntimeException('Unable to prepare CRM lead creator lookup.');
            }
            $creatorStmt->bind_param('i', $closureId);
            if (!$creatorStmt->execute()) {
                $creatorStmt->close();
                throw new RuntimeException('Unable to resolve the original CRM lead creator.');
            }
            $creator = $creatorStmt->get_result()->fetch_assoc();
            $creatorStmt->close();
            $leadOwnerUserId = (int) ($creator['lead_owner_user_id'] ?? 0);
            if ($leadOwnerUserId > 0) {
                $notification = $conn->prepare(
                    'INSERT INTO crm_notifications
                        (user_id, title, message, notification_type, related_entity_type, related_entity_id)
                     VALUES (?, ?, ?, \'warning\', \'lead_closure\', ?)'
                );
                if (!$notification) {
                    throw new RuntimeException('Unable to prepare CRM correction notification.');
                }
                $title = 'Installation verification rejected';
                $message = 'Installation for ' . (string) ($creator['lead_name'] ?? 'this lead')
                    . ' was rejected. Reason: ' . $reason
                    . ' Please review and correct the submission.';
                $notification->bind_param('issi', $leadOwnerUserId, $title, $message, $closureId);
                if (!$notification->execute()) {
                    $notification->close();
                    throw new RuntimeException('Unable to notify the original CRM lead creator.');
                }
                $notification->close();
            }
        }
        if ($restoredVerificationRevision !== null) {
            $restoredData = $restoredVerificationRevision['submission_data'] ?? null;
            $restoredStatus = (string) ($restoredVerificationRevision['status'] ?? '');
            if (!is_array($restoredData) || $restoredStatus !== 'Approved') {
                throw new RuntimeException('The previous approved verification snapshot is invalid.');
            }
            $submissionJson = json_encode($restoredData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($submissionJson === false) {
                throw new RuntimeException('Unable to restore the previous approved verification data.');
            }
            $restoreVerificationLinks = $conn->prepare(
                'UPDATE customer_payment_verification_submissions
                 SET existing_customer_id = NULLIF(?, 0),
                     linked_customer_id = NULLIF(?, 0),
                     linked_vehicle_id = NULLIF(?, 0),
                     linked_payment_id = NULLIF(?, 0),
                     decided_at = ?
                 WHERE id = ?'
            );
            if (!$restoreVerificationLinks) {
                throw new RuntimeException('Unable to prepare previous verification links restoration.');
            }
            $originalExistingCustomerId = (int) ($restoredVerificationRevision['existing_customer_id'] ?? 0);
            $originalLinkedCustomerId = (int) ($restoredVerificationRevision['linked_customer_id'] ?? 0);
            $originalLinkedVehicleId = (int) ($restoredVerificationRevision['linked_vehicle_id'] ?? 0);
            $originalLinkedPaymentId = (int) ($restoredVerificationRevision['linked_payment_id'] ?? 0);
            $originalDecidedAt = $restoredVerificationRevision['decided_at'] ?? null;
            $restoreVerificationLinks->bind_param(
                'iiiisi',
                $originalExistingCustomerId,
                $originalLinkedCustomerId,
                $originalLinkedVehicleId,
                $originalLinkedPaymentId,
                $originalDecidedAt,
                $submissionId
            );
            if (!$restoreVerificationLinks->execute()) {
                $restoreVerificationLinks->close();
                throw new RuntimeException('Unable to restore previous verification links.');
            }
            $restoreVerificationLinks->close();

            $originalCourierRequestIds = array_values(array_unique(array_filter(
                array_map('intval', is_array($restoredData['courier_request_ids'] ?? null)
                    ? $restoredData['courier_request_ids']
                    : []),
                static function (int $requestId): bool {
                    return $requestId > 0;
                }
            )));
            if (is_string($restoredCourierWorkflow) && $originalCourierRequestIds) {
                $originalCourierIdsSql = implode(',', $originalCourierRequestIds);
                $restoreWorkflow = $conn->prepare(
                    "UPDATE courier_requests SET new_customer_data = ?
                     WHERE id IN ({$originalCourierIdsSql}) AND approval_status = 'Approved'"
                );
                if (!$restoreWorkflow) {
                    throw new RuntimeException('Unable to prepare previous courier workflow restoration.');
                }
                $restoreWorkflow->bind_param('s', $restoredCourierWorkflow);
                if (!$restoreWorkflow->execute()) {
                    $restoreWorkflow->close();
                    throw new RuntimeException('Unable to restore the previous courier workflow data.');
                }
                $restoreWorkflow->close();
            }
            $newStatus = $restoredStatus;
            $storedReason = null;
            $message = 'The edit was rejected. The previously approved customer and courier data has been restored.';
        } else {
            $newStatus = 'Rejected';
            $storedReason = $reason;
            $message = 'Submission rejected.';
        }
    }
    $stmt = $conn->prepare(
        'UPDATE customer_payment_verification_submissions
         SET status = ?, rejection_reason = ?, reviewer_user_id = ?,
             decided_at = IF(? = \'Rejected\', CURRENT_TIMESTAMP, decided_at),
             submission_data = COALESCE(?, submission_data),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?'
    );
    $stmt->bind_param('ssissi', $newStatus, $storedReason, $reviewerId, $newStatus, $submissionJson, $submissionId);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to save verification decision.');
    }
    $stmt->close();
    if (($submissionData['source'] ?? '') === 'customer_vehicle_addition') {
        $clearProgressLinks = $conn->prepare(
            'UPDATE customer_payment_verification_submissions
             SET linked_customer_id = NULL,
                 linked_vehicle_id = NULL,
                 linked_payment_id = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if (!$clearProgressLinks) {
            throw new RuntimeException('Unable to prepare customer vehicle addition progress cleanup.');
        }
        $clearProgressLinks->bind_param('i', $submissionId);
        if (!$clearProgressLinks->execute()) {
            $clearProgressLinks->close();
            throw new RuntimeException('Unable to clear stale customer vehicle addition progress links.');
        }
        $clearProgressLinks->close();
    }
    if (($submissionData['source'] ?? '') === 'payment_installment') {
        $installmentStatus = $newStatus;
        $installmentStmt = $conn->prepare(
            'UPDATE customer_payment_installment_requests
             SET status = ?, rejection_reason = ?, reviewed_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
             WHERE verification_submission_id = ?'
        );
        if (!$installmentStmt) {
            throw new RuntimeException('Unable to prepare installment verification status update.');
        }
        $installmentStmt->bind_param('ssii', $installmentStatus, $storedReason, $reviewerId, $submissionId);
        if (!$installmentStmt->execute() || $installmentStmt->affected_rows !== 1) {
            $installmentStmt->close();
            throw new RuntimeException('Unable to update installment verification status.');
        }
        $installmentStmt->close();
    }
    insertCustomerPaymentVerificationHistory($conn, $submissionId, $oldStatus, $newStatus, $storedReason, $reviewerId);
    $conn->commit();
    $conn->close();
    sendResponse(true, $message, ['status' => $newStatus]);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
