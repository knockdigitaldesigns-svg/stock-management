<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../utils/response.php';
require_once __DIR__ . '/../utils/attendance.php';
require_once __DIR__ . '/../utils/account_impersonation.php';

define('SESSION_INACTIVITY_TIMEOUT_SECONDS', 900);

function generateJWT($payload, $secret) {
    $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(json_encode($payload)));
    $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $secret, true);
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));

    return $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
}

function verifyJWT($jwt, $secret) {
    $tokenParts = explode('.', $jwt);
    if (count($tokenParts) != 3) {
        return false;
    }

    $header = base64_decode(str_replace(['-', '_'], ['+', '/'], $tokenParts[0]));
    $payload = base64_decode(str_replace(['-', '_'], ['+', '/'], $tokenParts[1]));
    $signatureProvided = $tokenParts[2];

    $base64UrlHeader = $tokenParts[0];
    $base64UrlPayload = $tokenParts[1];
    $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, $secret, true);
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));

    if ($base64UrlSignature === $signatureProvided) {
        return json_decode($payload, true);
    }

    return false;
}

function getCurrentUserFromToken() {
    $headers = function_exists('apache_request_headers') ? apache_request_headers() : [];
    $authHeader = isset($headers['Authorization']) ? $headers['Authorization'] : '';
    if (!$authHeader) {
        $authHeader = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    }

    if (!$authHeader) {
        return null;
    }

    if (!preg_match('/Bearer\s+(\S+)/', $authHeader, $matches)) {
        return null;
    }

    $payload = verifyJWT($matches[1], 'your_super_secret_key_12345');
    if (!$payload) {
        return null;
    }

    if (isset($payload['exp']) && $payload['exp'] < time()) {
        return null;
    }

    return $payload;
}

function authenticate() {
    $payload = getCurrentUserFromToken();
    if (!$payload) {
        sendResponse(false, 'Invalid or expired token', [], [], 401);
    }

    $userId = (int) ($payload['user_id'] ?? 0);
    $sessionId = (string) ($payload['sid'] ?? '');
    if (!$userId || $sessionId === '') {
        sendResponse(false, 'Your session is no longer valid.', [], [], 401);
    }

    $conn = (new Database())->getConnection();
    if (!$conn) {
        sendResponse(false, 'Unable to validate user session.', [], [], 500);
    }

    $legacyTimeout = SESSION_INACTIVITY_TIMEOUT_SECONDS;
    $stmt = $conn->prepare(
        'SELECT u.active_session_id,
                UNIX_TIMESTAMP(u.active_session_created_at) AS active_session_last_activity_at,
                u.active_session_expires_at,
                COALESCE(a.inactivity_timeout_seconds, ?) AS inactivity_timeout_seconds
         FROM users u
         LEFT JOIN attendance_sessions a ON BINARY a.session_id = BINARY u.active_session_id
         WHERE u.id = ?
         LIMIT 1'
    );
    if (!$stmt) {
        $conn->close();
        sendResponse(false, 'Unable to validate user session.', [], [], 500);
    }
    $stmt->bind_param('ii', $legacyTimeout, $userId);
    $stmt->execute();
    $activeSession = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $activeSessionId = (string) ($activeSession['active_session_id'] ?? '');
    $lastActivityAt = (int) ($activeSession['active_session_last_activity_at'] ?? 0);
    $activeSessionExpiresAt = (int) ($activeSession['active_session_expires_at'] ?? 0);
    $timeoutSeconds = max(1, (int) ($activeSession['inactivity_timeout_seconds'] ?? SESSION_INACTIVITY_TIMEOUT_SECONDS));
    $sessionMatches = $activeSessionId !== '' && hash_equals($activeSessionId, $sessionId);
    $currentTime = time();
    $sessionExpired = $activeSessionExpiresAt <= $currentTime
        || $lastActivityAt <= $currentTime - $timeoutSeconds;
    if (!$sessionMatches || $sessionExpired) {
        if ($sessionMatches && $sessionExpired) {
            $lastActivityCutoff = $currentTime - $timeoutSeconds;
            $actualLogoutAt = $lastActivityAt > 0
                ? min($currentTime, $lastActivityAt + $timeoutSeconds)
                : min($currentTime, $activeSessionExpiresAt > 0 ? $activeSessionExpiresAt : $currentTime);
            try {
                $conn->begin_transaction();
                $lockSession = $conn->prepare('SELECT active_session_id FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
                if (!$lockSession) {
                    throw new RuntimeException('Unable to prepare expired session lock: ' . $conn->error);
                }
                $lockSession->bind_param('i', $userId);
                if (!$lockSession->execute()) {
                    $error = $lockSession->error;
                    $lockSession->close();
                    throw new RuntimeException('Unable to lock expired session: ' . $error);
                }
                $lockedSession = $lockSession->get_result()->fetch_assoc();
                $lockSession->close();
                if (hash_equals((string) ($lockedSession['active_session_id'] ?? ''), $sessionId)) {
                    closeAttendanceSession($conn, $sessionId, $actualLogoutAt, 'Auto');
                }
                if (isSuperAdminUser(null, (string) ($payload['role'] ?? ''))) {
                    accountImpersonationEnd($conn, $userId, $sessionId, 'session_expired');
                }
                $clearSession = $conn->prepare(
                    'UPDATE users
                     SET active_session_id = NULL, active_session_created_at = NULL, active_session_expires_at = NULL
                     WHERE id = ? AND active_session_id = ?
                       AND (active_session_expires_at IS NULL OR active_session_expires_at <= ?
                            OR active_session_created_at IS NULL
                            OR UNIX_TIMESTAMP(active_session_created_at) <= ?)'
                );
                if (!$clearSession) {
                    throw new RuntimeException('Unable to prepare expired session cleanup: ' . $conn->error);
                }
                $clearSession->bind_param('isii', $userId, $sessionId, $currentTime, $lastActivityCutoff);
                if (!$clearSession->execute()) {
                    $error = $clearSession->error;
                    $clearSession->close();
                    throw new RuntimeException('Unable to clear expired session: ' . $error);
                }
                $clearSession->close();
                $conn->commit();
            } catch (Throwable $error) {
                $conn->rollback();
                error_log('Unable to close expired attendance session: ' . $error->getMessage());
                $conn->close();
                sendResponse(false, 'Unable to close expired session.', [], [], 500);
            }
        } elseif (isSuperAdminUser(null, (string) ($payload['role'] ?? ''))) {
            try {
                accountImpersonationEnd($conn, $userId, $sessionId, 'session_invalidated');
            } catch (Throwable $error) {
                error_log('Unable to close invalidated account-switch context: ' . $error->getMessage());
            }
        }
        $conn->close();
        $message = $sessionMatches && $sessionExpired
            ? 'Session expired due to inactivity.'
            : 'Your session is no longer valid.';
        sendResponse(false, $message, [], [], 401);
    }

    $mayImpersonate = isSuperAdminUser(null, (string) ($payload['role'] ?? ''));
    $payload['auth_user_id'] = $userId;
    $payload['auth_username'] = (string) ($payload['username'] ?? 'Unknown user');
    $payload['impersonating'] = false;
    if ($mayImpersonate) {
        try {
            $switch = accountImpersonationFindActive($conn, $userId, $sessionId);
            if ($switch) {
                $actor = accountImpersonationLoadUser($conn, $userId);
                $representedUserId = (int) $switch['represented_user_id'];
                $represented = accountImpersonationLoadUser($conn, $representedUserId);
                $actorIsAuthorized = $actor
                    && strtolower(trim((string) ($actor['status'] ?? 'active'))) === 'active'
                    && strtolower(trim((string) ($actor['role_status'] ?? 'active'))) === 'active'
                    && accountImpersonationIsSuperAdminRole((string) ($actor['role_name'] ?? ''));
                if (!$actorIsAuthorized || !$represented || !accountImpersonationUserIsEligible($represented)) {
                    accountImpersonationEnd($conn, $userId, $sessionId, 'account_ineligible');
                    $conn->close();
                    sendResponse(false, 'The switched account is no longer eligible. Return to your Super Admin account.', [], [], 403);
                }
                $payload['user_id'] = $representedUserId;
                $payload['username'] = (string) $represented['username'];
                $payload['role'] = (string) $represented['role_name'];
                $payload['role_name'] = (string) $represented['role_name'];
                $payload['role_id'] = (int) ($represented['role_id'] ?? 0);
                $payload['employee_name'] = (string) ($represented['employee_name'] ?: $represented['username']);
                $payload['impersonating'] = true;
                $payload['acting_user_id'] = $userId;
                $payload['represented_user_id'] = $representedUserId;
                $payload['auth_username'] = (string) $actor['username'];
                $payload['switch_started_at'] = (string) $switch['started_at'];
            }
        } catch (Throwable $error) {
            error_log('Unable to validate account-switch context: ' . $error->getMessage());
            $conn->close();
            sendResponse(false, 'Unable to validate account context.', [], [], 500);
        }
    }

    $conn->close();
    return $payload;
}

function isSuperAdminUser($userId = null, $roleName = null) {
    $roleNames = [];
    if ($userId !== null) {
        $conn = (new Database())->getConnection();
        if (!$conn) {
            return false;
        }

        $stmt = $conn->prepare('SELECT u.role, r.role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();
        $conn->close();
        if ($row) {
            $effectiveRole = trim((string) ($row['role_name'] ?? ''));
            if ($effectiveRole === '') {
                $effectiveRole = (string) ($row['role'] ?? '');
            }
            $roleNames = [$effectiveRole];
        }
    } elseif ($roleName !== null) {
        $roleNames[] = $roleName;
    }

    foreach ($roleNames as $candidate) {
        $normalized = strtolower(trim((string) $candidate));
        $normalized = preg_replace('/[^a-z0-9]/', '', $normalized);
        if ($normalized === 'superadmin') {
            return true;
        }
    }

    return false;
}

function ensurePermissionDefinitions($permissionKeys = []) {
    if (empty($permissionKeys)) {
        return;
    }

    $conn = (new Database())->getConnection();
    if (!$conn) {
        return;
    }

    $definitions = [
        'dashboard.view' => ['permission_name' => 'Dashboard View', 'module' => 'dashboard', 'action' => 'VIEW'],
        'devices.view' => ['permission_name' => 'Device Maintenance View', 'module' => 'devices', 'action' => 'VIEW'],
        'devices.add' => ['permission_name' => 'Device Maintenance Add', 'module' => 'devices', 'action' => 'ADD'],
        'devices.edit' => ['permission_name' => 'Device Maintenance Edit', 'module' => 'devices', 'action' => 'EDIT'],
        'devices.delete' => ['permission_name' => 'Device Maintenance Delete', 'module' => 'devices', 'action' => 'DELETE'],
        'devices.delete_advanced' => ['permission_name' => 'Device Maintenance Advanced Delete', 'module' => 'devices', 'action' => 'DELETE_ADVANCED'],
        'devices.export' => ['permission_name' => 'Device Maintenance Export', 'module' => 'devices', 'action' => 'EXPORT'],
        'sims.view' => ['permission_name' => 'SIM Maintenance View', 'module' => 'sims', 'action' => 'VIEW'],
        'sims.add' => ['permission_name' => 'SIM Maintenance Add', 'module' => 'sims', 'action' => 'ADD'],
        'sims.edit' => ['permission_name' => 'SIM Maintenance Edit', 'module' => 'sims', 'action' => 'EDIT'],
        'sims.delete' => ['permission_name' => 'SIM Maintenance Delete', 'module' => 'sims', 'action' => 'DELETE'],
        'sims.delete_advanced' => ['permission_name' => 'SIM Maintenance Advanced Delete', 'module' => 'sims', 'action' => 'DELETE_ADVANCED'],
        'sims.export' => ['permission_name' => 'SIM Maintenance Export', 'module' => 'sims', 'action' => 'EXPORT'],
        'inward_reports.view' => ['permission_name' => 'Inward Reports View', 'module' => 'inward_reports', 'action' => 'VIEW'],
        'inward_reports.export' => ['permission_name' => 'Inward Reports Export', 'module' => 'inward_reports', 'action' => 'EXPORT'],
        'dealers.view' => ['permission_name' => 'Dealer View', 'module' => 'dealers', 'action' => 'VIEW'],
        'dealers.add' => ['permission_name' => 'Dealer Add', 'module' => 'dealers', 'action' => 'ADD'],
        'dealers.edit' => ['permission_name' => 'Dealer Edit', 'module' => 'dealers', 'action' => 'EDIT'],
        'dealers.delete' => ['permission_name' => 'Dealer Delete', 'module' => 'dealers', 'action' => 'DELETE'],
        'dealer_sim_activation.view' => ['permission_name' => 'Dealer SIM Activation View', 'module' => 'dealer_sim_activation', 'action' => 'VIEW'],
        'dealer_sim_activation.edit' => ['permission_name' => 'Dealer SIM Activation Edit', 'module' => 'dealer_sim_activation', 'action' => 'EDIT'],
        'dealer_sim_activation.edit_activated' => ['permission_name' => 'Dealer SIM Activation Edit Activated SIM', 'module' => 'dealer_sim_activation', 'action' => 'EDIT_ACTIVATED'],
        'dealer_sim_activation.undo' => ['permission_name' => 'Dealer SIM Activation Undo Renewal', 'module' => 'dealer_sim_activation', 'action' => 'UNDO'],
        'dealer_sim_activation.delete' => ['permission_name' => 'Dealer SIM Activation Delete', 'module' => 'dealer_sim_activation', 'action' => 'DELETE'],
        'dealer_sim_activation.import' => ['permission_name' => 'Dealer SIM Activation Import', 'module' => 'dealer_sim_activation', 'action' => 'IMPORT'],
        'dealer_sim_activation.activate' => ['permission_name' => 'Dealer SIM Activation Activate', 'module' => 'dealer_sim_activation', 'action' => 'ACTIVATE'],
        'dealers.import' => ['permission_name' => 'Dealer Import', 'module' => 'dealers', 'action' => 'IMPORT'],
        'dealers.export' => ['permission_name' => 'Dealer Export', 'module' => 'dealers', 'action' => 'EXPORT'],
        'technicians.view' => ['permission_name' => 'Technician View', 'module' => 'technicians', 'action' => 'VIEW'],
        'technicians.add' => ['permission_name' => 'Technician Add', 'module' => 'technicians', 'action' => 'ADD'],
        'technicians.edit' => ['permission_name' => 'Technician Edit', 'module' => 'technicians', 'action' => 'EDIT'],
        'technicians.delete' => ['permission_name' => 'Technician Delete', 'module' => 'technicians', 'action' => 'DELETE'],
        'technicians.import' => ['permission_name' => 'Technician Import', 'module' => 'technicians', 'action' => 'IMPORT'],
        'technicians.export' => ['permission_name' => 'Technician Export', 'module' => 'technicians', 'action' => 'EXPORT'],
        'outward_reports.view' => ['permission_name' => 'Outward Reports View', 'module' => 'outward_reports', 'action' => 'VIEW'],
        'outward_reports.export' => ['permission_name' => 'Outward Reports Export', 'module' => 'outward_reports', 'action' => 'EXPORT'],
        'stock.view' => ['permission_name' => 'Stock Management View', 'module' => 'stock', 'action' => 'VIEW'],
        'stock_management.edit' => ['permission_name' => 'Stock Management Edit', 'module' => 'stock_management', 'action' => 'EDIT'],
        'stock_management.delete' => ['permission_name' => 'Stock Management Delete', 'module' => 'stock_management', 'action' => 'DELETE'],
        'stock.update' => ['permission_name' => 'Stock Management Update', 'module' => 'stock', 'action' => 'UPDATE'],
        'stock.delete_dealer_allocation' => ['permission_name' => 'Stock Delete Dealer Allocation', 'module' => 'stock', 'action' => 'DELETE_DEALER_ALLOCATION'],
        'stock.edit_sim_given_date' => ['permission_name' => 'Stock Edit SIM Given Date', 'module' => 'stock', 'action' => 'EDIT_SIM_GIVEN_DATE'],
        'stock.export' => ['permission_name' => 'Stock Management Export', 'module' => 'stock', 'action' => 'EXPORT'],
        'personnel_assets.view' => ['permission_name' => 'Personnel Available Assets View', 'module' => 'personnel_assets', 'action' => 'VIEW'],
        'stock_transfer.view' => ['permission_name' => 'Stock Transfer View', 'module' => 'stock_transfer', 'action' => 'VIEW'],
        'stock_transfer.add' => ['permission_name' => 'Stock Transfer Add', 'module' => 'stock_transfer', 'action' => 'ADD'],
        'stock_transfer.edit' => ['permission_name' => 'Stock Transfer Edit', 'module' => 'stock_transfer', 'action' => 'EDIT'],
        'stock_transfer.delete' => ['permission_name' => 'Stock Transfer Delete', 'module' => 'stock_transfer', 'action' => 'DELETE'],
        'customers.view' => ['permission_name' => 'Customer Details View', 'module' => 'customers', 'action' => 'VIEW'],
        'transaction_ids.lookup' => ['permission_name' => 'Transaction ID Lookup', 'module' => 'transaction_ids', 'action' => 'LOOKUP'],
        'customer_payment_verification.review' => ['permission_name' => 'Customer Payment Verification Review', 'module' => 'customer_payment_verification', 'action' => 'REVIEW'],
        'customer_payment_verification.approve' => ['permission_name' => 'Customer Payment Verification Approve', 'module' => 'customer_payment_verification', 'action' => 'APPROVE'],
        'customer_payment_verification.reject' => ['permission_name' => 'Customer Payment Verification Reject', 'module' => 'customer_payment_verification', 'action' => 'REJECT'],
        'customer_payment_verification.delete' => ['permission_name' => 'Customer Payment Verification Delete', 'module' => 'customer_payment_verification', 'action' => 'DELETE'],
        'customer_verification.delete_draft' => ['permission_name' => 'Customer Verification Delete Draft', 'module' => 'customer_verification', 'action' => 'DELETE_DRAFT'],
        'renewal_verification.approve' => ['permission_name' => 'Renewal Verification Approve', 'module' => 'renewal_verification', 'action' => 'APPROVE'],
        'renewal_verification.reject' => ['permission_name' => 'Renewal Verification Reject', 'module' => 'renewal_verification', 'action' => 'REJECT'],
        'renewal_verification.review' => ['permission_name' => 'Renewal Verification Review', 'module' => 'renewal_verification', 'action' => 'REVIEW'],
        'cash_collections.settle' => ['permission_name' => 'Cash Collections Settle', 'module' => 'cash_collections', 'action' => 'SETTLE'],
        'pending_payments.view' => ['permission_name' => 'Pending Payments View', 'module' => 'pending_payments', 'action' => 'VIEW'],
        'pending_payments.export' => ['permission_name' => 'Pending Payments Export', 'module' => 'pending_payments', 'action' => 'EXPORT'],
        'customers.add' => ['permission_name' => 'Customer Details Add', 'module' => 'customers', 'action' => 'ADD'],
        'customers.edit' => ['permission_name' => 'Customer Details Edit', 'module' => 'customers', 'action' => 'EDIT'],
        'customers.delete' => ['permission_name' => 'Customer Details Delete', 'module' => 'customers', 'action' => 'DELETE'],
        'customers.export' => ['permission_name' => 'Customer Details Export', 'module' => 'customers', 'action' => 'EXPORT'],
        'customers.update' => ['permission_name' => 'Customer Details Update', 'module' => 'customers', 'action' => 'UPDATE'],
        'customer_reports.view' => ['permission_name' => 'Customer Reports View', 'module' => 'customer_reports', 'action' => 'VIEW'],
        'reports.export' => ['permission_name' => 'Reports Export', 'module' => 'reports', 'action' => 'EXPORT'],
        'customer_renewals.view' => ['permission_name' => 'Customer Renewals View', 'module' => 'customer_renewals', 'action' => 'VIEW'],
        'customer_renewals.edit' => ['permission_name' => 'Customer Renewals Edit', 'module' => 'customer_renewals', 'action' => 'EDIT'],
        'customer_renewals.assign' => ['permission_name' => 'Customer Renewals Assign', 'module' => 'customer_renewals', 'action' => 'ASSIGN'],
        'customer_renewals.transfer' => ['permission_name' => 'Customer Renewals Transfer', 'module' => 'customer_renewals', 'action' => 'TRANSFER'],
        'customer_renewals.undo_request' => ['permission_name' => 'Customer Renewals Request Undo', 'module' => 'customer_renewals', 'action' => 'UNDO_REQUEST'],
        'customer_renewals.followup' => ['permission_name' => 'Customer Renewal Follow-up', 'module' => 'customer_renewals', 'action' => 'FOLLOWUP'],
        'renewal_followups.view' => ['permission_name' => 'Renewal Follow-ups View', 'module' => 'renewal_followups', 'action' => 'VIEW'],
        'renewal_followups.add' => ['permission_name' => 'Renewal Follow-ups Add', 'module' => 'renewal_followups', 'action' => 'ADD'],
        'renewal_followup_statuses.view' => ['permission_name' => 'Renewal Follow-up Statuses View', 'module' => 'renewal_followup_statuses', 'action' => 'VIEW'],
        'renewal_followup_statuses.add' => ['permission_name' => 'Renewal Follow-up Statuses Add', 'module' => 'renewal_followup_statuses', 'action' => 'ADD'],
        'renewal_followup_statuses.edit' => ['permission_name' => 'Renewal Follow-up Statuses Edit', 'module' => 'renewal_followup_statuses', 'action' => 'EDIT'],
        'renewal_followup_statuses.activate' => ['permission_name' => 'Renewal Follow-up Statuses Activate', 'module' => 'renewal_followup_statuses', 'action' => 'ACTIVATE'],
        'renewals.delete' => ['permission_name' => 'Customer Renewals Delete', 'module' => 'renewals', 'action' => 'DELETE'],
        'customer_renewals.renew' => ['permission_name' => 'Customer Renewals Renew', 'module' => 'customer_renewals', 'action' => 'RENEW'],
        'customer_renewals.history' => ['permission_name' => 'Customer Renewals History', 'module' => 'customer_renewals', 'action' => 'HISTORY'],
        'sim_lifecycle.view' => ['permission_name' => 'SIM Lifecycle View', 'module' => 'sim_lifecycle', 'action' => 'VIEW'],
        'sim_lifecycle.edit' => ['permission_name' => 'SIM Lifecycle Edit', 'module' => 'sim_lifecycle', 'action' => 'EDIT'],
        'history.view' => ['permission_name' => 'History View', 'module' => 'history', 'action' => 'VIEW'],
        'roles.view' => ['permission_name' => 'Roles View', 'module' => 'roles', 'action' => 'VIEW'],
        'roles.add' => ['permission_name' => 'Roles Add', 'module' => 'roles', 'action' => 'ADD'],
        'roles.edit' => ['permission_name' => 'Roles Edit', 'module' => 'roles', 'action' => 'EDIT'],
        'roles.delete' => ['permission_name' => 'Roles Delete', 'module' => 'roles', 'action' => 'DELETE'],
        'permissions.view' => ['permission_name' => 'Permissions View', 'module' => 'permissions', 'action' => 'VIEW'],
        'permissions.assign' => ['permission_name' => 'Permissions Assign', 'module' => 'permissions', 'action' => 'ASSIGN'],
        'users.view' => ['permission_name' => 'Users View', 'module' => 'users', 'action' => 'VIEW'],
        'users.add' => ['permission_name' => 'Users Add', 'module' => 'users', 'action' => 'ADD'],
        'users.edit' => ['permission_name' => 'Users Edit', 'module' => 'users', 'action' => 'EDIT'],
        'users.reset_password' => ['permission_name' => 'Users Reset Password', 'module' => 'users', 'action' => 'RESET_PASSWORD'],
        'users.reveal_credential' => ['permission_name' => 'Users Reveal Credential', 'module' => 'users', 'action' => 'REVEAL_CREDENTIAL'],
        'users.delete' => ['permission_name' => 'Users Delete', 'module' => 'users', 'action' => 'DELETE'],
        'users.status' => ['permission_name' => 'Users Status', 'module' => 'users', 'action' => 'STATUS'],
        'device_alert.view' => ['permission_name' => 'Device Alert View', 'module' => 'device_alert', 'action' => 'VIEW'],
        'device_alert.add' => ['permission_name' => 'Device Alert Add', 'module' => 'device_alert', 'action' => 'ADD'],
        'device_alert.edit' => ['permission_name' => 'Device Alert Edit', 'module' => 'device_alert', 'action' => 'EDIT'],
        'device_alert.delete' => ['permission_name' => 'Device Alert Delete', 'module' => 'device_alert', 'action' => 'DELETE'],
        'device_types.view' => ['permission_name' => 'Device Types View', 'module' => 'device_types', 'action' => 'VIEW'],
        'device_types.add' => ['permission_name' => 'Device Types Add', 'module' => 'device_types', 'action' => 'ADD'],
        'device_types.edit' => ['permission_name' => 'Device Types Edit', 'module' => 'device_types', 'action' => 'EDIT'],
        'device_types.delete' => ['permission_name' => 'Device Types Delete', 'module' => 'device_types', 'action' => 'DELETE'],
        'sim_validity.view' => ['permission_name' => 'SIM Validity View', 'module' => 'sim_validity', 'action' => 'VIEW'],
        'sim_validity.add' => ['permission_name' => 'SIM Validity Add', 'module' => 'sim_validity', 'action' => 'ADD'],
        'sim_validity.edit' => ['permission_name' => 'SIM Validity Edit', 'module' => 'sim_validity', 'action' => 'EDIT'],
        'sim_validity.delete' => ['permission_name' => 'SIM Validity Delete', 'module' => 'sim_validity', 'action' => 'DELETE'],
        'password.change' => ['permission_name' => 'Change Password', 'module' => 'password', 'action' => 'CHANGE'],
        'platforms.view' => ['permission_name' => 'Platform View', 'module' => 'platforms', 'action' => 'VIEW'],
        'platforms.add' => ['permission_name' => 'Platform Add', 'module' => 'platforms', 'action' => 'ADD'],
        'platforms.edit' => ['permission_name' => 'Platform Edit', 'module' => 'platforms', 'action' => 'EDIT'],
        'platforms.delete' => ['permission_name' => 'Platform Delete', 'module' => 'platforms', 'action' => 'DELETE'],
        'payment_modes.view' => ['permission_name' => 'Payment Modes View', 'module' => 'payment_modes', 'action' => 'VIEW'],
        'payment_modes.add' => ['permission_name' => 'Payment Modes Add', 'module' => 'payment_modes', 'action' => 'ADD'],
        'payment_modes.edit' => ['permission_name' => 'Payment Modes Edit', 'module' => 'payment_modes', 'action' => 'EDIT'],
        'payment_modes.delete' => ['permission_name' => 'Payment Modes Delete', 'module' => 'payment_modes', 'action' => 'DELETE'],
        'vehicle_types.view' => ['permission_name' => 'Vehicle Types View', 'module' => 'vehicle_types', 'action' => 'VIEW'],
        'vehicle_types.add' => ['permission_name' => 'Vehicle Types Add', 'module' => 'vehicle_types', 'action' => 'ADD'],
        'vehicle_types.edit' => ['permission_name' => 'Vehicle Types Edit', 'module' => 'vehicle_types', 'action' => 'EDIT'],
        'vehicle_types.delete' => ['permission_name' => 'Vehicle Types Delete', 'module' => 'vehicle_types', 'action' => 'DELETE'],
        'lead_closures.view' => ['permission_name' => 'Lead Closure View', 'module' => 'lead_closures', 'action' => 'VIEW'],
        'lead_closures.add' => ['permission_name' => 'Lead Closure Add', 'module' => 'lead_closures', 'action' => 'ADD'],
        'lead_closures.edit' => ['permission_name' => 'Lead Closure Edit', 'module' => 'lead_closures', 'action' => 'EDIT'],
        'lead_closures.delete' => ['permission_name' => 'Lead Closure Delete', 'module' => 'lead_closures', 'action' => 'DELETE'],
        'sale_amounts.view' => ['permission_name' => 'Sale Amount View', 'module' => 'sale_amounts', 'action' => 'VIEW'],
        'sale_amounts.add' => ['permission_name' => 'Sale Amount Add', 'module' => 'sale_amounts', 'action' => 'ADD'],
        'sale_amounts.edit' => ['permission_name' => 'Sale Amount Edit', 'module' => 'sale_amounts', 'action' => 'EDIT'],
        'sale_amounts.delete' => ['permission_name' => 'Sale Amount Delete', 'module' => 'sale_amounts', 'action' => 'DELETE'],
        'support.view' => ['permission_name' => 'Support View', 'module' => 'support', 'action' => 'VIEW'],
        'support.add' => ['permission_name' => 'Support Add', 'module' => 'support', 'action' => 'ADD'],
        'support.edit' => ['permission_name' => 'Support Edit', 'module' => 'support', 'action' => 'EDIT'],
        'support.delete' => ['permission_name' => 'Support Delete', 'module' => 'support', 'action' => 'DELETE'],
        'support.assign' => ['permission_name' => 'Support Assign', 'module' => 'support', 'action' => 'ASSIGN'],
        'support.close' => ['permission_name' => 'Support Close', 'module' => 'support', 'action' => 'CLOSE'],
        'support.qa.view' => ['permission_name' => 'Support Questions View', 'module' => 'support', 'action' => 'QA_VIEW'],
        'support.qa.manage' => ['permission_name' => 'Support Questions Manage', 'module' => 'support', 'action' => 'QA_MANAGE'],
        'attendance.view' => ['permission_name' => 'Attendance Reports View', 'module' => 'attendance', 'action' => 'VIEW'],
        'attendance.settings' => ['permission_name' => 'Attendance Settings Manage', 'module' => 'attendance', 'action' => 'SETTINGS'],
        'attendance.self.view' => ['permission_name' => 'My Attendance View', 'module' => 'attendance', 'action' => 'SELF_VIEW'],
        'courier.view' => ['permission_name' => 'Courier View', 'module' => 'courier', 'action' => 'VIEW'],
        'courier.add' => ['permission_name' => 'Courier Add', 'module' => 'courier', 'action' => 'ADD'],
        'courier.edit' => ['permission_name' => 'Courier Edit', 'module' => 'courier', 'action' => 'EDIT'],
        'courier.delete' => ['permission_name' => 'Courier Delete', 'module' => 'courier', 'action' => 'DELETE'],
        'courier.approve' => ['permission_name' => 'Courier Approve', 'module' => 'courier', 'action' => 'APPROVE'],
        'crm_lead_status.view' => ['permission_name' => 'CRM Lead Status View', 'module' => 'crm_lead_status', 'action' => 'VIEW'],
        'crm_lead_status.add' => ['permission_name' => 'CRM Lead Status Add', 'module' => 'crm_lead_status', 'action' => 'ADD'],
        'crm_lead_status.edit' => ['permission_name' => 'CRM Lead Status Edit', 'module' => 'crm_lead_status', 'action' => 'EDIT'],
        'crm_lead_status.activate' => ['permission_name' => 'CRM Lead Status Activate', 'module' => 'crm_lead_status', 'action' => 'ACTIVATE'],
        'crm_lead_stage.view' => ['permission_name' => 'CRM Lead Stage View', 'module' => 'crm_lead_stage', 'action' => 'VIEW'],
        'crm_lead_stage.add' => ['permission_name' => 'CRM Lead Stage Add', 'module' => 'crm_lead_stage', 'action' => 'ADD'],
        'crm_lead_stage.edit' => ['permission_name' => 'CRM Lead Stage Edit', 'module' => 'crm_lead_stage', 'action' => 'EDIT'],
        'crm_lead_stage.activate' => ['permission_name' => 'CRM Lead Stage Activate', 'module' => 'crm_lead_stage', 'action' => 'ACTIVATE'],
        'crm_pipelines.view' => ['permission_name' => 'CRM Pipelines View', 'module' => 'crm_pipelines', 'action' => 'VIEW'],
        'crm_pipelines.add' => ['permission_name' => 'CRM Pipelines Add', 'module' => 'crm_pipelines', 'action' => 'ADD'],
        'crm_pipelines.edit' => ['permission_name' => 'CRM Pipelines Edit', 'module' => 'crm_pipelines', 'action' => 'EDIT'],
        'crm_pipelines.delete' => ['permission_name' => 'CRM Pipelines Delete', 'module' => 'crm_pipelines', 'action' => 'DELETE'],
        'crm_campaigns.view' => ['permission_name' => 'CRM Campaigns View', 'module' => 'crm_campaigns', 'action' => 'VIEW'],
        'crm_campaigns.add' => ['permission_name' => 'CRM Campaigns Add', 'module' => 'crm_campaigns', 'action' => 'ADD'],
        'crm_campaigns.edit' => ['permission_name' => 'CRM Campaigns Edit', 'module' => 'crm_campaigns', 'action' => 'EDIT'],
        'crm_campaigns.delete' => ['permission_name' => 'CRM Campaigns Delete', 'module' => 'crm_campaigns', 'action' => 'DELETE'],
        'crm_leads.view' => ['permission_name' => 'CRM Leads View', 'module' => 'crm_leads', 'action' => 'VIEW'],
        'crm_leads.add' => ['permission_name' => 'CRM Leads Add', 'module' => 'crm_leads', 'action' => 'ADD'],
        'crm_leads.edit' => ['permission_name' => 'CRM Leads Edit', 'module' => 'crm_leads', 'action' => 'EDIT'],
        'crm_leads.delete' => ['permission_name' => 'CRM Leads Delete', 'module' => 'crm_leads', 'action' => 'DELETE'],
        'crm_leads.assign' => ['permission_name' => 'CRM Leads Assign', 'module' => 'crm_leads', 'action' => 'ASSIGN'],
        'crm_leads.my_view' => ['permission_name' => 'CRM My Leads View', 'module' => 'crm_leads', 'action' => 'MY_VIEW'],
        'crm_leads.transfer' => ['permission_name' => 'CRM Lead Transfer', 'module' => 'crm_leads', 'action' => 'TRANSFER'],
        'crm_leads.transfer_bulk' => ['permission_name' => 'CRM Bulk Lead Transfer', 'module' => 'crm_leads', 'action' => 'BULK_TRANSFER'],
        'crm_leads.transfer_history' => ['permission_name' => 'CRM Lead Transfer History View', 'module' => 'crm_leads', 'action' => 'TRANSFER_HISTORY'],
        'crm_followups.view' => ['permission_name' => 'CRM Follow-ups View', 'module' => 'crm_followups', 'action' => 'VIEW'],
        'crm_followups.add' => ['permission_name' => 'CRM Follow-ups Add', 'module' => 'crm_followups', 'action' => 'ADD'],
        'crm_followups.edit' => ['permission_name' => 'CRM Follow-ups Edit', 'module' => 'crm_followups', 'action' => 'EDIT'],
        'crm_closures.view' => ['permission_name' => 'CRM Closures View', 'module' => 'crm_closures', 'action' => 'VIEW'],
        'crm_closures.add' => ['permission_name' => 'CRM Lead Converter Add', 'module' => 'crm_closures', 'action' => 'ADD'],
        'crm_closures.edit' => ['permission_name' => 'CRM Closures Edit', 'module' => 'crm_closures', 'action' => 'EDIT'],
        'crm_closures.approve' => ['permission_name' => 'CRM Form Approval', 'module' => 'crm_closures', 'action' => 'APPROVE'],
        'crm_rejected_vehicles.view' => ['permission_name' => 'CRM Reject List View', 'module' => 'crm_rejected_vehicles', 'action' => 'VIEW'],
        'crm_installations.view' => ['permission_name' => 'CRM Installations View', 'module' => 'crm_installations', 'action' => 'VIEW'],
        'crm_installations.assign' => ['permission_name' => 'CRM Installations Assign', 'module' => 'crm_installations', 'action' => 'ASSIGN'],
        'crm_installations.manage' => ['permission_name' => 'CRM Installations Manage', 'module' => 'crm_installations', 'action' => 'MANAGE'],
        'crm_notifications.view' => ['permission_name' => 'CRM Notifications View', 'module' => 'crm_notifications', 'action' => 'VIEW'],
        'employee_working_reports.view' => ['permission_name' => 'View Employee Working Reports', 'module' => 'employee_working_reports', 'action' => 'VIEW'],
        'employee_working_reports.own.view' => ['permission_name' => 'View Own Employee Working Reports', 'module' => 'employee_working_reports', 'action' => 'OWN_VIEW'],
        'employee_working_reports.download' => ['permission_name' => 'Download Employee Working Reports', 'module' => 'employee_working_reports', 'action' => 'DOWNLOAD']
    ];

    foreach ($permissionKeys as $key) {
        if (isset($definitions[$key])) {
            $definitions[$key] = $definitions[$key];
        }
    }

    $definitions = array_intersect_key($definitions, array_flip($permissionKeys));

    foreach ($definitions as $key => $info) {
        $safeKey = $conn->real_escape_string($key);
        $safeName = $conn->real_escape_string($info['permission_name']);
        $safeModule = $conn->real_escape_string($info['module']);
        $safeAction = $conn->real_escape_string($info['action']);
        $conn->query("INSERT INTO permissions (permission_key, permission_name, module, action) VALUES ('$safeKey', '$safeName', '$safeModule', '$safeAction') ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name), module = VALUES(module), action = VALUES(action)");
    }

    $conn->close();
}

function getUserPermissions($userId) {
    $conn = (new Database())->getConnection();
    if (!$conn) {
        return [];
    }

    $userQuery = $conn->prepare('SELECT u.role_id, u.role, r.role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
    $userQuery->bind_param('i', $userId);
    $userQuery->execute();
    $userResult = $userQuery->get_result();
    $userData = $userResult->fetch_assoc();
    $userQuery->close();

    if (!$userData) {
        $conn->close();
        return [];
    }

    $roleName = $userData['role_name'] ?? $userData['role'] ?? '';
    if (isSuperAdminUser(null, $roleName)) {
        $permResult = $conn->query('SELECT permission_key FROM permissions ORDER BY permission_key ASC');
        $permissions = [];
        if ($permResult) {
            while ($row = $permResult->fetch_assoc()) {
                $permissions[] = $row['permission_key'];
            }
        }
        $conn->close();
        return $permissions;
    }

    $roleId = $userData['role_id'] ?? null;
    if (!$roleId && !empty($userData['role'])) {
        $roleStmt = $conn->prepare('SELECT id FROM roles WHERE LOWER(role_name) = LOWER(?) LIMIT 1');
        $roleStmt->bind_param('s', $userData['role']);
        $roleStmt->execute();
        $roleRes = $roleStmt->get_result();
        if ($row = $roleRes->fetch_assoc()) {
            $roleId = (int)$row['id'];
        }
        $roleStmt->close();
    }

    if (!$roleId) {
        $conn->close();
        return [];
    }

    $stmt = $conn->prepare('SELECT DISTINCT p.permission_key FROM role_permissions rp INNER JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY p.permission_key ASC');
    $stmt->bind_param('i', $roleId);
    $stmt->execute();
    $result = $stmt->get_result();
    $permissions = [];
    while ($row = $result->fetch_assoc()) {
        $permissions[] = $row['permission_key'];
    }
    $stmt->close();
    $conn->close();
    return $permissions;
}

function userHasPermission($userId, $permissionKey) {
    if (!$userId) {
        return false;
    }
    if (isSuperAdminUser($userId)) {
        return true;
    }

    $permissions = getUserPermissions($userId);
    return in_array($permissionKey, $permissions, true);
}

function requirePermission($permissionKey) {
    ensurePermissionDefinitions([$permissionKey]);
    $payload = authenticate();
    $userId = (int)($payload['user_id'] ?? 0);
    if (!$userId || !userHasPermission($userId, $permissionKey)) {
        sendResponse(false, 'You do not have permission to perform this action.', [], [], 403);
    }
    return true;
}

function requireAnyPermission($permissionKeys) {
    ensurePermissionDefinitions($permissionKeys);
    $payload = authenticate();
    $userId = (int)($payload['user_id'] ?? 0);
    if (!$userId) {
        sendResponse(false, 'Invalid user session.', [], [], 401);
    }

    foreach ($permissionKeys as $permissionKey) {
        if (userHasPermission($userId, $permissionKey)) {
            return true;
        }
    }

    sendResponse(false, 'You do not have permission to perform this action.', [], [], 403);
    return false;
}

function getCurrentUserDetails($userId) {
    $conn = (new Database())->getConnection();
    if (!$conn) {
        return null;
    }

    $stmt = $conn->prepare('SELECT u.id, u.username, u.employee_name, u.mobile_no, u.status, u.role_id, r.role_name, r.is_system_role FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $conn->close();

    if (!$user) {
        return null;
    }

    $user['permissions'] = getUserPermissions($userId);
    $user['role'] = [
        'id' => (int)($user['role_id'] ?? 0),
        'name' => $user['role_name'] ?? 'No Role'
    ];

    return $user;
}
?>
