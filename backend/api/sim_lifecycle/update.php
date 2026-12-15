<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/response.php';
require_once __DIR__ . '/../../middleware/auth.php';
require_once __DIR__ . '/../renewals/common.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'PUT') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

requirePermission('sim_lifecycle.edit');

$payload = json_decode(file_get_contents('php://input'), true) ?: [];

$expiredToSafeDays = $payload['expired_to_safe_days'] ?? null;
$safeToDeactiveDays = $payload['safe_to_deactive_days'] ?? null;
$dealerExpiredToSafeDays = $payload['dealer_expired_to_safe_days'] ?? null;
$dealerSafeToDeactiveDays = $payload['dealer_safe_to_deactive_days'] ?? null;

if (
    $expiredToSafeDays === null ||
    $safeToDeactiveDays === null ||
    $dealerExpiredToSafeDays === null ||
    $dealerSafeToDeactiveDays === null ||
    filter_var($expiredToSafeDays, FILTER_VALIDATE_INT) === false ||
    filter_var($safeToDeactiveDays, FILTER_VALIDATE_INT) === false ||
    filter_var($dealerExpiredToSafeDays, FILTER_VALIDATE_INT) === false ||
    filter_var($dealerSafeToDeactiveDays, FILTER_VALIDATE_INT) === false ||
    (int)$expiredToSafeDays < 0 ||
    (int)$safeToDeactiveDays < 0 ||
    (int)$dealerExpiredToSafeDays < 0 ||
    (int)$dealerSafeToDeactiveDays < 0
) {
    sendResponse(false, 'Lifecycle days must be non-negative whole numbers.', [], [], 400);
}

$expiredToSafeDays = (int)$expiredToSafeDays;
$safeToDeactiveDays = (int)$safeToDeactiveDays;
$dealerExpiredToSafeDays = (int)$dealerExpiredToSafeDays;
$dealerSafeToDeactiveDays = (int)$dealerSafeToDeactiveDays;

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    ensureRenewalTables($conn);

    $latestResult = $conn->query('SELECT id FROM renewal_settings ORDER BY id DESC LIMIT 1');
    $latestRow = $latestResult ? $latestResult->fetch_assoc() : null;
    $settingsId = (int)($latestRow['id'] ?? 0);

    if ($settingsId > 0) {
        $stmt = $conn->prepare(
            'UPDATE renewal_settings
             SET expired_to_safe_days = ?,
                 safe_to_deactive_days = ?,
                 dealer_expired_to_safe_days = ?,
                 dealer_safe_to_deactive_days = ?
             WHERE id = ?'
        );
    } else {
        $stmt = $conn->prepare(
            'INSERT INTO renewal_settings (
                id,
                expired_to_safe_days,
                safe_to_deactive_days,
                dealer_expired_to_safe_days,
                dealer_safe_to_deactive_days
             ) VALUES (1, ?, ?, ?, ?)'
        );
    }
    if (!$stmt) {
        throw new Exception('Failed to prepare update query.');
    }

    if ($settingsId > 0) {
        $stmt->bind_param(
            'iiiii',
            $expiredToSafeDays,
            $safeToDeactiveDays,
            $dealerExpiredToSafeDays,
            $dealerSafeToDeactiveDays,
            $settingsId
        );
    } else {
        $stmt->bind_param(
            'iiii',
            $expiredToSafeDays,
            $safeToDeactiveDays,
            $dealerExpiredToSafeDays,
            $dealerSafeToDeactiveDays
        );
    }
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new Exception('Failed to save settings: ' . $error);
    }
    $stmt->close();
    $conn->close();

    sendResponse(true, 'SIM lifecycle settings updated successfully.', [
        'expired_to_safe_days' => $expiredToSafeDays,
        'safe_to_deactive_days' => $safeToDeactiveDays,
        'dealer_expired_to_safe_days' => $dealerExpiredToSafeDays,
        'dealer_safe_to_deactive_days' => $dealerSafeToDeactiveDays
    ]);
} catch (Throwable $e) {
    if ($conn) $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
