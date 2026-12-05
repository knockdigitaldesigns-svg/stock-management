<?php
require_once __DIR__ . '/courier_request_details.php';

function loadCourierRequestEditRevision(mysqli $conn, int $requestId, bool $forUpdate = false): ?array
{
    $tableCheck = $conn->query("SHOW TABLES LIKE 'courier_request_edit_revisions'");
    if (!$tableCheck) {
        throw new RuntimeException('Unable to check courier edit revision storage: ' . $conn->error);
    }
    if ($tableCheck->num_rows === 0) {
        return null;
    }

    $sql = 'SELECT * FROM courier_request_edit_revisions WHERE request_id = ?'
        . ($forUpdate ? ' FOR UPDATE' : '');
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare courier edit revision lookup: ' . $conn->error);
    }
    $stmt->bind_param('i', $requestId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load courier edit revision: ' . $error);
    }
    $revision = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$revision) {
        return null;
    }

    $originalRequest = json_decode((string) $revision['original_request_data'], true);
    if (!is_array($originalRequest)) {
        throw new RuntimeException('Saved courier edit revision data is invalid.');
    }
    $revision['original_request'] = $originalRequest;

    return $revision;
}

function deleteCourierRequestEditRevision(mysqli $conn, int $requestId): void
{
    $stmt = $conn->prepare('DELETE FROM courier_request_edit_revisions WHERE request_id = ?');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare courier edit revision cleanup: ' . $conn->error);
    }
    $stmt->bind_param('i', $requestId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to clear courier edit revision: ' . $error);
    }
    $stmt->close();
}

function reconcileCourierRequestRevisionAllocation(
    mysqli $conn,
    array $revision,
    string $assetColumn,
    ?int $newAssetId,
    ?string $newOwnerType,
    ?int $newOwnerId,
    ?string $allocationDate = null,
    ?string $software = null,
    ?string $notes = null
): bool {
    $allocationIdColumn = $assetColumn === 'device_id'
        ? 'original_device_allocation_id'
        : ($assetColumn === 'sim_id' ? 'original_sim_allocation_id' : null);
    if ($allocationIdColumn === null) {
        throw new InvalidArgumentException('Unsupported courier allocation asset column.');
    }

    $allocationId = (int) ($revision[$allocationIdColumn] ?? 0);
    $originalRequest = $revision['original_request'] ?? [];
    $originalAssetId = (int) ($originalRequest[$assetColumn] ?? 0);
    if ($allocationId <= 0 || $originalAssetId <= 0) {
        return false;
    }

    $allocationCheck = $conn->prepare(
        "SELECT id FROM stock_allocations WHERE id = ? AND `$assetColumn` = ? FOR UPDATE"
    );
    if (!$allocationCheck) {
        throw new RuntimeException('Unable to prepare courier allocation verification: ' . $conn->error);
    }
    $allocationCheck->bind_param('ii', $allocationId, $originalAssetId);
    if (!$allocationCheck->execute()) {
        $error = $allocationCheck->error;
        $allocationCheck->close();
        throw new RuntimeException('Unable to verify the original courier allocation: ' . $error);
    }
    $allocationExists = $allocationCheck->get_result()->fetch_assoc();
    $allocationCheck->close();
    if (!$allocationExists) {
        throw new RuntimeException('The original courier allocation could not be found.');
    }

    if ($newAssetId === $originalAssetId && $newOwnerType !== null && $newOwnerId !== null && $newOwnerId > 0) {
        $dateUpdate = $assetColumn === 'sim_id' ? ', sim_given_date = ?' : '';
        $stmt = $conn->prepare(
            "UPDATE stock_allocations
             SET owner_type = ?, owner_id = ?, allocation_type = ?, allocation_date = ?,
                 software = ?, notes = ?{$dateUpdate}
             WHERE id = ? AND `$assetColumn` = ?"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare courier allocation reassignment: ' . $conn->error);
        }
        $newOwnerType = strtolower($newOwnerType);
        $allocationDate = $allocationDate ?? date('Y-m-d');
        $software = $software ?? '';
        $notes = $notes ?? '';
        if ($assetColumn === 'sim_id') {
            $stmt->bind_param(
                'sisssssii',
                $newOwnerType,
                $newOwnerId,
                $newOwnerType,
                $allocationDate,
                $software,
                $notes,
                $allocationDate,
                $allocationId,
                $originalAssetId
            );
        } else {
            $stmt->bind_param(
                'sissssii',
                $newOwnerType,
                $newOwnerId,
                $newOwnerType,
                $allocationDate,
                $software,
                $notes,
                $allocationId,
                $originalAssetId
            );
        }
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Unable to reassign the existing courier allocation: ' . $error);
        }
        $stmt->close();
        return true;
    }

    $stmt = $conn->prepare("UPDATE stock_allocations SET `$assetColumn` = NULL WHERE id = ? AND `$assetColumn` = ?");
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare courier allocation release: ' . $conn->error);
    }
    $stmt->bind_param('ii', $allocationId, $originalAssetId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to release the original courier allocation: ' . $error);
    }
    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        throw new RuntimeException('The original courier allocation could not be found for release.');
    }
    $stmt->close();

    $inventoryTable = $assetColumn === 'device_id' ? 'devices' : 'sims';
    $inventoryStmt = $conn->prepare(
        "UPDATE `$inventoryTable` SET status = 'available' WHERE id = ? AND status = 'allocated'"
    );
    if (!$inventoryStmt) {
        throw new RuntimeException('Unable to prepare courier inventory release: ' . $conn->error);
    }
    $inventoryStmt->bind_param('i', $originalAssetId);
    if (!$inventoryStmt->execute()) {
        $error = $inventoryStmt->error;
        $inventoryStmt->close();
        throw new RuntimeException('Unable to release the original courier inventory: ' . $error);
    }
    $inventoryStmt->close();

    return false;
}

function reserveCourierRequestRevisionAsset(mysqli $conn, string $assetType, int $assetId): void
{
    if ($assetId <= 0) {
        return;
    }
    if (!in_array($assetType, ['device', 'sim'], true)) {
        throw new InvalidArgumentException('Unsupported courier inventory asset type.');
    }

    $table = $assetType === 'device' ? 'devices' : 'sims';
    $stmt = $conn->prepare("SELECT status FROM `$table` WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare courier inventory reservation check: ' . $conn->error);
    }
    $stmt->bind_param('i', $assetId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to check courier inventory reservation: ' . $error);
    }
    $inventory = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$inventory) {
        throw new RuntimeException('Selected courier inventory item was not found.');
    }
    if ($inventory['status'] === 'reserved') {
        return;
    }
    if ($inventory['status'] !== 'available') {
        throw new RuntimeException('Selected courier inventory item is no longer available.');
    }

    $reserve = $conn->prepare("UPDATE `$table` SET status = 'reserved' WHERE id = ? AND status = 'available'");
    if (!$reserve) {
        throw new RuntimeException('Unable to prepare courier inventory reservation: ' . $conn->error);
    }
    $reserve->bind_param('i', $assetId);
    if (!$reserve->execute() || $reserve->affected_rows !== 1) {
        $error = $reserve->error;
        $reserve->close();
        throw new RuntimeException('Selected courier inventory item could not be reserved: ' . $error);
    }
    $reserve->close();
}

function restoreCourierRequestEditRevision(
    mysqli $conn,
    int $requestId,
    array $originalRequest,
    array $currentUser
): void {
    $stmt = $conn->prepare(
        "UPDATE courier_requests SET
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
            approval_status = 'Approved',
            updated_at = CURRENT_TIMESTAMP
         WHERE id = ?"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare restoration of the approved courier request: ' . $conn->error);
    }

    $recipientType = (string) ($originalRequest['courier_to_person'] ?? 'Dealer');
    $dealerId = (int) ($originalRequest['dealer_id'] ?? 0);
    $technicianId = (int) ($originalRequest['technician_id'] ?? 0);
    $customerId = (int) ($originalRequest['customer_id'] ?? 0);
    $isNewCustomer = (int) ($originalRequest['is_new_customer'] ?? 0);
    $newCustomerData = $originalRequest['new_customer_data'] ?? null;
    $assetType = (string) ($originalRequest['asset_type'] ?? 'device');
    $deviceCount = (int) ($originalRequest['device_count'] ?? 1);
    $deviceModelId = (int) ($originalRequest['device_model_id'] ?? 0);
    $deviceId = (int) ($originalRequest['device_id'] ?? 0);
    $simCount = (int) ($originalRequest['sim_count'] ?? 1);
    $simType = $originalRequest['sim_type'] ?? null;
    $simId = (int) ($originalRequest['sim_id'] ?? 0);
    $software = $originalRequest['software'] ?? null;
    $requestDate = (string) ($originalRequest['request_date'] ?? '');
    $notes = $originalRequest['notes'] ?? null;
    $courierDate = (string) ($originalRequest['courier_date'] ?? '');
    $trackingId = $originalRequest['tracking_id'] ?? null;
    $courierSendVia = $originalRequest['courier_send_via'] ?? null;
    $courierStatus = (string) ($originalRequest['courier_status'] ?? 'Pending');
    $courierReason = $originalRequest['courier_reason'] ?? null;

    $stmt->bind_param(
        'siiiissiiiisissssssssi',
        $recipientType,
        $dealerId,
        $technicianId,
        $customerId,
        $isNewCustomer,
        $newCustomerData,
        $assetType,
        $deviceCount,
        $deviceModelId,
        $deviceId,
        $simCount,
        $simType,
        $simId,
        $software,
        $requestDate,
        $notes,
        $courierDate,
        $trackingId,
        $courierSendVia,
        $courierStatus,
        $courierReason,
        $requestId
    );
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to restore the approved courier request: ' . $error);
    }
    $stmt->close();

    $detailFields = [
        'delivery_recipient_name',
        'delivery_mobile_no',
        'delivery_address_line1',
        'delivery_address_line2',
        'delivery_city',
        'delivery_district',
        'delivery_state',
        'delivery_pincode',
        'delivery_notes',
        'payment_amount',
        'payment_status',
        'payment_method',
        'payment_transaction_id',
        'payment_date',
        'payment_notes'
    ];
    $details = [];
    foreach ($detailFields as $field) {
        $details[$field] = $originalRequest[$field] ?? null;
    }
    saveCourierRequestDetails($conn, $requestId, $details);

    $deleteAssignments = $conn->prepare(
        'DELETE FROM courier_request_asset_assignments WHERE request_id = ?'
    );
    if (!$deleteAssignments) {
        throw new RuntimeException('Unable to prepare courier asset assignment restoration: ' . $conn->error);
    }
    $deleteAssignments->bind_param('i', $requestId);
    if (!$deleteAssignments->execute()) {
        $error = $deleteAssignments->error;
        $deleteAssignments->close();
        throw new RuntimeException('Unable to restore courier asset assignments: ' . $error);
    }
    $deleteAssignments->close();
    $assignments = $originalRequest['_asset_assignments'] ?? [];
    if (is_array($assignments)) {
        $restoreAssignment = $conn->prepare(
            'INSERT INTO courier_request_asset_assignments
                (request_id, asset_type, vehicle_index, customer_vehicle_id, stock_allocation_id)
             VALUES (?, ?, ?, NULLIF(?, 0), NULLIF(?, 0))'
        );
        if (!$restoreAssignment) {
            throw new RuntimeException('Unable to prepare courier asset assignment restoration: ' . $conn->error);
        }
        foreach ($assignments as $assignment) {
            $assetType = (string)($assignment['asset_type'] ?? '');
            $vehicleIndex = (int)($assignment['vehicle_index'] ?? 0);
            $customerVehicleId = (int)($assignment['customer_vehicle_id'] ?? 0);
            $stockAllocationId = (int)($assignment['stock_allocation_id'] ?? 0);
            $restoreAssignment->bind_param(
                'isiii',
                $requestId,
                $assetType,
                $vehicleIndex,
                $customerVehicleId,
                $stockAllocationId
            );
            if (!$restoreAssignment->execute()) {
                $error = $restoreAssignment->error;
                $restoreAssignment->close();
                throw new RuntimeException('Unable to restore courier asset assignment: ' . $error);
            }
        }
        $restoreAssignment->close();
    }

    writeAudit(
        $conn,
        $requestId,
        'Courier',
        'Approved Courier Edit Rejected',
        'approval_status',
        'Pending Approval',
        'Approved',
        $currentUser
    );
}
?>
