<?php

function requireSaleAmountDeviceTypeMappingSchema($conn): void {
    $result = $conn->query("SHOW TABLES LIKE 'sale_amount_device_types'");
    if (!$result) {
        sendResponse(false, 'Unable to verify device type sale price mapping: ' . $conn->error, [], [], 500);
    }
    if ($result->num_rows === 0) {
        sendResponse(
            false,
            'Device type sale pricing requires backend/migrations/sale_amount_device_type_mapping.sql.',
            [],
            [],
            503
        );
    }
}

function normalizeSaleAmountDeviceTypeIds($rawIds): array {
    if (!is_array($rawIds)) {
        throw new InvalidArgumentException('Select valid device types for this sale amount.');
    }
    $ids = [];
    foreach ($rawIds as $rawId) {
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            throw new InvalidArgumentException('Select valid device types for this sale amount.');
        }
        $ids[$id] = $id;
    }
    return array_values($ids);
}

function replaceSaleAmountDeviceTypeMappings($conn, int $saleAmountId, array $deviceTypeIds): void {
    $exists = $conn->prepare('SELECT id FROM device_types WHERE id = ? LIMIT 1');
    if (!$exists) {
        throw new RuntimeException('Unable to prepare device type validation: ' . $conn->error);
    }
    foreach ($deviceTypeIds as $deviceTypeId) {
        $exists->bind_param('i', $deviceTypeId);
        if (!$exists->execute()) {
            $error = $exists->error;
            $exists->close();
            throw new RuntimeException('Unable to validate device type: ' . $error);
        }
        if ($exists->get_result()->num_rows === 0) {
            $exists->close();
            throw new InvalidArgumentException('A selected device type no longer exists.');
        }
    }
    $exists->close();

    $delete = $conn->prepare('DELETE FROM sale_amount_device_types WHERE sale_amount_id = ?');
    if (!$delete) {
        throw new RuntimeException('Unable to prepare sale amount device type update: ' . $conn->error);
    }
    $delete->bind_param('i', $saleAmountId);
    if (!$delete->execute()) {
        $error = $delete->error;
        $delete->close();
        throw new RuntimeException('Unable to replace sale amount device types: ' . $error);
    }
    $delete->close();

    if (!$deviceTypeIds) {
        return;
    }
    $insert = $conn->prepare(
        'INSERT INTO sale_amount_device_types (device_type_id, sale_amount_id) VALUES (?, ?)'
    );
    if (!$insert) {
        throw new RuntimeException('Unable to prepare sale amount device type mapping: ' . $conn->error);
    }
    foreach ($deviceTypeIds as $deviceTypeId) {
        $insert->bind_param('ii', $deviceTypeId, $saleAmountId);
        if (!$insert->execute()) {
            $error = $insert->error;
            $insert->close();
            throw new RuntimeException('Unable to save sale amount device type mapping: ' . $error);
        }
    }
    $insert->close();
}
?>
