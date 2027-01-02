<?php

require_once __DIR__ . '/../middleware/auth.php';

const CUSTOMER_PAYMENT_VERIFICATION_PERMISSION = 'customer_payment_verification.review';
const RENEWAL_VERIFICATION_PERMISSION = 'renewal_verification.review';

function requireVerificationReviewerForPermission(
    string $permission,
    string $reviewLabel,
    ?array $allowedRoles = ['admin', 'super admin', 'super_admin']
): array
{
    ensurePermissionDefinitions([$permission]);
    $user = authenticate();
    $userId = (int) ($user['user_id'] ?? 0);
    if ($userId <= 0) {
        sendResponse(false, 'Invalid user session.', [], [], 401);
    }

    $conn = (new Database())->getConnection();
    if (!$conn) {
        sendResponse(false, 'Database connection failed.', [], [], 500);
    }
    $stmt = $conn->prepare(
        'SELECT COALESCE(r.role_name, u.role) AS role_name
         FROM users u
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE u.id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        $conn->close();
        sendResponse(false, 'Unable to verify reviewer role.', [], [], 500);
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $roleName = (string) ($stmt->get_result()->fetch_assoc()['role_name'] ?? '');
    $stmt->close();
    $conn->close();

    $role = strtolower(trim($roleName));
    if (($allowedRoles !== null && !in_array($role, $allowedRoles, true))
        || !userHasPermission($userId, $permission)) {
        sendResponse(false, 'You are not authorized to review ' . $reviewLabel . '.', [], [], 403);
    }

    return $user;
}

function requireCustomerPaymentVerificationReviewer(): array
{
    return requireVerificationReviewerForPermission(CUSTOMER_PAYMENT_VERIFICATION_PERMISSION, 'customer payments', null);
}

function requireRenewalVerificationReviewer(): array
{
    return requireVerificationReviewerForPermission(RENEWAL_VERIFICATION_PERMISSION, 'renewals', null);
}

function requireSuperAdminCustomerPaymentVerificationReviewer(): array
{
    $user = requireCustomerPaymentVerificationReviewer();
    $userId = (int) ($user['user_id'] ?? 0);
    if (!$userId || !isSuperAdminUser($userId)) {
        sendResponse(false, 'Only a Super Admin can approve or reject customer payment submissions.', [], [], 403);
    }

    return $user;
}

function requireSuperAdminRenewalVerificationReviewer(): array
{
    $user = requireRenewalVerificationReviewer();
    $userId = (int) ($user['user_id'] ?? 0);
    if (!$userId || !isSuperAdminUser($userId)) {
        sendResponse(false, 'Only a Super Admin can approve or reject renewal submissions.', [], [], 403);
    }

    return $user;
}

function insertCustomerPaymentVerificationHistory(
    mysqli $conn,
    int $submissionId,
    ?string $oldStatus,
    string $newStatus,
    ?string $reason,
    int $changedBy
): void {
    $stmt = $conn->prepare(
        'INSERT INTO customer_payment_verification_history
            (submission_id, old_status, new_status, reason, changed_by_user_id)
         VALUES (?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare verification history record.');
    }
    $stmt->bind_param('isssi', $submissionId, $oldStatus, $newStatus, $reason, $changedBy);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to record verification history.');
    }
    $stmt->close();
}

function decodeCustomerPaymentSubmission(string $json): array
{
    $data = json_decode($json, true);
    if (!is_array($data)) {
        throw new RuntimeException('Stored verification submission is invalid.');
    }
    return $data;
}

function customerVerificationCount(mysqli $conn, string $sql, string $types, array $values): int
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to verify dependent customer records: ' . $conn->error);
    }
    if ($types !== '') {
        $bindings = [$types];
        foreach ($values as $index => $value) {
            $bindings[] = &$values[$index];
        }
        call_user_func_array([$stmt, 'bind_param'], $bindings);
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to verify dependent customer records: ' . $error);
    }
    $count = (int) ($stmt->get_result()->fetch_assoc()['total'] ?? 0);
    $stmt->close();
    return $count;
}

function customerVerificationValuesMatch(array $left, array $right, array $columns): bool
{
    foreach ($columns as $column) {
        if (!array_key_exists($column, $left) || !array_key_exists($column, $right)) {
            return false;
        }
        $leftValue = $left[$column] ?? null;
        $rightValue = $right[$column] ?? null;
        if ($leftValue === null || $rightValue === null) {
            if ($leftValue !== $rightValue) {
                return false;
            }
        } elseif ((string) $leftValue !== (string) $rightValue) {
            return false;
        }
    }
    return true;
}

function ensureCustomerVerificationAssetRollbackSafe(
    mysqli $conn,
    string $assetColumn,
    int $previousAssetId,
    int $currentAssetId,
    ?string $previousAssetNumber,
    ?string $currentAssetNumber,
    int $vehicleId,
    string $changedAt
): void {
    if (!in_array($assetColumn, ['device_id', 'sim_id_1', 'sim_id_2'], true)) {
        throw new RuntimeException('The vehicle asset type cannot be safely restored.');
    }
    $assetTable = $assetColumn === 'device_id' ? 'devices' : 'sims';
    $assetNumberColumn = $assetColumn === 'device_id' ? 'imei_no' : 'sim_no';
    $transactionAssetColumn = $assetColumn === 'device_id' ? 'device_id' : 'sim_id';
    $resolveAssetId = static function (int $assetId, ?string $assetNumber) use (
        $conn,
        $assetTable,
        $assetNumberColumn
    ): int {
        if ($assetId > 0) {
            $stmt = $conn->prepare("SELECT id FROM {$assetTable} WHERE id = ? FOR UPDATE");
            if (!$stmt) {
                throw new RuntimeException('Unable to lock a device or SIM before rejection.');
            }
            $stmt->bind_param('i', $assetId);
        } elseif ($assetNumber !== null && trim($assetNumber) !== '') {
            $stmt = $conn->prepare(
                "SELECT id FROM {$assetTable} WHERE {$assetNumberColumn} = ? LIMIT 1 FOR UPDATE"
            );
            if (!$stmt) {
                throw new RuntimeException('Unable to resolve a device or SIM before rejection.');
            }
            $stmt->bind_param('s', $assetNumber);
        } else {
            return 0;
        }
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Unable to verify a device or SIM before rejection.');
        }
        $resolvedId = (int) ($stmt->get_result()->fetch_assoc()['id'] ?? 0);
        $stmt->close();
        if ($assetId > 0 && $resolvedId <= 0) {
            throw new RuntimeException('A device or SIM involved in this vehicle edit no longer exists.');
        }
        return $resolvedId;
    };
    $previousStockId = $resolveAssetId($previousAssetId, $previousAssetNumber);
    $currentStockId = $resolveAssetId($currentAssetId, $currentAssetNumber);
    $assetIdChanged = $previousStockId !== $currentStockId;

    if ($assetIdChanged) {
        foreach (array_unique(array_filter([$previousStockId, $currentStockId])) as $assetId) {
            $linkedVehicleId = customerVerificationCount(
                $conn,
                "SELECT COUNT(*) AS total FROM customer_vehicle_details WHERE {$assetColumn} = ? AND id <> ?",
                'ii',
                [$assetId, $vehicleId]
            );
            if ($linkedVehicleId > 0) {
                throw new RuntimeException('A device or SIM from this vehicle edit is now assigned elsewhere; rejection requires manual reconciliation.');
            }
        }
    }

    $assetNumbers = array_unique(array_filter([$previousAssetNumber, $currentAssetNumber], static function ($number): bool {
        return $number !== null && trim($number) !== '';
    }));
    foreach ($assetNumbers as $assetNumber) {
        if ($assetColumn === 'device_id') {
            $assignedElsewhere = customerVerificationCount(
                $conn,
                'SELECT COUNT(*) AS total FROM customer_vehicle_details
                 WHERE BINARY imei_no = BINARY ? AND id <> ?',
                'si',
                [$assetNumber, $vehicleId]
            );
            if ($assignedElsewhere > 0) {
                throw new RuntimeException('A device identifier from this vehicle edit is now assigned elsewhere; rejection requires manual reconciliation.');
            }
        } else {
            $assignedElsewhere = customerVerificationCount(
                $conn,
                'SELECT COUNT(*) AS total FROM customer_vehicle_details
                 WHERE (BINARY TRIM(sim_no_1) = BINARY ? OR BINARY TRIM(sim_no_2) = BINARY ?) AND id <> ?',
                'ssi',
                [$assetNumber, $assetNumber, $vehicleId]
            );
            if ($assignedElsewhere > 0) {
                throw new RuntimeException('A SIM number from this vehicle edit is now assigned elsewhere; rejection requires manual reconciliation.');
            }
        }
    }

    if (!$assetIdChanged) {
        return;
    }

    if ($previousStockId > 0 && $assetIdChanged) {
        $transactionStmt = $conn->prepare(
            "SELECT transaction_type, notes, created_at
             FROM stock_transactions
             WHERE {$transactionAssetColumn} = ?
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        if (!$transactionStmt) {
            throw new RuntimeException('Unable to verify the returned device or SIM before rejection.');
        }
        $transactionStmt->bind_param('i', $previousStockId);
        if (!$transactionStmt->execute()) {
            $error = $transactionStmt->error;
            $transactionStmt->close();
            throw new RuntimeException('Unable to verify the returned device or SIM before rejection: ' . $error);
        }
        $lastTransaction = $transactionStmt->get_result()->fetch_assoc();
        $transactionStmt->close();
        if (!$lastTransaction
            || (string) $lastTransaction['transaction_type'] !== 'RETURN'
            || (string) $lastTransaction['notes'] !== 'Returned to stock after customer vehicle assignment changed.'
            || (string) $lastTransaction['created_at'] !== $changedAt) {
            throw new RuntimeException('The previous device or SIM stock history has changed; rejection requires manual reconciliation.');
        }
    }

    if ($currentStockId > 0 && $assetIdChanged) {
        $laterTransactions = customerVerificationCount(
            $conn,
            "SELECT COUNT(*) AS total FROM stock_transactions
             WHERE {$transactionAssetColumn} = ? AND created_at >= ?",
            'is',
            [$currentStockId, $changedAt]
        );
        if ($laterTransactions > 0) {
            throw new RuntimeException('The replacement device or SIM has newer stock activity; rejection requires manual reconciliation.');
        }
    }
}

function restoreCustomerVerificationVehicleEdits(
    mysqli $conn,
    int $customerId,
    array $submissionData,
    array $vehicleIds
): void {
    $restoreColumns = [
        'vehicle_no',
        'is_relay',
        'is_mines',
        'is_ipl',
        'vehicle_username',
        'vehicle_platform_id',
        'vehicle_type_id',
        'device_id',
        'device_model_id',
        'imei_no',
        'sim_id_1',
        'sim_no_1',
        'sim_id_2',
        'sim_no_2',
        'validity_months'
    ];
    $snapshotColumns = array_merge(['id', 'customer_id'], $restoreColumns);
    $snapshots = $submissionData['_rejection_snapshot']['vehicle_details'] ?? [];
    $vehicles = is_array($submissionData['vehicles'] ?? null)
        ? $submissionData['vehicles']
        : (!empty($submissionData['vehicle']) ? [$submissionData['vehicle']] : []);
    $vehiclesById = [];
    foreach ($vehicles as $vehicle) {
        if (is_array($vehicle)) {
            $vehicleId = (int) ($vehicle['vehicle_record_id'] ?? $vehicle['id'] ?? 0);
            if ($vehicleId > 0) {
                $vehiclesById[$vehicleId] = $vehicle;
            }
        }
    }

    foreach (array_values(array_unique($vehicleIds)) as $vehicleId) {
        $vehicleSubmission = $vehiclesById[$vehicleId] ?? null;
        if (!is_array($vehicleSubmission)) {
            throw new RuntimeException('The edited vehicle is missing from the verification submission.');
        }
        $changed = is_array($vehicleSubmission['changed'] ?? null) ? $vehicleSubmission['changed'] : [];
        if (!empty($changed['installation']) || !empty($changed['paymentPart1']) || !empty($changed['paymentPart2'])) {
            throw new RuntimeException('This vehicle edit also changed installation or payment records that cannot be safely rolled back automatically.');
        }

        $currentStmt = $conn->prepare(
            'SELECT * FROM customer_vehicle_details WHERE id = ? AND customer_id = ? FOR UPDATE'
        );
        if (!$currentStmt) {
            throw new RuntimeException('Unable to lock the edited vehicle before rejection.');
        }
        $currentStmt->bind_param('ii', $vehicleId, $customerId);
        if (!$currentStmt->execute()) {
            $error = $currentStmt->error;
            $currentStmt->close();
            throw new RuntimeException('Unable to load the edited vehicle before rejection: ' . $error);
        }
        $current = $currentStmt->get_result()->fetch_assoc();
        $currentStmt->close();
        if (!$current) {
            throw new RuntimeException('The edited vehicle no longer belongs to this customer.');
        }

        $auditStmt = $conn->prepare(
            "SELECT old_value, new_value, changed_at
             FROM history
             WHERE customer_id = ? AND module = 'Customer Details' AND action = 'Edit'
               AND field_changed = 'record_snapshot'
             ORDER BY id DESC LIMIT 20 FOR UPDATE"
        );
        if (!$auditStmt) {
            throw new RuntimeException('Unable to locate the vehicle edit audit snapshot.');
        }
        $auditStmt->bind_param('i', $vehicleId);
        if (!$auditStmt->execute()) {
            $error = $auditStmt->error;
            $auditStmt->close();
            throw new RuntimeException('Unable to read the vehicle edit audit snapshot: ' . $error);
        }
        $auditResult = $auditStmt->get_result();
        $auditSnapshot = null;
        $capturedSnapshot = $snapshots[(string) $vehicleId] ?? null;
        $matchingTimestampSnapshots = 0;
        while ($audit = $auditResult->fetch_assoc()) {
            if ((string) ($audit['changed_at'] ?? '') !== (string) ($current['updated_at'] ?? '')) {
                continue;
            }
            $matchingTimestampSnapshots++;
            $oldAudit = json_decode((string) ($audit['old_value'] ?? ''), true);
            $newAudit = json_decode((string) ($audit['new_value'] ?? ''), true);
            if (!is_array($oldAudit) || !is_array($newAudit) || !$newAudit) {
                continue;
            }
            $matchesCurrent = true;
            foreach ($newAudit as $column => $value) {
                if (!array_key_exists($column, $current)) {
                    $matchesCurrent = false;
                    break;
                }
                if (($column === 'vehicle_platform_id' && (int) $value === 0)
                    || (in_array($column, ['vehicle_username', 'sim_no_2'], true) && $value === '')) {
                    $value = null;
                }
                if ($column === 'validity_months' && is_numeric($value)) {
                    $validityStmt = $conn->prepare('SELECT months FROM sim_validities WHERE id = ? LIMIT 1');
                    if (!$validityStmt) {
                        $auditStmt->close();
                        throw new RuntimeException('Unable to verify the submitted vehicle validity.');
                    }
                    $validityId = (int) $value;
                    $validityStmt->bind_param('i', $validityId);
                    if (!$validityStmt->execute()) {
                        $validityStmt->close();
                        $auditStmt->close();
                        throw new RuntimeException('Unable to verify the submitted vehicle validity.');
                    }
                    $actualMonths = $validityStmt->get_result()->fetch_assoc()['months'] ?? null;
                    $validityStmt->close();
                    $value = $actualMonths;
                }
                $currentValue = $current[$column] ?? null;
                if ($currentValue === null || $value === null) {
                    if ($currentValue !== $value) {
                        $matchesCurrent = false;
                        break;
                    }
                } elseif ((string) $currentValue !== (string) $value) {
                    $matchesCurrent = false;
                    break;
                }
            }
            if ($matchesCurrent) {
                $candidateSnapshot = [
                    'old' => $oldAudit,
                    'changed_at' => (string) $audit['changed_at']
                ];
                if (is_array($capturedSnapshot)) {
                    if (customerVerificationValuesMatch($capturedSnapshot, $oldAudit, $snapshotColumns)) {
                        $auditSnapshot = $candidateSnapshot;
                        break;
                    }
                } elseif ($auditSnapshot === null) {
                    $auditSnapshot = $candidateSnapshot;
                }
            }
        }
        $auditStmt->close();
        if (!$auditSnapshot
            || (!is_array($capturedSnapshot) && $matchingTimestampSnapshots !== 1)) {
            throw new RuntimeException('The edited vehicle has changed since this application; rejection requires manual reconciliation.');
        }

        $snapshot = is_array($capturedSnapshot) ? $capturedSnapshot : $auditSnapshot['old'];
        if (!is_array($snapshot)
            || (int) ($snapshot['id'] ?? 0) !== $vehicleId
            || (int) ($snapshot['customer_id'] ?? 0) !== $customerId
            || !customerVerificationValuesMatch($snapshot, $auditSnapshot['old'], $snapshotColumns)) {
            throw new RuntimeException('The vehicle rollback snapshot does not match the applied edit; rejection requires manual reconciliation.');
        }

        foreach (['device_id', 'sim_id_1', 'sim_id_2'] as $assetColumn) {
            ensureCustomerVerificationAssetRollbackSafe(
                $conn,
                $assetColumn,
                (int) ($snapshot[$assetColumn] ?? 0),
                (int) ($current[$assetColumn] ?? 0),
                $assetColumn === 'device_id'
                    ? (string) ($snapshot['imei_no'] ?? '')
                    : (string) ($snapshot[$assetColumn === 'sim_id_1' ? 'sim_no_1' : 'sim_no_2'] ?? ''),
                $assetColumn === 'device_id'
                    ? (string) ($current['imei_no'] ?? '')
                    : (string) ($current[$assetColumn === 'sim_id_1' ? 'sim_no_1' : 'sim_no_2'] ?? ''),
                $vehicleId,
                $auditSnapshot['changed_at']
            );
        }

        $setParts = array_map(static fn(string $column): string => $column . ' = ?', $restoreColumns);
        $updateSql = 'UPDATE customer_vehicle_details SET ' . implode(', ', $setParts)
            . ', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND customer_id = ?';
        $restoreStmt = $conn->prepare($updateSql);
        if (!$restoreStmt) {
            throw new RuntimeException('Unable to prepare the vehicle rollback.');
        }
        $values = [];
        foreach ($restoreColumns as $column) {
            $values[] = $snapshot[$column] ?? null;
        }
        $values[] = $vehicleId;
        $values[] = $customerId;
        $textColumns = ['vehicle_no', 'vehicle_username', 'imei_no', 'sim_no_1', 'sim_no_2'];
        $restoreTypes = '';
        foreach ($restoreColumns as $column) {
            $restoreTypes .= in_array($column, $textColumns, true) ? 's' : 'i';
        }
        $bindings = array_merge([$restoreTypes . 'ii'], $values);
        $references = [];
        foreach ($bindings as $index => $value) {
            $references[$index] = &$bindings[$index];
        }
        call_user_func_array([$restoreStmt, 'bind_param'], $references);
        if (!$restoreStmt->execute()) {
            $error = $restoreStmt->error;
            $restoreStmt->close();
            throw new RuntimeException('Unable to restore the edited vehicle: ' . $error);
        }
        $restoreStmt->close();
    }
}

function restoreCustomerVerificationSnapshot(mysqli $conn, int $customerId, array $submissionData): void
{
    if (empty($submissionData['customer_changed'])) {
        return;
    }
    $original = $submissionData['_rejection_snapshot']['customer'] ?? null;
    if (!is_array($original)) {
        throw new RuntimeException('Customer details cannot be safely restored because this applying submission has no rollback snapshot.');
    }
    $submitted = $submissionData['customer'] ?? $submissionData['step1'] ?? null;
    if (!is_array($submitted)) {
        throw new RuntimeException('Customer details cannot be safely restored because the submitted values are missing.');
    }

    $columns = [
        'platform_id' => (int) ($original['platform_id'] ?? 0),
        'username' => (string) ($original['username'] ?? ''),
        'primary_mobile_no' => (string) ($original['primary_mobile_no'] ?? ''),
        'secondary_mobile_no' => $original['secondary_mobile_no'] ?? null,
        'email' => $original['email'] ?? null,
        'location' => (string) ($original['location'] ?? ''),
        'pincode' => (string) ($original['pincode'] ?? ''),
        'status' => (string) ($original['status'] ?? 'Active'),
        'updated_at' => $original['updated_at'] ?? null
    ];
    $expected = [
        'platform_id' => (int) ($submitted['platform_id'] ?? 0),
        'username' => (string) ($submitted['username'] ?? ''),
        'primary_mobile_no' => (string) ($submitted['primary_mobile_no'] ?? ''),
        'secondary_mobile_no' => ($submitted['secondary_mobile_no'] ?? '') !== '' ? $submitted['secondary_mobile_no'] : null,
        'email' => ($submitted['email'] ?? '') !== '' ? $submitted['email'] : null,
        'location' => (string) ($submitted['location'] ?? ''),
        'pincode' => (string) ($submitted['pincode'] ?? ''),
        'status' => (string) ($submitted['status'] ?? 'Active')
    ];
    $originalProfile = $columns;
    unset($originalProfile['updated_at']);

    $stmt = $conn->prepare(
        'SELECT platform_id, username, primary_mobile_no, secondary_mobile_no,
                email, location, pincode, status, updated_at
         FROM customers WHERE id = ? FOR UPDATE'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to lock customer details before rejection.');
    }
    $stmt->bind_param('i', $customerId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load customer details before rejection: ' . $error);
    }
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$current) {
        throw new RuntimeException('The existing customer record is missing and cannot be restored.');
    }

    $matches = static function (array $left, array $right): bool {
        foreach ($right as $column => $value) {
            $leftValue = $left[$column] ?? null;
            if ($leftValue === null || $value === null) {
                if ($leftValue !== $value) {
                    return false;
                }
            } elseif ((string) $leftValue !== (string) $value) {
                return false;
            }
        }
        return true;
    };
    if ($matches($current, $originalProfile)
        && (string) ($current['updated_at'] ?? '') === (string) ($columns['updated_at'] ?? '')) {
        return;
    }
    if (!$matches($current, $expected) && !$matches($current, $originalProfile)) {
        throw new RuntimeException('Customer details changed after this submission started. Rejection was stopped to preserve unrelated edits.');
    }
    if ($matches($current, $originalProfile)) {
        $restoreTimestamp = $conn->prepare('UPDATE customers SET updated_at = ? WHERE id = ?');
        if (!$restoreTimestamp) {
            throw new RuntimeException('Unable to prepare customer timestamp restoration.');
        }
        $restoreTimestamp->bind_param('si', $columns['updated_at'], $customerId);
        if (!$restoreTimestamp->execute()) {
            $error = $restoreTimestamp->error;
            $restoreTimestamp->close();
            throw new RuntimeException('Unable to restore the existing customer update timestamp: ' . $error);
        }
        $restoreTimestamp->close();
        return;
    }

    $restore = $conn->prepare(
        'UPDATE customers
         SET platform_id = ?, username = ?, primary_mobile_no = ?,
             secondary_mobile_no = ?, email = ?, location = ?, pincode = ?,
             status = ?, updated_at = ?
         WHERE id = ?'
    );
    if (!$restore) {
        throw new RuntimeException('Unable to prepare customer detail restoration.');
    }
    $restore->bind_param(
        'issssssssi',
        $columns['platform_id'],
        $columns['username'],
        $columns['primary_mobile_no'],
        $columns['secondary_mobile_no'],
        $columns['email'],
        $columns['location'],
        $columns['pincode'],
        $columns['status'],
        $columns['updated_at'],
        $customerId
    );
    if (!$restore->execute()) {
        $error = $restore->error;
        $restore->close();
        throw new RuntimeException('Unable to restore existing customer details: ' . $error);
    }
    $restore->close();
}

function rejectCustomerPaymentVerificationApplication(
    mysqli $conn,
    int $submissionId,
    int $existingCustomerId,
    int $linkedCustomerId,
    int $linkedVehicleId,
    array $submissionData
): void {
    $customerId = $existingCustomerId > 0 ? $existingCustomerId : $linkedCustomerId;
    $taggedCustomerStmt = $conn->prepare(
        'SELECT id FROM customers WHERE verification_submission_id = ? FOR UPDATE'
    );
    if (!$taggedCustomerStmt) {
        throw new RuntimeException('Unable to check customer records created by this submission.');
    }
    $taggedCustomerStmt->bind_param('i', $submissionId);
    if (!$taggedCustomerStmt->execute()) {
        $error = $taggedCustomerStmt->error;
        $taggedCustomerStmt->close();
        throw new RuntimeException('Unable to check customer records created by this submission: ' . $error);
    }
    $taggedCustomer = $taggedCustomerStmt->get_result()->fetch_assoc();
    $taggedCustomerStmt->close();
    $newCustomerId = (int) ($taggedCustomer['id'] ?? 0);

    if ($newCustomerId > 0) {
        if ($customerId > 0 && $customerId !== $newCustomerId) {
            throw new RuntimeException('The customer created by this submission does not match its linked customer.');
        }
        $customerId = $newCustomerId;
    }
    if ($customerId <= 0) {
        $taggedVehicleCustomer = customerVerificationCount(
            $conn,
            'SELECT COUNT(DISTINCT customer_id) AS total FROM customer_vehicle_details WHERE verification_submission_id = ?',
            'i',
            [$submissionId]
        );
        if ($taggedVehicleCustomer > 1) {
            throw new RuntimeException('The submission vehicles belong to multiple customers; rejection requires manual reconciliation.');
        }
        $stmt = $conn->prepare(
            'SELECT customer_id FROM customer_vehicle_details
             WHERE verification_submission_id = ? LIMIT 1 FOR UPDATE'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to resolve the customer for this submission.');
        }
        $stmt->bind_param('i', $submissionId);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to resolve the customer for this submission: ' . $error);
        }
        $customerId = (int) ($stmt->get_result()->fetch_assoc()['customer_id'] ?? 0);
        $stmt->close();
    }

    if ($customerId > 0 && $existingCustomerId > 0 && $linkedCustomerId > 0 && $linkedCustomerId !== $existingCustomerId) {
        throw new RuntimeException('The linked customer does not match the existing customer in this submission.');
    }

    $existingVehicleEdits = [];
    $isCustomerVehicleAddition = ($submissionData['source'] ?? '') === 'customer_vehicle_addition';
    $vehicles = is_array($submissionData['vehicles'] ?? null)
        ? $submissionData['vehicles']
        : (!empty($submissionData['vehicle']) ? [$submissionData['vehicle']] : []);
    foreach ($vehicles as $vehicle) {
        if (!is_array($vehicle)) {
            continue;
        }
        $changedVehicle = !empty($vehicle['changed']['vehicle'])
            || (!isset($submissionData['vehicles']) && !empty($submissionData['vehicle']));
        $vehicleId = (int) ($vehicle['vehicle_record_id'] ?? $vehicle['id'] ?? 0);
        $changedFields = is_array($vehicle['changed']['fields'] ?? null)
            ? array_values(array_filter(array_map('strval', $vehicle['changed']['fields'])))
            : [];
        $isMarkerOnlyChange = $changedVehicle
            && count($changedFields) > 0
            && count(array_diff($changedFields, ['is_relay', 'is_mines', 'is_ipl'])) === 0;
        if ($changedVehicle && !$isMarkerOnlyChange && $vehicleId > 0) {
            $existingVehicleEdits[] = $vehicleId;
        }
    }

    $vehiclesStmt = $conn->prepare(
        'SELECT id, device_id, sim_id_1, sim_id_2
         FROM customer_vehicle_details
         WHERE verification_submission_id = ? AND customer_id = ?
         ORDER BY id FOR UPDATE'
    );
    if (!$vehiclesStmt) {
        throw new RuntimeException('Unable to lock vehicle records created by this submission.');
    }
    $vehiclesStmt->bind_param('ii', $submissionId, $customerId);
    if (!$vehiclesStmt->execute()) {
        $error = $vehiclesStmt->error;
        $vehiclesStmt->close();
        throw new RuntimeException('Unable to load vehicle records created by this submission: ' . $error);
    }
    $result = $vehiclesStmt->get_result();
    $vehiclesToRemove = [];
    while ($vehicle = $result->fetch_assoc()) {
        $vehiclesToRemove[] = $vehicle;
    }
    $vehiclesStmt->close();

    $ownedVehicleIds = array_map(static fn(array $vehicle): int => (int) $vehicle['id'], $vehiclesToRemove);
    $vehicleEditsToRestore = array_values(array_diff(array_unique($existingVehicleEdits), $ownedVehicleIds));
    $vehicleMarkerSnapshot = $submissionData['_rejection_snapshot']['vehicles'] ?? null;
    if (!is_array($vehicleMarkerSnapshot)) {
        $vehicleMarkerSnapshot = [];
    }
    if (empty($vehicleMarkerSnapshot)) {
        foreach ($vehicles as $submissionVehicle) {
            if (!is_array($submissionVehicle)) {
                continue;
            }
            $changedFields = is_array($submissionVehicle['changed']['fields'] ?? null)
                ? array_values(array_filter(array_map('strval', $submissionVehicle['changed']['fields'])))
                : [];
            $vehicleId = (int) ($submissionVehicle['vehicle_record_id'] ?? $submissionVehicle['id'] ?? 0);
            $markerOnly = !empty($submissionVehicle['changed']['vehicle'])
                && count($changedFields) > 0
                && count(array_diff($changedFields, ['is_relay', 'is_mines', 'is_ipl'])) === 0;
            if (!$markerOnly || $vehicleId <= 0) {
                continue;
            }
            $hasPreviousRelay = array_key_exists('previous_is_relay', $submissionVehicle);
            $hasPreviousMines = array_key_exists('previous_is_mines', $submissionVehicle);
            $hasPreviousIpl = array_key_exists('previous_is_ipl', $submissionVehicle);
            if (!$hasPreviousRelay && !$hasPreviousMines && !$hasPreviousIpl) {
                continue;
            }
            $fallbackMarkers = [];
            if ($hasPreviousRelay) {
                $fallbackMarkers['is_relay'] = (int) filter_var($submissionVehicle['previous_is_relay'], FILTER_VALIDATE_BOOLEAN);
            }
            if ($hasPreviousMines) {
                $fallbackMarkers['is_mines'] = (int) filter_var($submissionVehicle['previous_is_mines'], FILTER_VALIDATE_BOOLEAN);
            }
            if ($hasPreviousIpl) {
                $fallbackMarkers['is_ipl'] = (int) filter_var($submissionVehicle['previous_is_ipl'], FILTER_VALIDATE_BOOLEAN);
            }
            $vehicleMarkerSnapshot[(string) $vehicleId] = $fallbackMarkers;
        }
    }
    if (is_array($vehicleMarkerSnapshot)) {
        foreach ($vehicleMarkerSnapshot as $vehicleIdValue => $markerValues) {
            if (!is_array($markerValues)) {
                continue;
            }
            $vehicleId = (int) $vehicleIdValue;
            if ($vehicleId <= 0) {
                continue;
            }
            $restoreMarkerParts = [];
            $restoreMarkerTypes = '';
            $restoreMarkerValues = [];
            if (array_key_exists('is_relay', $markerValues)) {
                $restoreMarkerParts[] = 'is_relay = ?';
                $restoreMarkerTypes .= 'i';
                $restoreMarkerValues[] = (int) $markerValues['is_relay'];
            }
            if (array_key_exists('is_mines', $markerValues)) {
                $restoreMarkerParts[] = 'is_mines = ?';
                $restoreMarkerTypes .= 'i';
                $restoreMarkerValues[] = (int) $markerValues['is_mines'];
            }
            if (array_key_exists('is_ipl', $markerValues)) {
                $restoreMarkerParts[] = 'is_ipl = ?';
                $restoreMarkerTypes .= 'i';
                $restoreMarkerValues[] = (int) $markerValues['is_ipl'];
            }
            if (!$restoreMarkerParts) {
                continue;
            }
            $restoreMarkerTypes .= 'ii';
            $restoreMarkerValues[] = $vehicleId;
            $restoreMarkerValues[] = $customerId;
            $restoreSql = 'UPDATE customer_vehicle_details
                           SET ' . implode(', ', $restoreMarkerParts) . ',
                               updated_at = CURRENT_TIMESTAMP
                           WHERE id = ? AND customer_id = ?';
            $restoreMarkers = $conn->prepare($restoreSql);
            if (!$restoreMarkers) {
                throw new RuntimeException('Unable to prepare vehicle marker rollback.');
            }
            $bindings = array_merge([$restoreMarkerTypes], $restoreMarkerValues);
            $references = [];
            foreach ($bindings as $index => $value) {
                $references[$index] = &$bindings[$index];
            }
            call_user_func_array([$restoreMarkers, 'bind_param'], $references);
            if (!$restoreMarkers->execute()) {
                $restoreMarkers->close();
                throw new RuntimeException('Unable to restore vehicle marker values.');
            }
            $restoreMarkers->close();
        }
    }
    if ($vehicleEditsToRestore) {
        restoreCustomerVerificationVehicleEdits(
            $conn,
            $customerId,
            $submissionData,
            $vehicleEditsToRestore
        );
    }
    if (!$isCustomerVehicleAddition
        && $linkedVehicleId > 0
        && !in_array($linkedVehicleId, $ownedVehicleIds, true)) {
        $linkedStmt = $conn->prepare(
            'SELECT id FROM customer_vehicle_details WHERE id = ? AND customer_id = ? FOR UPDATE'
        );
        if (!$linkedStmt) {
            throw new RuntimeException('Unable to verify the linked vehicle before rejection.');
        }
        $linkedStmt->bind_param('ii', $linkedVehicleId, $customerId);
        if (!$linkedStmt->execute()) {
            $error = $linkedStmt->error;
            $linkedStmt->close();
            throw new RuntimeException('Unable to verify the linked vehicle before rejection: ' . $error);
        }
        $linkedVehicleExists = $linkedStmt->get_result()->num_rows > 0;
        $linkedStmt->close();
        if (!$linkedVehicleExists) {
            throw new RuntimeException('The linked vehicle belongs to a different customer or no longer exists.');
        }
    }

    foreach ($vehiclesToRemove as $vehicle) {
        $vehicleId = (int) $vehicle['id'];
        if (customerVerificationCount(
            $conn,
            'SELECT COUNT(*) AS total FROM crm_lead_closure_forms WHERE customer_vehicle_id = ?',
            'i',
            [$vehicleId]
        ) > 0 || customerVerificationCount(
            $conn,
            'SELECT COUNT(*) AS total FROM support_tickets WHERE vehicle_id = ?',
            'i',
            [$vehicleId]
        ) > 0) {
            throw new RuntimeException('A pending vehicle has operational records that are not safe to remove. Rejection was rolled back.');
        }

        $installationStmt = $conn->prepare(
            'SELECT id FROM customer_installations WHERE customer_id = ? AND vehicle_id = ? FOR UPDATE'
        );
        if (!$installationStmt) {
            throw new RuntimeException('Unable to verify pending vehicle installations.');
        }
        $installationStmt->bind_param('ii', $customerId, $vehicleId);
        if (!$installationStmt->execute()) {
            $error = $installationStmt->error;
            $installationStmt->close();
            throw new RuntimeException('Unable to verify pending vehicle installations: ' . $error);
        }
        $installationResult = $installationStmt->get_result();
        $installationIds = [];
        while ($installation = $installationResult->fetch_assoc()) {
            $installationIds[] = (int) $installation['id'];
        }
        $installationStmt->close();
        foreach ($installationIds as $installationId) {
            if (customerVerificationCount(
                $conn,
                'SELECT COUNT(*) AS total FROM crm_lead_closure_forms WHERE customer_installation_id = ?',
                'i',
                [$installationId]
            ) > 0 || customerVerificationCount(
                $conn,
                'SELECT COUNT(*) AS total FROM customer_cash_collections WHERE installation_id = ?',
                'i',
                [$installationId]
            ) > 0) {
                throw new RuntimeException('A pending installation is referenced by operational records. Rejection was rolled back.');
            }
        }

        $renewalStmt = $conn->prepare(
            'SELECT id FROM customer_renewals WHERE customer_id = ? AND vehicle_id = ? FOR UPDATE'
        );
        if (!$renewalStmt) {
            throw new RuntimeException('Unable to verify pending vehicle renewal records.');
        }
        $renewalStmt->bind_param('ii', $customerId, $vehicleId);
        if (!$renewalStmt->execute()) {
            $error = $renewalStmt->error;
            $renewalStmt->close();
            throw new RuntimeException('Unable to verify pending vehicle renewal records: ' . $error);
        }
        $renewalResult = $renewalStmt->get_result();
        $renewalIds = [];
        while ($renewal = $renewalResult->fetch_assoc()) {
            $renewalIds[] = (int) $renewal['id'];
        }
        $renewalStmt->close();
        foreach ($renewalIds as $renewalId) {
            if (customerVerificationCount(
                $conn,
                'SELECT COUNT(*) AS total FROM renewal_history WHERE renewal_id = ?',
                'i',
                [$renewalId]
            ) > 0) {
                throw new RuntimeException('A pending vehicle renewal has history and cannot be safely removed.');
            }
            $deleteRenewal = $conn->prepare('DELETE FROM customer_renewals WHERE id = ? AND customer_id = ? AND vehicle_id = ?');
            if (!$deleteRenewal) {
                throw new RuntimeException('Unable to prepare pending renewal cleanup.');
            }
            $deleteRenewal->bind_param('iii', $renewalId, $customerId, $vehicleId);
            if (!$deleteRenewal->execute()) {
                $error = $deleteRenewal->error;
                $deleteRenewal->close();
                throw new RuntimeException('Unable to remove pending renewal records: ' . $error);
            }
            $deleteRenewal->close();
        }

        $paymentStmt = $conn->prepare(
            'SELECT id FROM customer_payments WHERE customer_id = ? AND vehicle_id = ? FOR UPDATE'
        );
        if (!$paymentStmt) {
            throw new RuntimeException('Unable to verify pending vehicle payment records.');
        }
        $paymentStmt->bind_param('ii', $customerId, $vehicleId);
        if (!$paymentStmt->execute()) {
            $error = $paymentStmt->error;
            $paymentStmt->close();
            throw new RuntimeException('Unable to verify pending vehicle payment records: ' . $error);
        }
        $paymentResult = $paymentStmt->get_result();
        $paymentIds = [];
        while ($payment = $paymentResult->fetch_assoc()) {
            $paymentIds[] = (int) $payment['id'];
        }
        $paymentStmt->close();
        foreach ($paymentIds as $paymentId) {
            if (customerVerificationCount(
                $conn,
                'SELECT COUNT(*) AS total FROM customer_cash_collections WHERE payment_id = ?',
                'i',
                [$paymentId]
            ) > 0) {
                throw new RuntimeException('A pending vehicle payment has cash collection records and cannot be safely removed.');
            }
            $deletePayment = $conn->prepare('DELETE FROM customer_payments WHERE id = ? AND customer_id = ? AND vehicle_id = ?');
            if (!$deletePayment) {
                throw new RuntimeException('Unable to prepare pending payment cleanup.');
            }
            $deletePayment->bind_param('iii', $paymentId, $customerId, $vehicleId);
            if (!$deletePayment->execute()) {
                $error = $deletePayment->error;
                $deletePayment->close();
                throw new RuntimeException('Unable to remove pending payment records: ' . $error);
            }
            $deletePayment->close();
        }

        foreach ($installationIds as $installationId) {
            $deleteInstallation = $conn->prepare(
                'DELETE FROM customer_installations WHERE id = ? AND customer_id = ? AND vehicle_id = ?'
            );
            if (!$deleteInstallation) {
                throw new RuntimeException('Unable to prepare pending installation cleanup.');
            }
            $deleteInstallation->bind_param('iii', $installationId, $customerId, $vehicleId);
            if (!$deleteInstallation->execute()) {
                $error = $deleteInstallation->error;
                $deleteInstallation->close();
                throw new RuntimeException('Unable to remove pending installation records: ' . $error);
            }
            $deleteInstallation->close();
        }

        $deleteVehicle = $conn->prepare(
            'DELETE FROM customer_vehicle_details
             WHERE id = ? AND customer_id = ? AND verification_submission_id = ?'
        );
        if (!$deleteVehicle) {
            throw new RuntimeException('Unable to prepare pending vehicle cleanup.');
        }
        $deleteVehicle->bind_param('iii', $vehicleId, $customerId, $submissionId);
        if (!$deleteVehicle->execute() || $deleteVehicle->affected_rows !== 1) {
            $error = $deleteVehicle->error;
            $deleteVehicle->close();
            throw new RuntimeException('Unable to remove pending vehicle details: ' . $error);
        }
        $deleteVehicle->close();
    }

    if ($customerId > 0
        && $existingCustomerId > 0
        && ($submissionData['source'] ?? '') !== 'customer_vehicle_addition') {
        restoreCustomerVerificationSnapshot($conn, $customerId, $submissionData);
        return;
    }
    if ($newCustomerId <= 0) {
        return;
    }

    $customerReferences = [
        'SELECT COUNT(*) AS total FROM customer_vehicle_details WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM customer_installations WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM customer_payments WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM customer_renewals WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM customer_cash_collections WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM customer_cash_settlements WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM cash_collection_settlement_allocations WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM courier_requests WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM crm_lead_closure_forms WHERE customer_id = ?',
        'SELECT COUNT(*) AS total FROM support_tickets WHERE customer_id = ?'
    ];
    foreach ($customerReferences as $sql) {
        if (customerVerificationCount($conn, $sql, 'i', [$customerId]) > 0) {
            throw new RuntimeException('The new customer has records outside the pending submission. Rejection was rolled back to protect shared or operational data.');
        }
    }
    if (customerVerificationCount(
        $conn,
        "SELECT COUNT(*) AS total FROM customer_payment_verification_submissions
         WHERE linked_customer_id = ? AND id <> ? AND status IN ('Applying', 'Approved', 'Committed')",
        'ii',
        [$customerId, $submissionId]
    ) > 0) {
        throw new RuntimeException('The new customer is linked to another active or approved submission and cannot be removed.');
    }
    $deleteCustomer = $conn->prepare(
        'DELETE FROM customers WHERE id = ? AND verification_submission_id = ?'
    );
    if (!$deleteCustomer) {
        throw new RuntimeException('Unable to prepare removal of the new customer record.');
    }
    $deleteCustomer->bind_param('ii', $customerId, $submissionId);
    if (!$deleteCustomer->execute() || $deleteCustomer->affected_rows !== 1) {
        $error = $deleteCustomer->error;
        $deleteCustomer->close();
        throw new RuntimeException('Unable to remove the customer created by this submission: ' . $error);
    }
    $deleteCustomer->close();
}

function assertCustomerVerificationCommitAccess(mysqli $conn, int $submissionId, int $userId): void
{
    if ($submissionId <= 0) {
        throw new RuntimeException('Verification submission ID is required.');
    }
    $stmt = $conn->prepare(
        'SELECT submitter_user_id, reviewer_user_id, status
         FROM customer_payment_verification_submissions
         WHERE id = ? LIMIT 1'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to verify submission access.');
    }
    $stmt->bind_param('i', $submissionId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $isOwnerDraft = $row && (int) $row['submitter_user_id'] === $userId && $row['status'] === 'Draft';
    $isReviewerApplying = $row && (int) ($row['reviewer_user_id'] ?? 0) === $userId && $row['status'] === 'Applying';
    if (!$isOwnerDraft && !$isReviewerApplying) {
        throw new RuntimeException('This verification submission is not available for commit.');
    }
}
