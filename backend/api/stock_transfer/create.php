<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

requirePermission('stock_transfer.add');
$authUser = authenticate();
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    sendResponse(false, 'Invalid stock transfer request.', [], [], 400);
}

$toOwnerType = isset($data['to_owner_type']) ? trim((string) $data['to_owner_type']) : '';
$toOwnerId = isset($data['to_owner_id']) ? (int) $data['to_owner_id'] : 0;
$transferDate = isset($data['transfer_date']) ? trim((string) $data['transfer_date']) : '';
$assetChecked = isset($data['asset_checked']) ? (bool) $data['asset_checked'] : false;

if (!in_array($toOwnerType, ['dealer', 'technician'], true)) {
    sendResponse(false, 'Invalid transfer target type.', [], [], 400);
}
if ($toOwnerId <= 0) {
    sendResponse(false, 'Valid transfer target owner is required.', [], [], 400);
}
if ($transferDate === '') {
    sendResponse(false, 'Transfer date is required.', [], [], 400);
}
if (!$assetChecked) {
    sendResponse(false, 'Please select the assets to confirm the transfer.', [], [], 400);
}

$transfers = is_array($data['transfers'] ?? null) ? $data['transfers'] : null;
if ($transfers === null) {
    $transfers = [[
        'allocation_id' => $data['allocation_id'] ?? 0,
        'asset_type' => $data['asset_type'] ?? '',
        'device_id' => $data['device_id'] ?? 0,
        'sim_id' => $data['sim_id'] ?? 0,
        'from_owner_type' => $data['from_owner_type'] ?? '',
        'from_owner_id' => $data['from_owner_id'] ?? 0
    ]];
}
if (count($transfers) === 0) {
    sendResponse(false, 'Please select at least one asset to transfer.', [], [], 400);
}

$db = new Database();
$conn = $db->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$conn->begin_transaction();
try {
    if ($toOwnerType === 'dealer') {
        $ownerStmt = $conn->prepare('SELECT id, dealer_name, installation_status FROM dealers WHERE id = ?');
    } else {
        $ownerStmt = $conn->prepare('SELECT id, technician_name AS dealer_name, NULL AS installation_status FROM technicians WHERE id = ?');
    }
    $ownerStmt->bind_param('i', $toOwnerId);
    $ownerStmt->execute();
    $ownerRow = $ownerStmt->get_result()->fetch_assoc();
    $ownerStmt->close();
    if (!$ownerRow) {
        throw new Exception('Target owner not found.');
    }
    if ($toOwnerType === 'dealer' && ($ownerRow['installation_status'] ?? '') === 'Not Willing') {
        throw new Exception('Cannot transfer to a Not Willing dealer.');
    }
    $toOwnerName = $ownerRow['dealer_name'];

    $userId = (int) ($authUser['user_id'] ?? $authUser['id'] ?? 0);
    $transferCount = 0;

    foreach ($transfers as $transfer) {
        $allocationId = (int) ($transfer['allocation_id'] ?? 0);
        $assetType = trim((string) ($transfer['asset_type'] ?? ''));
        $deviceId = (int) ($transfer['device_id'] ?? 0);
        $simId = (int) ($transfer['sim_id'] ?? 0);
        $fromOwnerType = trim((string) ($transfer['from_owner_type'] ?? ''));
        $fromOwnerId = (int) ($transfer['from_owner_id'] ?? 0);

        if ($allocationId <= 0 || !in_array($assetType, ['device', 'sim'], true)) {
            throw new Exception('Invalid asset in the transfer list.');
        }
        if (!in_array($fromOwnerType, ['dealer', 'technician'], true) || $fromOwnerId <= 0) {
            throw new Exception('Invalid current owner in the transfer list.');
        }
        if ($fromOwnerType === $toOwnerType && $fromOwnerId === $toOwnerId) {
            throw new Exception('New owner must be different from the current owner.');
        }

        $allocStmt = $conn->prepare("
            SELECT id, owner_type, owner_id, device_id, sim_id,
                   device_amount, sim_amount, total_amount, amount_paid,
                   pending_amount, payment_status, payment_mode,
                   allocation_type, allocation_date, software, notes
            FROM stock_allocations
            WHERE id = ? FOR UPDATE
        ");
        $allocStmt->bind_param('i', $allocationId);
        $allocStmt->execute();
        $allocRow = $allocStmt->get_result()->fetch_assoc();
        $allocStmt->close();
        if (!$allocRow) {
            throw new Exception('Allocation record not found.');
        }
        if ($allocRow['owner_type'] !== $fromOwnerType || (int) $allocRow['owner_id'] !== $fromOwnerId) {
            throw new Exception('Allocation does not match the stated current owner.');
        }

        if ($assetType === 'device') {
            if ($deviceId <= 0 || (int) $allocRow['device_id'] !== $deviceId) {
                throw new Exception('Device does not match the allocation record.');
            }
            $assetStmt = $conn->prepare('SELECT id, status FROM devices WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $assetStmt->bind_param('i', $deviceId);
            $assetStmt->execute();
            $assetRow = $assetStmt->get_result()->fetch_assoc();
            $assetStmt->close();
            $txDeviceId = $deviceId;
            $txSimId = null;
        } else {
            if ($simId <= 0 || (int) $allocRow['sim_id'] !== $simId) {
                throw new Exception('SIM does not match the allocation record.');
            }
            $assetStmt = $conn->prepare('SELECT id, status FROM sims WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $assetStmt->bind_param('i', $simId);
            $assetStmt->execute();
            $assetRow = $assetStmt->get_result()->fetch_assoc();
            $assetStmt->close();
            $txDeviceId = null;
            $txSimId = $simId;
        }
        if (!$assetRow || strtolower((string) $assetRow['status']) !== 'allocated') {
            throw new Exception('One selected asset is not currently allocated and cannot be transferred.');
        }

        writeChangedFields($conn, $allocationId, 'Stock Transfer', $allocRow, [
            'owner_type' => $toOwnerType,
            'owner_id' => $toOwnerId,
            'allocation_type' => $toOwnerType
        ], $authUser);

        $updateStmt = $conn->prepare("
            UPDATE stock_allocations
            SET owner_type = ?, owner_id = ?, allocation_type = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $updateStmt->bind_param('sisi', $toOwnerType, $toOwnerId, $toOwnerType, $allocationId);
        if (!$updateStmt->execute()) {
            throw new Exception('Failed to update allocation owner: ' . $updateStmt->error);
        }
        $updateStmt->close();

        if ($fromOwnerType === 'dealer') {
            $fromStmt = $conn->prepare('SELECT dealer_name FROM dealers WHERE id = ?');
        } else {
            $fromStmt = $conn->prepare('SELECT technician_name AS dealer_name FROM technicians WHERE id = ?');
        }
        $fromStmt->bind_param('i', $fromOwnerId);
        $fromStmt->execute();
        $fromRow = $fromStmt->get_result()->fetch_assoc();
        $fromStmt->close();
        $fromOwnerName = $fromRow['dealer_name'] ?? 'Unknown';

        $historyStmt = $conn->prepare("
            INSERT INTO stock_transfers
                (allocation_id, device_id, sim_id,
                 from_owner_type, from_owner_id, from_owner_name,
                 to_owner_type, to_owner_id, to_owner_name,
                 transfer_date, transferred_by_user_id,
                 previous_status, new_status, notes, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Allocated', 'Allocated', NULL, NOW())
        ");
        $historyStmt->bind_param(
            'iiisississi',
            $allocationId,
            $txDeviceId,
            $txSimId,
            $fromOwnerType,
            $fromOwnerId,
            $fromOwnerName,
            $toOwnerType,
            $toOwnerId,
            $toOwnerName,
            $transferDate,
            $userId
        );
        if (!$historyStmt->execute()) {
            throw new Exception('Failed to record transfer history: ' . $historyStmt->error);
        }
        $historyStmt->close();
        $transferCount++;
    }

    $conn->commit();
    $conn->close();
    sendResponse(true, $transferCount === 1 ? 'Stock transferred successfully.' : "{$transferCount} stock transfers completed successfully.", [
        'transfer_count' => $transferCount,
        'to_owner' => $toOwnerName
    ]);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
?>
