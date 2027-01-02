<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/payment_modes.php';
require_once __DIR__ . '/../../utils/customer_payment_verification.php';
handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed', [], [], 405);
$payload = json_decode(file_get_contents('php://input'), true) ?: [];
$approvalRequestId = (int)($payload['approval_request_id'] ?? 0);
if ($approvalRequestId > 0) {
    $token = requireRenewalVerificationReviewer();
    requirePermission('renewal_verification.approve');
} else {
    $token = authenticate();
}
$userId = (int)($token['user_id'] ?? 0);
$action = trim((string)($payload['action_type'] ?? ''));
$renewalId = (int)($payload['renewal_id'] ?? 0);
$allowedActions = ['', 'Renew SIM', 'Deactivate SIM', 'Safe Custody', 'Reactivate SIM', 'Renewal Payment', 'Delete Renewal'];
if ($approvalRequestId === 0) {
    $permissions = in_array($action, ['Renew SIM', 'Reactivate SIM'], true)
        ? ['customer_renewals.renew', 'renewals.renew', 'renewals.edit', 'customer_renewals.edit']
        : ['customer_renewals.edit', 'renewals.edit'];
    requireAnyPermission($permissions);
    if ($renewalId <= 0) sendResponse(false, 'Renewal ID is required.', [], [], 400);
    if (!in_array($action, $allowedActions, true)) sendResponse(false, 'Invalid renewal action.', [], [], 400);
    $paymentMode = trim((string)($payload['payment_mode'] ?? ''));
    if ($paymentMode !== '' && !in_array($paymentMode, getPaymentModes(), true)) throw new Exception('Invalid payment mode.');
}
$conn = (new Database())->getConnection();
if (!$conn) sendResponse(false, 'Database connection failed.', [], [], 500);
try {
    ensureRenewalTables($conn);
    if ($approvalRequestId === 0) {
        requireRenewalAssignmentAccess($conn, $renewalId, $token);
        if (in_array($action, ['Renew SIM', 'Reactivate SIM'], true)) {
            $entries = $payload['payment_entries'] ?? [];
            $newSharedIds = [];
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if (!is_array($entry) || ($entry['transaction_type'] ?? '') !== 'shared_new') {
                        continue;
                    }
                    $transactionId = normalizeTransactionId($entry['transaction_id'] ?? '');
                    if ($transactionId === '') {
                        continue;
                    }
                    if (
                        isset($newSharedIds[$transactionId]) ||
                        renewalSharedTransactionDetails($conn, $transactionId) !== null
                    ) {
                        throw new InvalidArgumentException(
                            'This transaction ID already exists. Select Existing Transaction to allocate its remaining balance.'
                        );
                    }
                    $newSharedIds[$transactionId] = true;
                }
            }
        }
    }
    if ($approvalRequestId > 0) {
        $conn->begin_transaction();
        $renewalLookup = $conn->prepare(
            "SELECT renewal_id FROM renewal_action_verification_requests
             WHERE id = ? AND status = 'Pending Verification'"
        );
        if (!$renewalLookup) throw new RuntimeException('Unable to prepare renewal verification lock lookup.');
        $renewalLookup->bind_param('i', $approvalRequestId);
        if (!$renewalLookup->execute()) {
            $error = $renewalLookup->error;
            $renewalLookup->close();
            throw new RuntimeException('Unable to load renewal verification request: ' . $error);
        }
        $pendingRequest = $renewalLookup->get_result()->fetch_assoc();
        $renewalLookup->close();
        if (!$pendingRequest) throw new RuntimeException('Pending renewal action request was not found.');
        $pendingRenewalId = (int)$pendingRequest['renewal_id'];
        $renewalLock = $conn->prepare('SELECT id FROM customer_renewals WHERE id = ? FOR UPDATE');
        if (!$renewalLock) throw new RuntimeException('Unable to prepare renewal approval lock.');
        $renewalLock->bind_param('i', $pendingRenewalId);
        if (!$renewalLock->execute()) {
            $error = $renewalLock->error;
            $renewalLock->close();
            throw new RuntimeException('Unable to lock renewal for approval: ' . $error);
        }
        $renewalExists = $renewalLock->get_result()->num_rows === 1;
        $renewalLock->close();
        if (!$renewalExists) throw new RuntimeException('Renewal not found.');
        $requestStmt = $conn->prepare(
            "SELECT renewal_id, request_type, action_type, payload
             FROM renewal_action_verification_requests
             WHERE id = ? AND status = 'Pending Verification'
             FOR UPDATE"
        );
        if (!$requestStmt) throw new RuntimeException('Unable to prepare renewal verification approval lookup.');
        $requestStmt->bind_param('i', $approvalRequestId);
        if (!$requestStmt->execute()) {
            $error = $requestStmt->error;
            $requestStmt->close();
            throw new RuntimeException('Unable to load renewal verification request: ' . $error);
        }
        $request = $requestStmt->get_result()->fetch_assoc();
        $requestStmt->close();
        if (!$request || !in_array($request['request_type'], ['action', 'delete'], true)) {
            throw new RuntimeException('Pending renewal action request was not found.');
        }
        $storedPayload = json_decode((string)$request['payload'], true);
        if (!is_array($storedPayload)) throw new RuntimeException('Stored renewal action request is invalid.');
        $payload = $storedPayload;
        $action = (string)$request['action_type'];
        $renewalId = (int)$request['renewal_id'];
        if (!in_array($action, $allowedActions, true)) throw new RuntimeException('Stored renewal action is invalid.');
    } else {
        $requestType = $action === 'Delete Renewal' ? 'delete' : 'action';
        $requestId = submitRenewalVerificationRequest(
            $conn,
            $renewalId,
            $userId,
            $requestType,
            $action,
            $payload,
            $token
        );
        $conn->close();
        sendResponse(true, 'Renewal action submitted for Super Admin verification.', [
            'request_id' => $requestId,
            'status' => 'Pending Verification'
        ], [], 202);
    }

    $stmt = $conn->prepare('SELECT * FROM customer_renewals WHERE id = ? FOR UPDATE');
    $stmt->bind_param('i', $renewalId); $stmt->execute(); $current = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$current) throw new Exception('Renewal not found.');
    if ($action === 'Delete Renewal') {
        $deleteStmt = $conn->prepare('DELETE FROM customer_renewals WHERE id = ?');
        if (!$deleteStmt) throw new RuntimeException('Unable to prepare approved renewal deletion.');
        $deleteStmt->bind_param('i', $renewalId);
        if (!$deleteStmt->execute() || $deleteStmt->affected_rows !== 1) {
            $deleteStmt->close();
            throw new RuntimeException('Unable to delete renewal.');
        }
        $deleteStmt->close();
        writeDeleteSnapshot($conn, $renewalId, 'Renewal', $current, $token);
        approveRenewalVerificationRequest($conn, $approvalRequestId, $userId);
        $conn->commit();
        $conn->close();
        sendResponse(true, 'Renewal deletion approved and applied.', ['renewal_id' => $renewalId]);
    }
    $undoPreviousState = null;
    if (in_array($action, ['Renew SIM', 'Reactivate SIM'], true)) {
        if (renewalUndoSchemaReady($conn)) {
            $undoPreviousState = loadCustomerRenewalUndoState($conn, $renewalId, true);
        }
    }
    $lifecycleExpiredDays = $payload['expired_to_safe_days'] ?? $current['expired_to_safe_days'];
    $lifecycleDeactiveDays = $payload['safe_to_deactive_days'] ?? $current['safe_to_deactive_days'];
    if (filter_var($lifecycleExpiredDays, FILTER_VALIDATE_INT) === false || filter_var($lifecycleDeactiveDays, FILTER_VALIDATE_INT) === false || (int)$lifecycleExpiredDays < 0 || (int)$lifecycleDeactiveDays < 0) {
        throw new Exception('Lifecycle days must be non-negative whole numbers.');
    }
    $lifecycleExpiredDays = (int)$lifecycleExpiredDays;
    $lifecycleDeactiveDays = (int)$lifecycleDeactiveDays;
    $newStatus = $current['sim_status'];
    $newValidity = (int)$current['validity_months'];
    $newDate = $current['next_renewal_date'];
    $lastRenewedDate = $current['last_renewed_date'];
    $payment = [];
    $historyActionDate = null;
    $notes = trim((string)($payload['notes'] ?? '')) ?: null;

    if ($action === 'Deactivate SIM') {
        if (!in_array($current['sim_status'], ['Active', 'Renewed', 'Expired', 'Safe Custody'], true)) throw new Exception('Deactivate SIM is not available for this status.');
        if ($current['sim_status'] === 'Deactive') throw new Exception('SIM is already Deactive.');
        $newStatus = 'Deactive';
    } elseif ($action === 'Safe Custody') {
        if (!in_array($current['sim_status'], ['Active', 'Renewed', 'Expired'], true)) throw new Exception('Safe Custody is not available for this status.');
        if ($current['sim_status'] === 'Safe Custody') throw new Exception('SIM is already in Safe Custody.');
        $actionDate = trim((string)($payload['action_date'] ?? ''));
        $actionDateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $actionDate);
        $actionDateErrors = DateTimeImmutable::getLastErrors();
        if (!$actionDateValue
            || ($actionDateErrors !== false && ($actionDateErrors['warning_count'] > 0 || $actionDateErrors['error_count'] > 0))
            || $actionDateValue->format('Y-m-d') !== $actionDate) {
            throw new Exception('A valid Safe Custody Date is required.');
        }
        $newStatus = 'Safe Custody';
        $historyActionDate = $actionDate;
    } elseif ($action === 'Reactivate SIM') {
        if ($current['sim_status'] !== 'Deactive') throw new Exception('Reactivate SIM is only available for Deactive SIMs.');
        $reactivationDate = trim((string)($payload['reactivation_date'] ?? ''));
        $newValidity = (int)($payload['validity_months'] ?? 0);
        $reactivation = DateTime::createFromFormat('!Y-m-d', $reactivationDate);
        if (!$reactivation || $reactivation->format('Y-m-d') !== $reactivationDate || $newValidity <= 0) throw new Exception('Actual Reactivation Date and a selected validity are required.');
        if (empty($current['next_renewal_date']) || $current['next_renewal_date'] === '0000-00-00') {
            throw new Exception('The previously saved Expiry Date is missing. SIM reactivation cannot calculate the next renewal cycle.');
        }
        $validityCheck = $conn->prepare('SELECT months FROM sim_validities WHERE months = ? AND status = ? LIMIT 1');
        $activeStatus = 'active';
        $validityCheck->bind_param('is', $newValidity, $activeStatus);
        $validityCheck->execute();
        $validityExists = $validityCheck->get_result()->num_rows > 0;
        $validityCheck->close();
        if (!$validityExists) throw new Exception('Selected validity is not available.');
        $newDate = renewalAddCalendarMonths($current['next_renewal_date'], $newValidity);
        $lastRenewedDate = $reactivationDate;
        $historyActionDate = $reactivationDate;
        $newStatus = 'Renewed';
    } elseif ($action === 'Renew SIM') {
        if (!in_array($current['sim_status'], ['Active', 'Renewed', 'Expired', 'Safe Custody', 'Deactive'], true)) throw new Exception('Renew SIM is not available for this status.');
        $renewalDate = (string) ($current['next_renewal_date'] ?? '');
        $actionDate = trim((string)($payload['action_date'] ?? ''));
        $actionDateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $actionDate);
        $actionDateErrors = DateTimeImmutable::getLastErrors();
        if (!$actionDateValue
            || ($actionDateErrors !== false && ($actionDateErrors['warning_count'] > 0 || $actionDateErrors['error_count'] > 0))
            || $actionDateValue->format('Y-m-d') !== $actionDate) {
            throw new Exception('A valid Renewal Processed Date is required.');
        }
        $newValidity = (int)($payload['validity_months'] ?? 0);
        $date = DateTime::createFromFormat('!Y-m-d', $renewalDate);
        if (!$date || $date->format('Y-m-d') !== $renewalDate || $newValidity <= 0) throw new Exception('A saved Next Renewal Date and Validity are required.');
        $validityCheck = $conn->prepare('SELECT months FROM sim_validities WHERE months = ? AND status = ? LIMIT 1');
        $activeStatus = 'active';
        $validityCheck->bind_param('is', $newValidity, $activeStatus);
        $validityCheck->execute();
        $validityExists = $validityCheck->get_result()->num_rows > 0;
        $validityCheck->close();
        if (!$validityExists) throw new Exception('Selected validity is not available.');
        $newDate = renewalAddCalendarMonths($renewalDate, $newValidity);
        $lastRenewedDate = $actionDate;
        $historyActionDate = $actionDate;
        $newStatus = 'Renewed';
    }

    if (in_array($action, ['Renew SIM', 'Reactivate SIM'], true)) {
        $total = (float)($payload['payment_amount'] ?? 0);
        $paid = (float)($payload['amount_paid'] ?? 0);
        $paymentStatus = trim((string)($payload['payment_status'] ?? ''));
        $entriesInput = $payload['payment_entries'] ?? null;
        if ($total <= 0) throw new Exception(
            $action === 'Renew SIM'
                ? 'Renewal Total Amount is required.'
                : 'Reactivation Total Amount is required.'
        );
        if ($paid < 0) throw new Exception('Amount Paid cannot be negative.');
        if ($paid > $total) throw new Exception('Amount Paid cannot exceed Total Amount.');
        $pending = max(0, $total - $paid);
        $expectedStatus = $total <= 0 ? 'Not Paid' : ($pending <= 0 ? 'Paid' : ($paid > 0 ? 'Partially Paid' : 'Not Paid'));
        if ($paymentStatus !== '' && $paymentStatus !== $expectedStatus) throw new Exception('Payment Status does not match the amounts.');
        if ($entriesInput === null) {
            $legacyMode = trim((string)($payload['payment_mode'] ?? ''));
            $legacyId = normalizeTransactionId($payload['transaction_id'] ?? '');
            $entriesInput = $paid > 0 ? [[
                'transaction_type' => 'new',
                'transaction_id' => $legacyId,
                'amount' => $paid,
                'payment_mode' => $legacyMode,
                'payment_date' => trim((string)($payload['payment_date'] ?? ''))
            ]] : [];
        }
        if (!is_array($entriesInput)) {
            throw new InvalidArgumentException('Payment entries must be provided as a list.');
        }

        $paymentEntries = [];
        $entriesPaidCents = 0;
        $paidCents = renewalPaymentAmountToCents($paid, 'Amount Paid', true);
        foreach ($entriesInput as $index => $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('Each payment entry must be an object.');
            }
            $entryNumber = (int) $index + 1;
            $entryAmountCents = renewalPaymentAmountToCents(
                $entry['amount'] ?? null,
                'Payment entry ' . $entryNumber . ' amount'
            );
            $entryMode = trim((string)($entry['payment_mode'] ?? ''));
            if (!in_array($entryMode, getPaymentModes(), true)) {
                throw new InvalidArgumentException('Select a valid Payment Mode for payment entry ' . $entryNumber . '.');
            }
            $entryDate = trim((string)($entry['payment_date'] ?? ''));
            $entryDateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
            $entryDateErrors = DateTimeImmutable::getLastErrors();
            if (!$entryDateValue
                || ($entryDateErrors !== false && ($entryDateErrors['warning_count'] > 0 || $entryDateErrors['error_count'] > 0))
                || $entryDateValue->format('Y-m-d') !== $entryDate) {
                throw new InvalidArgumentException('A valid Payment Date is required for payment entry ' . $entryNumber . '.');
            }
            $entryTransactionId = normalizeTransactionId($entry['transaction_id'] ?? '');
            $entryType = trim((string)($entry['transaction_type'] ?? 'new'));
            if (!in_array($entryType, ['new', 'shared_new', 'shared_existing', 'none'], true)) {
                throw new InvalidArgumentException('Select a valid transaction type for payment entry ' . $entryNumber . '.');
            }
            if ($entryMode !== 'Cash' && $entryTransactionId === '') {
                throw new InvalidArgumentException('Transaction ID is required for payment entry ' . $entryNumber . '.');
            }
            if (in_array($entryType, ['shared_new', 'shared_existing'], true)
                && ($entryMode === 'Cash' || $entryTransactionId === '')) {
                throw new InvalidArgumentException('Shared transaction entries require a non-cash payment mode and a transaction ID.');
            }
            if ($entryType === 'none' && ($entryMode !== 'Cash' || $entryTransactionId !== '')) {
                throw new InvalidArgumentException('No Transaction ID can only be used for cash payments.');
            }
            if ($entryType === 'shared_new') {
                $originalCents = renewalPaymentAmountToCents(
                    $entry['original_transaction_amount'] ?? null,
                    'Original transaction amount'
                );
                if ($entryAmountCents > $originalCents) {
                    throw new InvalidArgumentException('The allocated amount cannot exceed the original transaction amount.');
                }
            }
            $entriesPaidCents += $entryAmountCents;
            $paymentEntries[] = [
                'transaction_type' => $entryType,
                'transaction_id' => $entryTransactionId,
                'amount' => $entryAmountCents / 100,
                'original_transaction_amount' => $entry['original_transaction_amount'] ?? null,
                'payment_mode' => $entryMode,
                'payment_date' => $entryDate
            ];
        }
        if ($entriesPaidCents !== $paidCents) {
            throw new InvalidArgumentException('Amount Paid must equal the total of the payment entries.');
        }
        if ($paidCents > 0 && count($paymentEntries) === 0) {
            throw new InvalidArgumentException('Add at least one payment entry when Amount Paid is greater than zero.');
        }
        $singleEntry = count($paymentEntries) === 1 ? $paymentEntries[0] : null;
        $payment = [
            'payment_amount' => $total,
            'amount_paid' => $paid,
            'amount_pending' => $pending,
            'payment_mode' => $singleEntry['payment_mode'] ?? null,
            'payment_date' => $singleEntry['payment_date'] ?? null,
            'transaction_id' => null,
            'entries' => $paymentEntries
        ];
    }

    $previousPayment = $payload['previous_pending_payment'] ?? [];
    if (!is_array($previousPayment)) throw new InvalidArgumentException('Invalid old renewal payment details.');
    $previousPaidRaw = $previousPayment['amount_paid'] ?? '';
    if ($previousPaidRaw !== '' && !is_numeric($previousPaidRaw)) {
        throw new InvalidArgumentException('Old renewal payment amount must be a valid number.');
    }
    $previousPaid = round((float)($previousPaidRaw ?: 0), 2);
    if ($previousPaid < 0) throw new InvalidArgumentException('Old renewal payment amount cannot be negative.');
    if ($action === 'Renewal Payment' && $previousPaid <= 0) {
        throw new InvalidArgumentException('Enter an old renewal payment greater than zero.');
    }
    $previousMode = trim((string)($previousPayment['payment_mode'] ?? ''));
    $previousDate = trim((string)($previousPayment['payment_date'] ?? ''));
    $previousTransactionId = normalizeTransactionId($previousPayment['transaction_id'] ?? '');
    if ($previousPaid > 0) {
        if (!in_array($action, ['Renew SIM', 'Renewal Payment'], true)) {
            throw new InvalidArgumentException('Old renewal payments can only be closed from the renewal payment section.');
        }
        if (!in_array($previousMode, getPaymentModes(), true)) {
            throw new InvalidArgumentException('Select a valid Payment Mode for the old renewal payment.');
        }
        $previousDateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $previousDate);
        $previousDateErrors = DateTimeImmutable::getLastErrors();
        if (!$previousDateValue
            || ($previousDateErrors !== false && ($previousDateErrors['warning_count'] > 0 || $previousDateErrors['error_count'] > 0))
            || $previousDateValue->format('Y-m-d') !== $previousDate) {
            throw new InvalidArgumentException('A valid Payment Date is required for the old renewal payment.');
        }
        if ($previousMode !== 'Cash' && $previousTransactionId === '') {
            throw new InvalidArgumentException('Transaction ID is required for the old renewal payment.');
        }
        if ($previousMode === 'Cash') {
            $previousTransactionId = '';
        }
    } else {
        $previousMode = '';
        $previousDate = '';
        $previousTransactionId = '';
    }

    /*
     * Handle installation_date change from the renewal edit modal.
     * If the user changed the installation_date, sync it to both
     * customer_renewals and customer_installations, and recalculate
     * next_renewal_date for un-renewed customers.
     */
    $newInstallationDate = $current['installation_date'];
    $installationDatePayload = trim((string)($payload['installation_date'] ?? ''));

    if ($installationDatePayload !== '' && $installationDatePayload !== $current['installation_date']) {
        $instDate = DateTime::createFromFormat('Y-m-d', $installationDatePayload);
        if (!$instDate || $instDate->format('Y-m-d') !== $installationDatePayload) {
            throw new Exception('Invalid Installation Date format.');
        }
        $newInstallationDate = $installationDatePayload;

        /* Update customer_installations table as well */
        if (!empty($current['vehicle_id'])) {
            $instUpdate = $conn->prepare(
                'UPDATE customer_installations
                 SET installation_date = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE vehicle_id = ? AND customer_id = ?'
            );
            if ($instUpdate) {
                $instUpdate->bind_param('sii', $newInstallationDate, $current['vehicle_id'], $current['customer_id']);
                $instUpdate->execute();
                $instUpdate->close();
            }
        }

        /*
         * Recalculate next_renewal_date if customer has never been renewed
         * AND no Renew/Reactivate action is being performed right now.
         */
        if (
            ($lastRenewedDate === null || $lastRenewedDate === '') &&
            !in_array($action, ['Renew SIM', 'Reactivate SIM', 'Safe Custody'], true)
        ) {
            $newDate = renewalAddCalendarMonths($newInstallationDate, $newValidity);
        }
    }

    if ($previousPaid > 0) {
        $pendingStmt = $conn->prepare(
            "SELECT id, amount_paid, amount_pending
             FROM renewal_history
             WHERE renewal_id = ?
               AND action_type IN ('Renew SIM', 'Reactivate SIM', 'Safe Custody')
               AND amount_pending > 0
             ORDER BY id ASC
             FOR UPDATE"
        );
        if (!$pendingStmt) throw new RuntimeException('Unable to prepare old renewal balance lookup: ' . $conn->error);
        $pendingStmt->bind_param('i', $renewalId);
        if (!$pendingStmt->execute()) {
            $error = $pendingStmt->error;
            $pendingStmt->close();
            throw new RuntimeException('Unable to load old renewal balances: ' . $error);
        }
        $pendingRows = $pendingStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $pendingStmt->close();
        $availablePending = array_sum(array_map(
            static fn($row) => (float)$row['amount_pending'],
            $pendingRows
        ));
        if ($availablePending <= 0 || $previousPaid > $availablePending) {
            throw new InvalidArgumentException(
                'Old renewal payment cannot exceed the current outstanding balance of ₹' . number_format($availablePending, 2) . '.'
            );
        }

        $remainingPaid = $previousPaid;
        $pendingAfterPayment = $availablePending;
        foreach ($pendingRows as $pendingRow) {
            if ($remainingPaid <= 0) break;
            $rowPending = round((float)$pendingRow['amount_pending'], 2);
            $applied = min($rowPending, $remainingPaid);
            $rowPaid = round((float)$pendingRow['amount_paid'] + $applied, 2);
            $rowPendingAfter = round($rowPending - $applied, 2);
            $pendingUpdate = $conn->prepare('UPDATE renewal_history SET amount_paid = ?, amount_pending = ? WHERE id = ?');
            if (!$pendingUpdate) throw new RuntimeException('Unable to prepare old renewal balance update: ' . $conn->error);
            $historyId = (int)$pendingRow['id'];
            $pendingUpdate->bind_param('ddi', $rowPaid, $rowPendingAfter, $historyId);
            if (!$pendingUpdate->execute()) {
                $error = $pendingUpdate->error;
                $pendingUpdate->close();
                throw new RuntimeException('Unable to update old renewal balance: ' . $error);
            }
            $pendingUpdate->close();
            $remainingPaid = round($remainingPaid - $applied, 2);
            $pendingAfterPayment = round($pendingAfterPayment - $applied, 2);
        }

        $oldPaymentLog = $conn->prepare(
            "INSERT INTO renewal_history
                (renewal_id, customer_id, action_type, action_date, old_status, new_status,
                 old_validity_months, new_validity_months, old_renewal_date, new_renewal_date,
                 payment_amount, amount_paid, amount_pending, payment_mode, payment_date, transaction_id, changed_by)
             VALUES (?, ?, 'Renewal Payment', ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, NULLIF(?, ''), ?)"
        );
        if (!$oldPaymentLog) throw new RuntimeException('Unable to prepare old renewal payment history: ' . $conn->error);
        $previousCustomerId = (int)$current['customer_id'];
        $previousOldValidity = (int)$current['validity_months'];
        $previousNewValidity = $previousOldValidity;
        $previousOldDate = (string)($current['next_renewal_date'] ?? '');
        $previousNewDate = $previousOldDate;
        $previousNewStatus = (string)$current['sim_status'];
        $previousUserId = $userId ?: null;
        $oldPaymentLog->bind_param(
            'iisssiissddsssi',
            $renewalId,
            $previousCustomerId,
            $previousDate,
            $previousNewStatus,
            $previousNewStatus,
            $previousOldValidity,
            $previousNewValidity,
            $previousOldDate,
            $previousNewDate,
            $previousPaid,
            $pendingAfterPayment,
            $previousMode,
            $previousDate,
            $previousTransactionId,
            $previousUserId
        );
        if (!$oldPaymentLog->execute()) {
            $error = $oldPaymentLog->error;
            $oldPaymentLog->close();
            throw new RuntimeException('Unable to save old renewal payment history: ' . $error);
        }
        $oldPaymentHistoryId = (string)$oldPaymentLog->insert_id;
        $oldPaymentLog->close();
        if ($previousTransactionId !== '') {
            reserveTransactionId($conn, $previousTransactionId, 'renewal_history', $oldPaymentHistoryId);
        }
    }

    if ($action === 'Renewal Payment') {
        if ($approvalRequestId > 0) {
            $clearAssignee = $conn->prepare(
                'UPDATE customer_renewals
                 SET assigned_user_id = NULL,
                     assigned_by_user_id = NULL,
                     assigned_at = NULL
                 WHERE id = ?'
            );
            if (!$clearAssignee) {
                throw new RuntimeException('Unable to prepare renewal payment assignee cleanup: ' . $conn->error);
            }
            $clearAssignee->bind_param('i', $renewalId);
            if (!$clearAssignee->execute()) {
                $error = $clearAssignee->error;
                $clearAssignee->close();
                throw new RuntimeException('Unable to remove renewal payment from employee access: ' . $error);
            }
            $clearAssignee->close();
        }
        writeAuditSnapshot(
            $conn,
            $renewalId,
            'Renewal',
            'Renewal Payment',
            ['amount_paid' => 0, 'amount_pending' => $availablePending],
            ['amount_paid' => $previousPaid, 'amount_pending' => $pendingAfterPayment],
            $token
        );
        approveRenewalVerificationRequest($conn, $approvalRequestId, $userId);
        $conn->commit();
        $conn->close();
        sendResponse(true, 'Old renewal payment recorded successfully.', [
            'amount_paid' => $previousPaid,
            'amount_pending' => $pendingAfterPayment
        ]);
    }

    $newSafeCustodyDate = $current['safe_custody_date'];
    if ($action === 'Safe Custody') {
        $newSafeCustodyDate = $historyActionDate;
    } elseif (in_array($action, ['Renew SIM', 'Reactivate SIM'], true)) {
        $newSafeCustodyDate = null;
    }

    $update = $conn->prepare('UPDATE customer_renewals SET sim_status = ?, validity_months = ?, next_renewal_date = ?, last_renewed_date = ?, installation_date = ?, expired_to_safe_days = ?, safe_to_deactive_days = ?, safe_custody_date = ? WHERE id = ?');
    if (!$update) throw new Exception('Failed to prepare renewal update.');
    $update->bind_param('sisssiisi', $newStatus, $newValidity, $newDate, $lastRenewedDate, $newInstallationDate, $lifecycleExpiredDays, $lifecycleDeactiveDays, $newSafeCustodyDate, $renewalId);
    if (!$update->execute()) {
        $error = $update->error;
        $update->close();
        throw new Exception('Failed to update renewal: ' . $error);
    }
    $update->close();
    if ($approvalRequestId > 0 && in_array($action, ['Renew SIM', 'Reactivate SIM', 'Deactivate SIM', 'Safe Custody', 'Renewal Payment'], true)) {
        $clearAssignee = $conn->prepare(
            'UPDATE customer_renewals
             SET assigned_user_id = NULL,
                 assigned_by_user_id = NULL,
                 assigned_at = NULL
             WHERE id = ?'
        );
        if (!$clearAssignee) {
            throw new RuntimeException('Unable to prepare renewal assignee cleanup: ' . $conn->error);
        }
        $clearAssignee->bind_param('i', $renewalId);
        if (!$clearAssignee->execute()) {
            $error = $clearAssignee->error;
            $clearAssignee->close();
            throw new RuntimeException('Unable to remove renewal from employee access: ' . $error);
        }
        $clearAssignee->close();
    }
    $newRenewalValues = [
        'sim_status' => $newStatus,
        'validity_months' => $newValidity,
        'next_renewal_date' => $newDate,
        'last_renewed_date' => $lastRenewedDate,
        'installation_date' => $newInstallationDate,
        'expired_to_safe_days' => $lifecycleExpiredDays,
        'safe_to_deactive_days' => $lifecycleDeactiveDays,
        'safe_custody_date' => $newSafeCustodyDate
    ];
    $auditOld = $current;
    $auditNew = $newRenewalValues;
    $vehicleDetailStmt = $conn->prepare(
        'SELECT vehicle_no, imei_no, sim_no_1, sim_no_2
         FROM customer_vehicle_details
         WHERE id = ? AND customer_id = ?
         LIMIT 1'
    );
    if ($vehicleDetailStmt) {
        $vehicleId = (int) $current['vehicle_id'];
        $customerId = (int) $current['customer_id'];
        $vehicleDetailStmt->bind_param('ii', $vehicleId, $customerId);
        if ($vehicleDetailStmt->execute()) {
            $vehicleDetails = $vehicleDetailStmt->get_result()->fetch_assoc();
            if ($vehicleDetails) {
                $auditOld = array_merge($auditOld, $vehicleDetails);
                $auditNew = array_merge($auditNew, $vehicleDetails);
            }
        }
        $vehicleDetailStmt->close();
    }
    writeAuditSnapshot(
        $conn,
        (int) $current['customer_id'],
        'Renewal',
        $action,
        auditSanitize($auditOld),
        auditSanitize($auditNew),
        $token
    );
    foreach ($newRenewalValues as $field => $newValue) {
        $oldValue = $current[$field] ?? null;
        if ((string) ($oldValue ?? '') !== (string) ($newValue ?? '')) {
            writeAudit(
                $conn,
                (int) $current['customer_id'],
                'Renewal',
                $action,
                $field,
                $oldValue,
                $newValue,
                $token
            );
        }
    }
    $undoResultState = $undoPreviousState !== null
        ? loadCustomerRenewalUndoState($conn, $renewalId, true)
        : null;
    if ($action !== '') {
        $historyId = renewalHistoryInsert($conn, $current, $action, $userId, $newStatus, $newValidity, $newDate, $payment, $notes, $historyActionDate, $undoPreviousState, $undoResultState);
        if (!$historyId) throw new Exception('Failed to save renewal history.');
        if (!empty($payment['entries'])) {
            saveRenewalPaymentEntries($conn, (int) $historyId, $payment['entries'], $userId, (int) $current['customer_id']);
        }
    }
    approveRenewalVerificationRequest($conn, $approvalRequestId, $userId);
    $conn->commit(); $conn->close();
    sendResponse(true, 'Renewal action completed successfully.', ['status' => $newStatus, 'next_renewal_date' => $newDate, 'last_renewed_date' => $lastRenewedDate, 'installation_date' => $newInstallationDate]);
} catch (Throwable $error) {
    $conn->rollback(); $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
?>