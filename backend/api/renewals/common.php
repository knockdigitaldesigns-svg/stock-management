<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../../utils/transaction_ids.php';
require_once __DIR__ . '/../../utils/renewal_history.php';
require_once __DIR__ . '/../../utils/renewal_undo.php';
require_once __DIR__ . '/../../utils/renewal_payments.php';
require_once __DIR__ . '/../../utils/audit.php';

function ensureRenewalTables($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS renewal_settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        expired_to_safe_days INT NOT NULL DEFAULT 10,
        safe_to_deactive_days INT NOT NULL DEFAULT 10,
        dealer_expired_to_safe_days INT NOT NULL DEFAULT 10,
        dealer_safe_to_deactive_days INT NOT NULL DEFAULT 10,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $dealerExpiredColumn = $conn->query("SHOW COLUMNS FROM renewal_settings LIKE 'dealer_expired_to_safe_days'");
    if ($dealerExpiredColumn && $dealerExpiredColumn->num_rows === 0) {
        $conn->query("ALTER TABLE renewal_settings ADD COLUMN dealer_expired_to_safe_days INT NOT NULL DEFAULT 10");
    }
    $dealerSafeColumn = $conn->query("SHOW COLUMNS FROM renewal_settings LIKE 'dealer_safe_to_deactive_days'");
    if ($dealerSafeColumn && $dealerSafeColumn->num_rows === 0) {
        $conn->query("ALTER TABLE renewal_settings ADD COLUMN dealer_safe_to_deactive_days INT NOT NULL DEFAULT 10");
    }

    $conn->query("INSERT IGNORE INTO renewal_settings (
        id,
        expired_to_safe_days,
        safe_to_deactive_days,
        dealer_expired_to_safe_days,
        dealer_safe_to_deactive_days
    ) VALUES (1, 10, 10, 10, 10)");

    $conn->query("CREATE TABLE IF NOT EXISTS customer_renewals (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        vehicle_id INT DEFAULT NULL,
        installation_date DATE NOT NULL,
        next_renewal_date DATE DEFAULT NULL,
        validity_months INT NOT NULL,
        sim_status ENUM('Active','Renewed','Deactive','Expired','Safe Custody') NOT NULL DEFAULT 'Active',
        expired_to_safe_days INT DEFAULT NULL,
        safe_to_deactive_days INT DEFAULT NULL,
        last_renewed_date DATE DEFAULT NULL,
        safe_custody_date DATE DEFAULT NULL,
        assigned_user_id INT DEFAULT NULL,
        assigned_by_user_id INT DEFAULT NULL,
        assigned_at DATETIME DEFAULT NULL,
        followup_assignment_after_id INT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_customer_renewal_vehicle (vehicle_id),
        INDEX idx_customer_renewal_customer (customer_id),
        INDEX idx_customer_next_renewal (next_renewal_date),
        INDEX idx_customer_sim_status (sim_status),
        INDEX idx_customer_renewal_assignee (assigned_user_id),
        CONSTRAINT fk_customer_renewal_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_customer_renewal_vehicle FOREIGN KEY (vehicle_id) REFERENCES customer_vehicle_details(id) ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_customer_renewal_assignee FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
        CONSTRAINT fk_customer_renewal_assigner FOREIGN KEY (assigned_by_user_id) REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("ALTER TABLE customer_renewals MODIFY COLUMN sim_status ENUM('Active','Renewed','Deactive','Expired','Safe Custody') NOT NULL DEFAULT 'Active'");

    $vehicleColumn = $conn->query("SHOW COLUMNS FROM customer_renewals LIKE 'vehicle_id'");
    if (!$vehicleColumn) throw new RuntimeException('Unable to check renewal vehicle schema: ' . $conn->error);
    if ($vehicleColumn->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals ADD COLUMN vehicle_id INT DEFAULT NULL AFTER customer_id")) {
        throw new RuntimeException('Unable to add renewal vehicle relationship: ' . $conn->error);
    }

    $legacyBackfill = $conn->query("UPDATE customer_renewals cr
        INNER JOIN (
            SELECT cr.id AS renewal_id,
                CASE
                    WHEN COUNT(DISTINCT cv.id) = 1 THEN MIN(cv.id)
                    ELSE MIN(CASE WHEN cv.validity_months = cr.validity_months THEN cv.id END)
                END AS vehicle_id
            FROM customer_renewals cr
            INNER JOIN customer_installations ci
                ON ci.customer_id = cr.customer_id
               AND ci.installation_date = cr.installation_date
            INNER JOIN customer_vehicle_details cv
                ON cv.id = ci.vehicle_id
               AND cv.customer_id = cr.customer_id
            LEFT JOIN customer_renewals linked
                ON linked.vehicle_id = cv.id
               AND linked.id <> cr.id
            WHERE cr.vehicle_id IS NULL
            GROUP BY cr.id
            HAVING (
                COUNT(DISTINCT cv.id) = 1
                OR COUNT(DISTINCT CASE
                    WHEN cv.validity_months = cr.validity_months THEN cv.id
                END) = 1
            )
            AND COUNT(DISTINCT linked.id) = 0
        ) matched ON matched.renewal_id = cr.id
        SET cr.vehicle_id = matched.vehicle_id
        WHERE cr.vehicle_id IS NULL");
    if (!$legacyBackfill) throw new RuntimeException('Unable to link existing renewal records to vehicles: ' . $conn->error);

    $customerUniqueIndex = $conn->query("SHOW INDEX FROM customer_renewals WHERE Key_name = 'uq_customer_renewal_customer'");
    if (!$customerUniqueIndex) throw new RuntimeException('Unable to check legacy renewal index: ' . $conn->error);
    if ($customerUniqueIndex->num_rows > 0 && !$conn->query("ALTER TABLE customer_renewals DROP INDEX uq_customer_renewal_customer")) {
        throw new RuntimeException('Unable to remove customer-level renewal uniqueness: ' . $conn->error);
    }

    $vehicleUniqueIndex = $conn->query("SHOW INDEX FROM customer_renewals WHERE Key_name = 'uq_customer_renewal_vehicle'");
    if (!$vehicleUniqueIndex) throw new RuntimeException('Unable to check renewal vehicle index: ' . $conn->error);
    if ($vehicleUniqueIndex->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals ADD UNIQUE KEY uq_customer_renewal_vehicle (vehicle_id)")) {
        throw new RuntimeException('Unable to add vehicle-level renewal uniqueness: ' . $conn->error);
    }

    $customerIndex = $conn->query("SHOW INDEX FROM customer_renewals WHERE Key_name = 'idx_customer_renewal_customer'");
    if (!$customerIndex) throw new RuntimeException('Unable to check renewal customer index: ' . $conn->error);
    if ($customerIndex->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals ADD INDEX idx_customer_renewal_customer (customer_id)")) {
        throw new RuntimeException('Unable to add renewal customer index: ' . $conn->error);
    }

    $vehicleForeignKey = $conn->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'customer_renewals'
          AND CONSTRAINT_NAME = 'fk_customer_renewal_vehicle'
        LIMIT 1");
    if (!$vehicleForeignKey) throw new RuntimeException('Unable to check renewal vehicle constraint: ' . $conn->error);
    if ($vehicleForeignKey->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals
        ADD CONSTRAINT fk_customer_renewal_vehicle
        FOREIGN KEY (vehicle_id) REFERENCES customer_vehicle_details(id)
        ON UPDATE CASCADE ON DELETE CASCADE")) {
        throw new RuntimeException('Unable to add renewal vehicle constraint: ' . $conn->error);
    }

    $colCheck = $conn->query("SHOW COLUMNS FROM customer_renewals LIKE 'safe_custody_date'");
    if ($colCheck && $colCheck->num_rows === 0) {
        $conn->query("ALTER TABLE customer_renewals ADD COLUMN safe_custody_date DATE DEFAULT NULL AFTER last_renewed_date");
    }

    foreach ([
        'assigned_user_id' => 'INT DEFAULT NULL',
        'assigned_by_user_id' => 'INT DEFAULT NULL',
        'assigned_at' => 'DATETIME DEFAULT NULL',
        'followup_assignment_after_id' => 'INT UNSIGNED NOT NULL DEFAULT 0'
    ] as $column => $definition) {
        $assignmentColumn = $conn->query("SHOW COLUMNS FROM customer_renewals LIKE '{$column}'");
        if (!$assignmentColumn) throw new RuntimeException('Unable to check renewal assignment schema: ' . $conn->error);
        if ($assignmentColumn->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals ADD COLUMN {$column} {$definition}")) {
            throw new RuntimeException('Unable to add renewal assignment field: ' . $conn->error);
        }
    }

    $assigneeIndex = $conn->query("SHOW INDEX FROM customer_renewals WHERE Key_name = 'idx_customer_renewal_assignee'");
    if (!$assigneeIndex) throw new RuntimeException('Unable to check renewal assignment index: ' . $conn->error);
    if ($assigneeIndex->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals ADD INDEX idx_customer_renewal_assignee (assigned_user_id)")) {
        throw new RuntimeException('Unable to add renewal assignment index: ' . $conn->error);
    }

    foreach ([
        'fk_customer_renewal_assignee' => 'assigned_user_id',
        'fk_customer_renewal_assigner' => 'assigned_by_user_id'
    ] as $constraint => $column) {
        $foreignKey = $conn->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'customer_renewals'
              AND CONSTRAINT_NAME = '{$constraint}'
            LIMIT 1");
        if (!$foreignKey) throw new RuntimeException('Unable to check renewal assignment constraint: ' . $conn->error);
        if ($foreignKey->num_rows === 0 && !$conn->query("ALTER TABLE customer_renewals
            ADD CONSTRAINT {$constraint}
            FOREIGN KEY ({$column}) REFERENCES users(id)
            ON UPDATE CASCADE ON DELETE SET NULL")) {
            throw new RuntimeException('Unable to add renewal assignment constraint: ' . $conn->error);
        }
    }

    $conn->query("CREATE TABLE IF NOT EXISTS renewal_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        renewal_id INT NOT NULL,
        customer_id INT NOT NULL,
        action_type VARCHAR(50) NOT NULL,
        action_date DATE NOT NULL,
        old_status VARCHAR(50) DEFAULT NULL,
        new_status VARCHAR(50) DEFAULT NULL,
        old_validity_months INT DEFAULT NULL,
        new_validity_months INT DEFAULT NULL,
        old_renewal_date DATE DEFAULT NULL,
        new_renewal_date DATE DEFAULT NULL,
        payment_amount DECIMAL(10,2) DEFAULT 0.00,
        amount_paid DECIMAL(10,2) DEFAULT 0.00,
        amount_pending DECIMAL(10,2) DEFAULT 0.00,
        payment_mode VARCHAR(50) DEFAULT NULL,
        payment_date DATE DEFAULT NULL,
        transaction_id CHAR(6) DEFAULT NULL,
        changed_by INT DEFAULT NULL,
        notes TEXT NULL,
        previous_state_json LONGTEXT DEFAULT NULL,
        result_state_json LONGTEXT DEFAULT NULL,
        undone_at DATETIME DEFAULT NULL,
        undone_by INT DEFAULT NULL,
        undo_reason VARCHAR(500) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    ensureRenewalPaymentTables($conn);
    ensureRenewalVerificationTable($conn);

    $paymentDateCheck = $conn->query("SHOW COLUMNS FROM renewal_history LIKE 'payment_date'");
    if (!$paymentDateCheck) {
        throw new RuntimeException('Unable to check renewal payment date schema: ' . $conn->error);
    }
    if ($paymentDateCheck->num_rows === 0 && !$conn->query("ALTER TABLE renewal_history ADD COLUMN payment_date DATE DEFAULT NULL AFTER payment_mode")) {
        throw new RuntimeException('Unable to add renewal payment date field: ' . $conn->error);
    }
    ensureRenewalHistoryPaymentActionType($conn);
}

function ensureRenewalVerificationTable(mysqli $conn): void {
    $result = $conn->query("CREATE TABLE IF NOT EXISTS renewal_action_verification_requests (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        renewal_id INT NOT NULL,
        request_type ENUM('action', 'delete', 'undo') NOT NULL,
        action_type VARCHAR(50) NOT NULL,
        payload LONGTEXT NOT NULL,
        status ENUM('Pending Verification', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending Verification',
        submitter_user_id INT NOT NULL,
        reviewer_user_id INT DEFAULT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME DEFAULT NULL,
        rejection_reason VARCHAR(500) DEFAULT NULL,
        INDEX idx_renewal_verification_status (status, submitted_at),
        INDEX idx_renewal_verification_renewal (renewal_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$result) {
        throw new RuntimeException('Unable to create renewal verification requests: ' . $conn->error);
    }
}

function submitRenewalVerificationRequest(
    mysqli $conn,
    int $renewalId,
    int $userId,
    string $requestType,
    string $actionType,
    array $payload,
    ?array $auditUser = null
): int {
    if (!in_array($requestType, ['action', 'delete', 'undo'], true)) {
        throw new InvalidArgumentException('Invalid renewal verification request type.');
    }
    $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encodedPayload === false || strlen($encodedPayload) > 2000000) {
        throw new InvalidArgumentException('Renewal verification request is too large or could not be encoded.');
    }

    $conn->begin_transaction();
    try {
        $renewalSql = $auditUser !== null
            ? 'SELECT id, customer_id FROM customer_renewals WHERE id = ? FOR UPDATE'
            : 'SELECT id FROM customer_renewals WHERE id = ? FOR UPDATE';
        $renewalStmt = $conn->prepare($renewalSql);
        if (!$renewalStmt) {
            throw new RuntimeException('Unable to prepare renewal verification lookup.');
        }
        $renewalStmt->bind_param('i', $renewalId);
        if (!$renewalStmt->execute()) {
            $renewalStmt->close();
            throw new RuntimeException('Unable to verify the renewal before submission.');
        }
        $renewal = $renewalStmt->get_result()->fetch_assoc();
        $renewalStmt->close();
        if (!$renewal) {
            throw new RuntimeException('Renewal not found.');
        }

        $pendingStmt = $conn->prepare(
            "SELECT id FROM renewal_action_verification_requests
             WHERE renewal_id = ? AND status = 'Pending Verification'
             LIMIT 1 FOR UPDATE"
        );
        if (!$pendingStmt) {
            throw new RuntimeException('Unable to prepare pending renewal request lookup.');
        }
        $pendingStmt->bind_param('i', $renewalId);
        if (!$pendingStmt->execute()) {
            $pendingStmt->close();
            throw new RuntimeException('Unable to check pending renewal requests.');
        }
        $pendingRequest = $pendingStmt->get_result()->fetch_assoc();
        $pendingStmt->close();
        if ($pendingRequest) {
            throw new RuntimeException(
                'Renewal request #' . (int) $pendingRequest['id'] . ' is already pending Super Admin verification.'
            );
        }

        $insert = $conn->prepare(
            'INSERT INTO renewal_action_verification_requests
                (renewal_id, request_type, action_type, payload, submitter_user_id)
             VALUES (?, ?, ?, ?, ?)'
        );
        if (!$insert) {
            throw new RuntimeException('Unable to prepare renewal verification submission.');
        }
        $insert->bind_param('isssi', $renewalId, $requestType, $actionType, $encodedPayload, $userId);
        if (!$insert->execute()) {
            $insert->close();
            throw new RuntimeException('Unable to submit renewal action for verification.');
        }
        $requestId = (int) $insert->insert_id;
        $insert->close();
        if ($auditUser !== null) {
            $auditPayload = $payload;
            $detailStmt = $conn->prepare(
                'SELECT cr.customer_id, cr.sim_status, cr.validity_months,
                        cr.next_renewal_date, cr.installation_date,
                        c.username AS customer_name,
                        cv.vehicle_no, cv.sim_no_1 AS sim_no, cv.imei_no
                 FROM customer_renewals cr
                 LEFT JOIN customers c ON c.id = cr.customer_id
                 LEFT JOIN customer_vehicle_details cv
                    ON cv.id = cr.vehicle_id AND cv.customer_id = cr.customer_id
                 WHERE cr.id = ?
                 LIMIT 1'
            );
            if (!$detailStmt) {
                throw new RuntimeException('Unable to prepare renewal verification audit details.');
            }
            $detailStmt->bind_param('i', $renewalId);
            if (!$detailStmt->execute()) {
                $error = $detailStmt->error;
                $detailStmt->close();
                throw new RuntimeException('Unable to load renewal verification audit details: ' . $error);
            }
            $details = $detailStmt->get_result()->fetch_assoc();
            $detailStmt->close();
            if (!$details) {
                throw new RuntimeException('Renewal verification audit details were not found.');
            }
            $auditPayload = array_merge($auditPayload, [
                'customer_id' => (int) $details['customer_id'],
                'customer_name' => (string) ($details['customer_name'] ?? ''),
                'vehicle_no' => (string) ($details['vehicle_no'] ?? ''),
                'sim_no' => (string) ($details['sim_no'] ?? ''),
                'imei_no' => (string) ($details['imei_no'] ?? ''),
                'current_sim_status' => (string) ($details['sim_status'] ?? ''),
                'current_validity_months' => (int) ($details['validity_months'] ?? 0),
                'current_next_renewal_date' => (string) ($details['next_renewal_date'] ?? ''),
                'current_installation_date' => (string) ($details['installation_date'] ?? '')
            ]);
            $totalAmount = is_numeric($auditPayload['payment_amount'] ?? null)
                ? (float) $auditPayload['payment_amount']
                : 0;
            $amountPaid = is_numeric($auditPayload['amount_paid'] ?? null)
                ? (float) $auditPayload['amount_paid']
                : 0;
            $auditPayload['amount_pending'] = max(0, $totalAmount - $amountPaid);
            writeAuditSnapshot(
                $conn,
                (int) $renewal['customer_id'],
                'Renewal Verification',
                'Verification Submitted',
                null,
                auditSanitize($auditPayload),
                $auditUser
            );
        }
        $conn->commit();
        return $requestId;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function approveRenewalVerificationRequest(mysqli $conn, int $requestId, int $reviewerId): void {
    $stmt = $conn->prepare(
        "UPDATE renewal_action_verification_requests
         SET status = 'Approved', reviewer_user_id = ?, decided_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = 'Pending Verification'"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare renewal verification approval.');
    }
    $stmt->bind_param('ii', $reviewerId, $requestId);
    if (!$stmt->execute() || $stmt->affected_rows !== 1) {
        $stmt->close();
        throw new RuntimeException('This renewal request is no longer pending verification.');
    }
    $stmt->close();
}

function renewalSettings($conn) {
    ensureRenewalTables($conn);
    $result = $conn->query(
        'SELECT expired_to_safe_days, safe_to_deactive_days,
                dealer_expired_to_safe_days, dealer_safe_to_deactive_days
         FROM renewal_settings
         ORDER BY id DESC
         LIMIT 1'
    );
    $row = $result ? $result->fetch_assoc() : [];
    $expired = (int)($row['expired_to_safe_days'] ?? 10);
    $safe = (int)($row['safe_to_deactive_days'] ?? 10);
    return [
        'expired_to_safe_days' => $expired >= 0 ? $expired : 10,
        'safe_to_deactive_days' => $safe >= 0 ? $safe : 10,
        'dealer_expired_to_safe_days' => max(0, (int)($row['dealer_expired_to_safe_days'] ?? 10)),
        'dealer_safe_to_deactive_days' => max(0, (int)($row['dealer_safe_to_deactive_days'] ?? 10))
    ];
}

function renewalBind($stmt, $types, $values) {
    if ($types === '') return;
    $bindings = [$types];
    foreach ($values as $key => $value) $bindings[] = &$values[$key];
    call_user_func_array([$stmt, 'bind_param'], $bindings);
}

function renewalUpdatedDateExpression() {
    return "(SELECT DATE(MAX(rh.created_at))
        FROM renewal_history rh
        WHERE rh.renewal_id = cr.id
          AND rh.action_type <> 'Renewal Payment')";
}

function renewalListFilters($filters, $assigneeId = null) {
    $where = [];
    $params = [];
    $types = '';
    $search = trim((string)($filters['search'] ?? ''));
    if ($search !== '') {
        $where[] = '(c.username LIKE ? OR c.primary_mobile_no LIKE ? OR c.secondary_mobile_no LIKE ? OR cv.vehicle_no LIKE ? OR cv.imei_no LIKE ? OR cv.sim_no_1 LIKE ? OR cv.sim_no_2 LIKE ? OR dt.device_type LIKE ?)';
        $like = "%$search%";
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
        $types .= 'ssssssss';
    }
    if (!empty($filters['status'])) {
        $where[] = 'cr.sim_status = ?';
        $params[] = $filters['status'];
        $types .= 's';
    }
    if (!empty($filters['customer_id'])) {
        $where[] = 'c.id = ?';
        $params[] = (int) $filters['customer_id'];
        $types .= 'i';
    }
    if (isset($filters['validity']) && $filters['validity'] !== '') {
        $where[] = 'cr.validity_months = ?';
        $params[] = (int)$filters['validity'];
        $types .= 'i';
    }
    if (!empty($filters['date'])) {
        $where[] = 'ci.installation_date = ?';
        $params[] = $filters['date'];
        $types .= 's';
    }
    if (!empty($filters['date_from'])) {
        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'Renewed') {
            $where[] = 'cr.last_renewed_date >= ?';
        } elseif ($status === 'Expired') {
            $where[] = 'cr.next_renewal_date >= ?';
        } elseif ($status === 'Deactive') {
            $where[] = 'EXISTS (
                SELECT 1 FROM renewal_history rh
                WHERE rh.renewal_id = cr.id
                  AND rh.action_type = "Deactivate SIM"
                  AND rh.action_date >= ?
            )';
        } elseif ($status === 'Safe Custody') {
            $where[] = 'cr.safe_custody_date >= ?';
        } else {
            $where[] = 'cr.next_renewal_date >= ?';
        }
        $params[] = $filters['date_from'];
        $types .= 's';
    }
    if (!empty($filters['date_to'])) {
        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'Renewed') {
            $where[] = 'cr.last_renewed_date <= ?';
        } elseif ($status === 'Expired') {
            $where[] = 'cr.next_renewal_date <= ?';
        } elseif ($status === 'Deactive') {
            $where[] = 'EXISTS (
                SELECT 1 FROM renewal_history rh
                WHERE rh.renewal_id = cr.id
                  AND rh.action_type = "Deactivate SIM"
                  AND rh.action_date <= ?
            )';
        } elseif ($status === 'Safe Custody') {
            $where[] = 'cr.safe_custody_date <= ?';
        } else {
            $where[] = 'cr.next_renewal_date <= ?';
        }
        $params[] = $filters['date_to'];
        $types .= 's';
    }
    if (!empty($filters['updated_date_from'])) {
        $where[] = renewalUpdatedDateExpression() . ' >= ?';
        $params[] = $filters['updated_date_from'];
        $types .= 's';
    }
    if (!empty($filters['updated_date_to'])) {
        $where[] = renewalUpdatedDateExpression() . ' <= ?';
        $params[] = $filters['updated_date_to'];
        $types .= 's';
    }
    if ($assigneeId !== null) {
        $where[] = 'cr.assigned_user_id = ?';
        $params[] = (int) $assigneeId;
        $types .= 'i';
    }

    return [
        'condition' => $where ? ' WHERE ' . implode(' AND ', $where) : '',
        'params' => $params,
        'types' => $types
    ];
}

function renewalEmployeeAssigneeId($conn) {
    $user = authenticate();
    $userId = (int) ($user['user_id'] ?? 0);
    return renewalEmployeeAssigneeIdForUser($conn, $userId);
}

function renewalListAssigneeId($conn, $filters) {
    $assigneeId = renewalEmployeeAssigneeId($conn);
    if ($assigneeId !== null) {
        return $assigneeId;
    }

    $requestedAssigneeId = trim((string) ($filters['assigned_user_id'] ?? ''));
    if ($requestedAssigneeId === '') {
        return null;
    }
    $validatedAssigneeId = filter_var($requestedAssigneeId, FILTER_VALIDATE_INT);
    if ($validatedAssigneeId === false || $validatedAssigneeId <= 0) {
        sendResponse(false, 'Invalid assigned user filter.', [], [], 400);
    }
    return $validatedAssigneeId;
}

function requireRenewalAssignmentAccess($conn, $renewalId, $user = null) {
    $user = $user ?: authenticate();
    $userId = (int) ($user['user_id'] ?? 0);
    $assigneeId = renewalEmployeeAssigneeIdForUser($conn, $userId);
    if ($assigneeId === null) return;

    $stmt = $conn->prepare('SELECT assigned_user_id FROM customer_renewals WHERE id = ? LIMIT 1');
    if (!$stmt) {
        sendResponse(false, 'Unable to validate renewal assignment: ' . $conn->error, [], [], 500);
    }
    $stmt->bind_param('i', $renewalId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        sendResponse(false, 'Unable to validate renewal assignment: ' . $error, [], [], 500);
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row || (int) ($row['assigned_user_id'] ?? 0) !== $assigneeId) {
        sendResponse(false, 'Renewal not found.', [], [], 404);
    }
}

function renewalEmployeeAssigneeIdForUser($conn, $userId) {
    if ($userId <= 0) {
        sendResponse(false, 'Invalid authenticated user.', [], [], 401);
    }
    $stmt = $conn->prepare(
        'SELECT LOWER(TRIM(COALESCE(NULLIF(r.role_name, \'\'), u.role, \'\'))) AS role_name
         FROM users u
         LEFT JOIN roles r ON r.id = u.role_id
         WHERE u.id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        sendResponse(false, 'Unable to validate renewal access: ' . $conn->error, [], [], 500);
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        sendResponse(false, 'Unable to validate renewal access: ' . $error, [], [], 500);
    }
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        sendResponse(false, 'Authenticated user was not found.', [], [], 401);
    }
    return isSuperAdminUser(null, $row['role_name']) ? null : $userId;
}

function renewalAddCalendarMonths(string $dateValue, int $months): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$date
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $dateValue
        || $months <= 0) {
        throw new InvalidArgumentException('A valid date and positive validity are required to calculate the next renewal date.');
    }

    $targetMonth = ((int) $date->format('n') - 1) + $months;
    $year = (int) $date->format('Y') + intdiv($targetMonth, 12);
    $month = ($targetMonth % 12) + 1;
    $daysInTargetMonth = (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');
    $day = min((int) $date->format('j'), $daysInTargetMonth);

    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

function renewalInitialize($conn, $settings) {
    ensureRenewalTables($conn);
    $expiredDays = (int)($settings['expired_to_safe_days'] ?? 10);
    $deactiveDays = (int)($settings['safe_to_deactive_days'] ?? 10);
    if ($expiredDays <= 0) $expiredDays = 10;
    if ($deactiveDays <= 0) $deactiveDays = 10;

    $sql = "INSERT INTO customer_renewals
        (customer_id, vehicle_id, installation_date, next_renewal_date, validity_months, sim_status, expired_to_safe_days, safe_to_deactive_days)
        SELECT c.id, cv.id, ci.installation_date,
            DATE_ADD(ci.installation_date, INTERVAL cv.validity_months MONTH),
            cv.validity_months, 'Active', ?, ?
        FROM customers c
        INNER JOIN customer_vehicle_details cv ON cv.customer_id = c.id
        INNER JOIN customer_installations ci
            ON ci.vehicle_id = cv.id
           AND ci.customer_id = c.id
        WHERE cv.validity_months > 0
          AND ci.installation_date IS NOT NULL
          AND ci.installation_date != '0000-00-00'
          AND NOT EXISTS (
              SELECT 1 FROM customer_renewals cr
              WHERE cr.vehicle_id = cv.id
          )";
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new RuntimeException('Unable to prepare vehicle-level renewal initialization: ' . $conn->error);
    $stmt->bind_param('ii', $expiredDays, $deactiveDays);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to initialize vehicle-level renewal records: ' . $error);
    }
    $stmt->close();
}

function renewalCountQuery() {
    return "SELECT COUNT(*) AS total
        FROM customer_renewals cr
        INNER JOIN customers c ON c.id = cr.customer_id
        INNER JOIN customer_vehicle_details cv ON cv.id = cr.vehicle_id AND cv.customer_id = c.id
        LEFT JOIN device_types dt ON dt.id = cv.device_model_id
        LEFT JOIN customer_installations ci ON ci.vehicle_id = cv.id AND ci.customer_id = c.id";
}

function renewalRowQuery($conn) {
    $updatedDateExpression = renewalUpdatedDateExpression();
    $undoSchemaReady = renewalUndoSchemaReady($conn);
    $paymentUndoFilter = $undoSchemaReady ? 'AND undone_at IS NULL' : '';
    $undoHistorySelect = $undoSchemaReady
        ? "undo_candidate.id AS undo_history_id,"
        : 'NULL AS undo_history_id,';
    $undoHistoryJoin = $undoSchemaReady
        ? "LEFT JOIN renewal_history undo_candidate ON undo_candidate.id = (
            SELECT candidate.id
            FROM renewal_history candidate
            WHERE candidate.renewal_id = cr.id
              AND candidate.action_type IN ('Renew SIM', 'Reactivate SIM')
              AND candidate.previous_state_json IS NOT NULL
              AND candidate.result_state_json IS NOT NULL
              AND candidate.undone_at IS NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM renewal_history later
                  WHERE later.renewal_id = cr.id
                    AND later.id > candidate.id
                    AND NOT (
                        later.action_type = 'Renewal Payment'
                        AND later.source_history_id = candidate.id
                    )
              )
            ORDER BY candidate.id DESC
            LIMIT 1
        )"
        : '';
    return "SELECT cr.*, COALESCE(cr.last_renewed_date, (SELECT MAX(rh.action_date) FROM renewal_history rh WHERE rh.renewal_id = cr.id AND rh.action_type IN ('Renew SIM', 'Reactivate SIM'))) AS last_renewed_date, (SELECT MAX(rh.action_date) FROM renewal_history rh WHERE rh.renewal_id = cr.id AND rh.action_type = 'Reactivate SIM') AS reactivation_date, $undoHistorySelect COALESCE(NULLIF(TRIM(renewal_assignee.employee_name), ''), renewal_assignee.username) AS assigned_employee, c.id AS customer_record_id, c.platform_id, c.status AS customer_status, c.username, c.primary_mobile_no, c.secondary_mobile_no, c.email, c.location, c.pincode,
        p.platform_name, cv.id AS vehicle_record_id, cv.vehicle_type_id, cv.device_model_id, cv.device_id, cv.sim_id_1, cv.sim_id_2,
        cv.vehicle_no, $updatedDateExpression AS updated_date, cv.is_relay, cv.is_mines, cv.imei_no, cv.sim_no_1, cv.sim_no_2, cv.validity_months AS vehicle_validity_months,
        (SELECT sv.id FROM sim_validities sv WHERE sv.months = cv.validity_months LIMIT 1) AS validity_id,
        COALESCE(payment_summary.total_payment_amount, 0) AS total_payment_amount,
        COALESCE(payment_summary.total_amount_paid, 0) AS total_amount_paid,
        COALESCE(payment_summary.total_amount_pending, 0) AS total_amount_pending,
        CASE
            WHEN payment_summary.renewal_id IS NULL THEN NULL
            WHEN payment_summary.total_payment_amount <= 0 THEN 'Not Paid'
            WHEN payment_summary.total_amount_pending <= 0 THEN 'Paid'
            WHEN payment_summary.total_amount_paid > 0 THEN 'Partially Paid'
            ELSE 'Not Paid'
        END AS payment_status,
        dt.device_type AS device_model, vt.vehicle_type, ci.id AS installation_record_id,
        ci.installation_person_id, ci.lead_closure_id, ci.lead_closure_by_user_id, ci.installation_date,
        ci.installation_person_type,
        COALESCE(NULLIF(TRIM(closure_user.employee_name), ''), NULLIF(TRIM(closure_user.username), ''), lc.lead_closure_name) AS lead_closure,
        CASE WHEN ci.installation_person_type = 'Dealer' THEN d.dealer_name ELSE t.technician_name END AS installation_person
        FROM customer_renewals cr
        INNER JOIN customers c ON c.id = cr.customer_id
        LEFT JOIN platforms p ON p.id = c.platform_id
        INNER JOIN customer_vehicle_details cv ON cv.id = cr.vehicle_id AND cv.customer_id = c.id
        LEFT JOIN users renewal_assignee ON renewal_assignee.id = cr.assigned_user_id
        LEFT JOIN device_types dt ON dt.id = cv.device_model_id
        LEFT JOIN vehicle_types vt ON vt.id = cv.vehicle_type_id
        LEFT JOIN customer_installations ci ON ci.vehicle_id = cv.id AND ci.customer_id = c.id
        LEFT JOIN technicians t ON t.id = ci.installation_person_id AND ci.installation_person_type = 'Technician'
        LEFT JOIN dealers d ON d.id = ci.installation_person_id AND ci.installation_person_type = 'Dealer'
        LEFT JOIN lead_closures lc ON lc.id = ci.lead_closure_id
        LEFT JOIN users closure_user ON closure_user.id = ci.lead_closure_by_user_id
        LEFT JOIN (
            SELECT renewal_id,
                   SUM(payment_amount) AS total_payment_amount,
                   SUM(amount_paid) AS total_amount_paid,
                   SUM(amount_pending) AS total_amount_pending
            FROM renewal_history
            WHERE action_type IN ('Renew SIM', 'Reactivate SIM')
              $paymentUndoFilter
            GROUP BY renewal_id
        ) payment_summary ON payment_summary.renewal_id = cr.id
        $undoHistoryJoin";
}

function renewalHistoryInsert($conn, $row, $action, $userId, $newStatus, $newValidity, $newDate, $payment = [], $notes = null, $actionDate = null, $previousState = null, $resultState = null) {
    $amount = (float)($payment['payment_amount'] ?? 0);
    $paid = (float)($payment['amount_paid'] ?? 0);
    $pending = (float)($payment['amount_pending'] ?? 0);
    $mode = $payment['payment_mode'] ?? null;
    $paymentDate = $payment['payment_date'] ?? null;
    $transaction = normalizeTransactionId($payment['transaction_id'] ?? '');
    $transaction = $transaction !== '' ? $transaction : null;
    $actionDate = $actionDate ?: date('Y-m-d');
    if ($previousState !== null || $resultState !== null) {
        requireRenewalUndoSchema($conn);
        $previousStateJson = $previousState === null ? null : encodeRenewalUndoState($previousState);
        $resultStateJson = $resultState === null ? null : encodeRenewalUndoState($resultState);
        $stmt = $conn->prepare('INSERT INTO renewal_history (renewal_id, customer_id, action_type, action_date, old_status, new_status, old_validity_months, new_validity_months, old_renewal_date, new_renewal_date, payment_amount, amount_paid, amount_pending, payment_mode, payment_date, transaction_id, changed_by, notes, previous_state_json, result_state_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('iissssiissdddsssisss', $row['id'], $row['customer_id'], $action, $actionDate, $row['sim_status'], $newStatus, $row['validity_months'], $newValidity, $row['next_renewal_date'], $newDate, $amount, $paid, $pending, $mode, $paymentDate, $transaction, $userId, $notes, $previousStateJson, $resultStateJson);
    } else {
        $stmt = $conn->prepare('INSERT INTO renewal_history (renewal_id, customer_id, action_type, action_date, old_status, new_status, old_validity_months, new_validity_months, old_renewal_date, new_renewal_date, payment_amount, amount_paid, amount_pending, payment_mode, payment_date, transaction_id, changed_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('iissssiissdddsssis', $row['id'], $row['customer_id'], $action, $actionDate, $row['sim_status'], $newStatus, $row['validity_months'], $newValidity, $row['next_renewal_date'], $newDate, $amount, $paid, $pending, $mode, $paymentDate, $transaction, $userId, $notes);
    }
    $success = $stmt->execute();
    $historyId = $success ? (string) $stmt->insert_id : '';
    if ($success) {
        reserveTransactionId($conn, (string) ($transaction ?? ''), 'renewal_history', $historyId);
    }
    $stmt->close();
    return $success ? $historyId : false;
}

function renewalLifecycle($conn, $settings = []) {
    ensureRenewalTables($conn);
    $today = date('Y-m-d');

    if (empty($settings)) {
        $settings = renewalSettings($conn);
    }

    $defaultExpiredDays = max(0, (int)($settings['expired_to_safe_days'] ?? 10));
    $defaultDeactiveDays = max(0, (int)($settings['safe_to_deactive_days'] ?? 10));

    $result = $conn->query("SELECT * FROM customer_renewals");
    if (!$result) return;

    while ($row = $result->fetch_assoc()) {
        $renewalId = (int)$row['id'];
        $currentStatus = $row['sim_status'];
        $nextRenewalDate = $row['next_renewal_date'];

        if (!$nextRenewalDate || $nextRenewalDate === '0000-00-00') {
            continue;
        }

        $expiredToSafeDays = (int)($row['expired_to_safe_days'] ?? 0);
        if ($expiredToSafeDays <= 0) {
            $expiredToSafeDays = $defaultExpiredDays;
        }

        $safeToDeactiveDays = (int)($row['safe_to_deactive_days'] ?? 0);
        if ($safeToDeactiveDays <= 0) {
            $safeToDeactiveDays = $defaultDeactiveDays;
        }

        $isManualDeactivate = false;
        $isManualSafeCustody = false;
        $isManualRenew = false;
        $manualSafeCustodyDate = null;

        $histStmt = $conn->prepare("SELECT action_type, action_date FROM renewal_history WHERE renewal_id = ? AND action_type IN ('Deactivate SIM', 'Safe Custody', 'Renew SIM', 'Reactivate SIM') ORDER BY id DESC LIMIT 1");
        if ($histStmt) {
            $histStmt->bind_param('i', $renewalId);
            $histStmt->execute();
            $histRes = $histStmt->get_result()->fetch_assoc();
            $histStmt->close();

            if ($histRes) {
                if ($histRes['action_type'] === 'Renew SIM') {
                    $isManualRenew = true;
                } elseif ($histRes['action_type'] === 'Deactivate SIM') {
                    $isManualDeactivate = true;
                } elseif ($histRes['action_type'] === 'Safe Custody') {
                    $isManualSafeCustody = true;
                    $manualSafeCustodyDate = $histRes['action_date'];
                }
            }
        }

        if ($currentStatus === 'Deactive' && $isManualDeactivate) {
            continue;
        }

        if ($currentStatus === 'Renewed') {
            if ($today < $nextRenewalDate) {
                continue;
            }
        }

        $targetSafeDate = date('Y-m-d', strtotime($nextRenewalDate . ' +' . $expiredToSafeDays . ' days'));

        $calculatedStatus = 'Active';
        $newSafeCustodyDate = $row['safe_custody_date'];

        if ($today >= $nextRenewalDate) {
            if ($today >= $targetSafeDate || $isManualSafeCustody) {
                $effectiveSafeCustodyDate = $row['safe_custody_date'] ?: ($manualSafeCustodyDate ?: $targetSafeDate);
                $newSafeCustodyDate = $effectiveSafeCustodyDate;

                $targetDeactiveDate = date('Y-m-d', strtotime($effectiveSafeCustodyDate . ' +' . ($safeToDeactiveDays + 1) . ' days'));

                if ($today >= $targetDeactiveDate) {
                    $calculatedStatus = 'Deactive';
                } else {
                    $calculatedStatus = 'Safe Custody';
                }
            } else {
                $calculatedStatus = 'Expired';
                $newSafeCustodyDate = null;
            }
        } else {
            if ($isManualSafeCustody || ($currentStatus === 'Safe Custody' && $manualSafeCustodyDate)) {
                $effectiveSafeCustodyDate = $row['safe_custody_date'] ?: ($manualSafeCustodyDate ?: $today);
                $newSafeCustodyDate = $effectiveSafeCustodyDate;

                $targetDeactiveDate = date('Y-m-d', strtotime($effectiveSafeCustodyDate . ' +' . ($safeToDeactiveDays + 1) . ' days'));

                if ($today >= $targetDeactiveDate) {
                    $calculatedStatus = 'Deactive';
                } else {
                    $calculatedStatus = 'Safe Custody';
                }
            } else {
                $calculatedStatus = $isManualRenew || $currentStatus === 'Renewed'
                    ? 'Renewed'
                    : 'Active';
                $newSafeCustodyDate = null;
            }
        }

        if ($calculatedStatus !== $currentStatus) {
            $action = 'Auto ' . $calculatedStatus;

            $conn->begin_transaction();
            $lock = $conn->prepare('SELECT * FROM customer_renewals WHERE id = ? FOR UPDATE');
            $lock->bind_param('i', $renewalId);
            $lock->execute();
            $current = $lock->get_result()->fetch_assoc();
            $lock->close();

            if ($current && $current['sim_status'] === $currentStatus) {
                $update = $conn->prepare('UPDATE customer_renewals SET sim_status = ?, expired_to_safe_days = ?, safe_to_deactive_days = ?, safe_custody_date = ? WHERE id = ?');
                $update->bind_param('siisi', $calculatedStatus, $expiredToSafeDays, $safeToDeactiveDays, $newSafeCustodyDate, $renewalId);
                $update->execute();
                $update->close();

                if (!renewalHistoryInsert($conn, $current, $action, null, $calculatedStatus, $current['validity_months'], $current['next_renewal_date'])) {
                    $conn->rollback();
                    continue;
                }
            }
            $conn->commit();
        } else {
            if ((int)($row['expired_to_safe_days'] ?? 0) <= 0 || (int)($row['safe_to_deactive_days'] ?? 0) <= 0) {
                $updateSettings = $conn->prepare('UPDATE customer_renewals SET expired_to_safe_days = ?, safe_to_deactive_days = ? WHERE id = ?');
                $updateSettings->bind_param('iii', $expiredToSafeDays, $safeToDeactiveDays, $renewalId);
                $updateSettings->execute();
                $updateSettings->close();
            }
        }
    }
}
