<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
$userId = (int) ($currentUser['user_id'] ?? 0);
ensurePermissionDefinitions(['courier.approve']);
$isSuperAdmin = isSuperAdminUser($userId);
$permissions = getUserPermissions($userId);
if (!$isSuperAdmin && !in_array('courier.approve', $permissions, true)) {
    sendResponse(false, 'You do not have permission to review courier recipient verification.', [], [], 403);
}

require_once __DIR__ . '/setup_table.php';
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$where = "cr.courier_to_person IN ('Dealer', 'Technician')
          AND cr.approval_status = 'Approved'
          AND cr.courier_status = 'Reached'
          AND cr.recipient_verification_status = 'Pending'";

$countResult = $conn->query("SELECT COUNT(*) AS total FROM courier_requests cr WHERE {$where}");
if (!$countResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to count recipient verifications: ' . $error, [], [], 500);
}
$total = (int) ($countResult->fetch_assoc()['total'] ?? 0);

$stmt = $conn->prepare(
    "SELECT cr.id, cr.request_code, cr.courier_to_person, cr.dealer_id, cr.technician_id,
            COALESCE(dl.dealer_name, tech.technician_name, '-') AS recipient_name,
            cr.asset_type, cr.device_id, d.imei_no, cr.device_model_id,
            dt.device_type AS device_model, cr.sim_id, cr.sim_type, s.sim_no,
            cr.software, cr.courier_date, cr.courier_send_via, cr.tracking_id,
            cr.requested_by_name, cr.updated_at
     FROM courier_requests cr
     LEFT JOIN dealers dl ON dl.id = cr.dealer_id
     LEFT JOIN technicians tech ON tech.id = cr.technician_id
     LEFT JOIN devices d ON d.id = cr.device_id
     LEFT JOIN device_types dt ON dt.id = cr.device_model_id
     LEFT JOIN sims s ON s.id = cr.sim_id
     WHERE {$where}
     ORDER BY cr.updated_at ASC, cr.id ASC
     LIMIT ? OFFSET ?"
);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare recipient verification list: ' . $error, [], [], 500);
}
$offset = ($page - 1) * $pageSize;
$stmt->bind_param('ii', $pageSize, $offset);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load recipient verifications: ' . $error, [], [], 500);
}
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$conn->close();

sendResponse(true, 'Courier recipient verifications loaded.', [
    'requests' => $rows,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>
