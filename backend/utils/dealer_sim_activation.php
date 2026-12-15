<?php

function calculateDealerSimExpiryDate(string $activationDate, int $validityMonths): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $activationDate);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$date
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $activationDate
        || $validityMonths <= 0) {
        throw new InvalidArgumentException('A valid date and positive SIM validity are required to calculate expiry.');
    }

    $targetMonth = ((int) $date->format('n') - 1) + $validityMonths;
    $year = (int) $date->format('Y') + intdiv($targetMonth, 12);
    $month = ($targetMonth % 12) + 1;
    $daysInTargetMonth = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
    $day = min((int) $date->format('j'), $daysInTargetMonth);

    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

function preserveDealerSimExpiryDate(string $expiryDate): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryDate);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$date
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $expiryDate) {
        throw new InvalidArgumentException('A valid saved SIM expiry date is required.');
    }

    return $expiryDate;
}

function syncDealerSimLifecycle(mysqli $conn, array $settings): void
{
    $today = date('Y-m-d');
    $expiredToSafeDays = max(0, (int) ($settings['dealer_expired_to_safe_days'] ?? 10));
    $safeToDeactiveDays = max(0, (int) ($settings['dealer_safe_to_deactive_days'] ?? 10));

    $result = $conn->query(
        "SELECT id, sim_status, sim_expiry_date
         FROM stock_allocations
         WHERE owner_type = 'dealer'
           AND sim_id IS NOT NULL
           AND sim_status IN ('Expired', 'Safe Custody')"
    );
    if (!$result) {
        throw new RuntimeException('Unable to load dealer SIM lifecycle records: ' . $conn->error);
    }

    while ($row = $result->fetch_assoc()) {
        $allocationId = (int) $row['id'];
        $currentStatus = (string) $row['sim_status'];
        $expiryDate = $row['sim_expiry_date'];

        try {
            if (!$conn->begin_transaction()) {
                throw new RuntimeException('Unable to start dealer SIM lifecycle transaction.');
            }

            $lockStmt = $conn->prepare(
                'SELECT sim_status, sim_expiry_date
                 FROM stock_allocations
                 WHERE id = ?
                 FOR UPDATE'
            );
            if (!$lockStmt) {
                throw new RuntimeException('Unable to prepare dealer SIM lifecycle lock.');
            }
            $lockStmt->bind_param('i', $allocationId);
            if (!$lockStmt->execute()) {
                $error = $lockStmt->error;
                $lockStmt->close();
                throw new RuntimeException('Unable to lock dealer SIM lifecycle record: ' . $error);
            }
            $locked = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();

            if (!$locked || (string) $locked['sim_status'] !== $currentStatus) {
                if (!$conn->commit()) {
                    throw new RuntimeException('Unable to commit dealer SIM lifecycle transaction.');
                }
                continue;
            }

            $expiryDate = $locked['sim_expiry_date'];
            if ($currentStatus === 'Expired') {
                if (!$expiryDate) {
                    if (!$conn->commit()) {
                        throw new RuntimeException('Unable to commit dealer SIM lifecycle transaction.');
                    }
                    continue;
                }

                $targetSafeDate = date('Y-m-d', strtotime($expiryDate . ' +' . $expiredToSafeDays . ' days'));
                if ($today < $targetSafeDate) {
                    if (!$conn->commit()) {
                        throw new RuntimeException('Unable to commit dealer SIM lifecycle transaction.');
                    }
                    continue;
                }

                $updateStmt = $conn->prepare(
                    "UPDATE stock_allocations
                     SET sim_status = 'Safe Custody'
                     WHERE id = ? AND sim_status = 'Expired'"
                );
                if (!$updateStmt) {
                    throw new RuntimeException('Unable to prepare expired dealer SIM update.');
                }
                $updateStmt->bind_param('i', $allocationId);
                if (!$updateStmt->execute()) {
                    $error = $updateStmt->error;
                    $updateStmt->close();
                    throw new RuntimeException('Unable to move expired dealer SIM to safe custody: ' . $error);
                }
                $updateStmt->close();

                insertDealerSimLifecycleHistory(
                    $conn,
                    $allocationId,
                    'Auto Safe Custody',
                    $targetSafeDate,
                    'Expired',
                    'Safe Custody',
                    $expiryDate
                );
            } else {
                $historyStmt = $conn->prepare(
                    "SELECT action_date
                     FROM renewal_history
                     WHERE allocation_id = ?
                       AND action_type IN ('Safe Custody', 'Auto Safe Custody')
                     ORDER BY id DESC
                     LIMIT 1"
                );
                if (!$historyStmt) {
                    throw new RuntimeException('Unable to prepare dealer SIM safe custody lookup.');
                }
                $historyStmt->bind_param('i', $allocationId);
                if (!$historyStmt->execute()) {
                    $error = $historyStmt->error;
                    $historyStmt->close();
                    throw new RuntimeException('Unable to load dealer SIM safe custody date: ' . $error);
                }
                $history = $historyStmt->get_result()->fetch_assoc();
                $historyStmt->close();

                $safeCustodyDate = $history['action_date'] ?? null;
                if (!$safeCustodyDate && $expiryDate) {
                    $safeCustodyDate = date('Y-m-d', strtotime($expiryDate . ' +' . $expiredToSafeDays . ' days'));
                }
                if (!$safeCustodyDate) {
                    $safeCustodyDate = $today;
                }

                $targetDeactiveDate = date(
                    'Y-m-d',
                    strtotime($safeCustodyDate . ' +' . ($safeToDeactiveDays + 1) . ' days')
                );
                if ($today < $targetDeactiveDate) {
                    if (!$conn->commit()) {
                        throw new RuntimeException('Unable to commit dealer SIM lifecycle transaction.');
                    }
                    continue;
                }

                $updateStmt = $conn->prepare(
                    "UPDATE stock_allocations
                     SET sim_status = 'Deactive',
                         sim_deactivation_date = ?
                     WHERE id = ? AND sim_status = 'Safe Custody'"
                );
                if (!$updateStmt) {
                    throw new RuntimeException('Unable to prepare dealer SIM deactivation update.');
                }
                $updateStmt->bind_param('si', $targetDeactiveDate, $allocationId);
                if (!$updateStmt->execute()) {
                    $error = $updateStmt->error;
                    $updateStmt->close();
                    throw new RuntimeException('Unable to deactivate dealer SIM: ' . $error);
                }
                $updateStmt->close();

                insertDealerSimLifecycleHistory(
                    $conn,
                    $allocationId,
                    'Auto Deactive',
                    $targetDeactiveDate,
                    'Safe Custody',
                    'Deactive',
                    $expiryDate
                );
            }

            if (!$conn->commit()) {
                throw new RuntimeException('Unable to commit dealer SIM lifecycle transaction.');
            }
        } catch (Throwable $error) {
            $conn->rollback();
            throw $error;
        }
    }

    $result->free();
}

function insertDealerSimLifecycleHistory(
    mysqli $conn,
    int $allocationId,
    string $actionType,
    string $actionDate,
    string $oldStatus,
    string $newStatus,
    ?string $expiryDate
): void {
    $stmt = $conn->prepare(
        'INSERT INTO renewal_history
            (renewal_id, allocation_id, customer_id, action_type, action_date,
             old_status, new_status, old_renewal_date, new_renewal_date, changed_by)
         VALUES (0, ?, 0, ?, ?, ?, ?, ?, ?, NULL)'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare dealer SIM lifecycle history.');
    }

    $stmt->bind_param(
        'issssss',
        $allocationId,
        $actionType,
        $actionDate,
        $oldStatus,
        $newStatus,
        $expiryDate,
        $expiryDate
    );
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to save dealer SIM lifecycle history: ' . $error);
    }
    $stmt->close();
}

function saveDealerSimLifecycle(
    mysqli $conn,
    int $allocationId,
    array $oldAllocation,
    array $newLifecycle,
    array $currentUser
): void {
    writeChangedFields(
        $conn,
        $allocationId,
        'Stock Allocation SIM Lifecycle',
        $oldAllocation,
        $newLifecycle,
        $currentUser
    );

    $updateStmt = $conn->prepare(
        'UPDATE stock_allocations
         SET sim_given_date = ?,
             sim_activation_date = ?,
             sim_validity_id = ?,
             sim_expiry_date = ?,
             sim_deactivation_date = ?,
             sim_reactivation_date = ?,
             sim_status = ?
         WHERE id = ?'
    );
    if (!$updateStmt) {
        throw new RuntimeException('Unable to prepare SIM lifecycle update.');
    }

    $givenDate = $newLifecycle['sim_given_date'] ?? $oldAllocation['sim_given_date'] ?? null;
    $updateStmt->bind_param(
        'ssissssi',
        $givenDate,
        $newLifecycle['sim_activation_date'],
        $newLifecycle['sim_validity_id'],
        $newLifecycle['sim_expiry_date'],
        $newLifecycle['sim_deactivation_date'],
        $newLifecycle['sim_reactivation_date'],
        $newLifecycle['sim_status'],
        $allocationId
    );
    if (!$updateStmt->execute()) {
        $error = $updateStmt->error;
        $updateStmt->close();
        throw new RuntimeException('Failed to update SIM lifecycle: ' . $error);
    }
    $updateStmt->close();
}
?>
