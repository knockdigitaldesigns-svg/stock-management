<?php

function allocatePersonnelDisplayId($conn, $personnelType) {
    $prefixes = [
        'dealer' => 'ETD',
        'technician' => 'ETT'
    ];
    if (!isset($prefixes[$personnelType])) {
        throw new InvalidArgumentException('Unsupported personnel type for display ID.');
    }

    $select = $conn->prepare('SELECT next_value FROM personnel_display_id_sequences WHERE personnel_type = ? FOR UPDATE');
    if (!$select) {
        throw new RuntimeException('Failed to prepare personnel display ID lookup: ' . $conn->error);
    }
    $select->bind_param('s', $personnelType);
    if (!$select->execute()) {
        $error = $select->error;
        $select->close();
        throw new RuntimeException('Failed to read personnel display ID sequence: ' . $error);
    }
    $row = $select->get_result()->fetch_assoc();
    $select->close();
    if (!$row) {
        throw new RuntimeException('Personnel display ID sequence is missing. Run the personnel display ID migration.');
    }

    $nextValue = (int) $row['next_value'];
    if ($nextValue < 1) {
        throw new RuntimeException('Personnel display ID sequence contains an invalid value.');
    }
    $followingValue = $nextValue + 1;
    $update = $conn->prepare('UPDATE personnel_display_id_sequences SET next_value = ? WHERE personnel_type = ?');
    if (!$update) {
        throw new RuntimeException('Failed to prepare personnel display ID sequence update: ' . $conn->error);
    }
    $update->bind_param('is', $followingValue, $personnelType);
    if (!$update->execute()) {
        $error = $update->error;
        $update->close();
        throw new RuntimeException('Failed to update personnel display ID sequence: ' . $error);
    }
    $update->close();

    return $prefixes[$personnelType] . str_pad((string) $nextValue, 3, '0', STR_PAD_LEFT);
}
