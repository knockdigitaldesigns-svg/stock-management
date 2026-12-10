<?php

function convertSimToVoice(mysqli $conn, int $simId): void
{
    if ($simId <= 0) {
        throw new InvalidArgumentException('A valid SIM ID is required.');
    }

    $selectStmt = $conn->prepare(
        'SELECT sim_type
         FROM sims
         WHERE id = ? AND deleted_at IS NULL
         FOR UPDATE'
    );
    if (!$selectStmt) {
        throw new RuntimeException('Unable to prepare SIM type lookup.');
    }
    $selectStmt->bind_param('i', $simId);
    if (!$selectStmt->execute()) {
        $error = $selectStmt->error;
        $selectStmt->close();
        throw new RuntimeException('Unable to load selected SIM type: ' . $error);
    }
    $sim = $selectStmt->get_result()->fetch_assoc();
    $selectStmt->close();

    if (!$sim) {
        throw new RuntimeException('Selected SIM was not found.');
    }
    if (strtolower(trim((string) $sim['sim_type'])) === 'voice') {
        return;
    }

    $updateStmt = $conn->prepare(
        "UPDATE sims
         SET sim_type = 'Voice'
         WHERE id = ? AND deleted_at IS NULL"
    );
    if (!$updateStmt) {
        throw new RuntimeException('Unable to prepare SIM type update.');
    }
    $updateStmt->bind_param('i', $simId);
    if (!$updateStmt->execute()) {
        $error = $updateStmt->error;
        $updateStmt->close();
        throw new RuntimeException('Unable to convert selected SIM to Voice: ' . $error);
    }
    $updateStmt->close();
}
