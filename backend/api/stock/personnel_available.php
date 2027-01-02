<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requirePermission('personnel_assets.view');
$userId = (int) ($currentUser['user_id'] ?? 0);
$role = strtolower(trim((string) ($currentUser['role'] ?? '')));
if ($userId <= 0) {
    sendResponse(false, 'Invalid user session.', [], [], 401);
}

$asset = strtolower(trim((string) ($_GET['asset'] ?? '')));
if (!in_array($asset, ['device', 'sim'], true)) {
    sendResponse(false, 'Select a valid stock asset type.', [], [], 400);
}

$ownerType = in_array($role, ['dealer', 'technician'], true) ? $role : '';
$ownerTable = $ownerType === 'technician' ? 'technicians' : 'dealers';
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
if ($ownerType === '') {
    $dealerLookup = $conn->prepare('SELECT id FROM dealers WHERE user_id = ? LIMIT 1');
    $technicianLookup = $conn->prepare('SELECT id FROM technicians WHERE user_id = ? LIMIT 1');
    if (!$dealerLookup || !$technicianLookup) {
        if ($dealerLookup) $dealerLookup->close();
        if ($technicianLookup) $technicianLookup->close();
        $conn->close();
        sendResponse(false, 'Unable to prepare personnel account lookup.', [], [], 500);
    }
    $dealerLookup->bind_param('i', $userId);
    $technicianLookup->bind_param('i', $userId);
    if (!$dealerLookup->execute() || !$technicianLookup->execute()) {
        $dealerLookup->close();
        $technicianLookup->close();
        $conn->close();
        sendResponse(false, 'Unable to resolve the logged-in personnel account.', [], [], 500);
    }
    $dealerId = (int) ($dealerLookup->get_result()->fetch_assoc()['id'] ?? 0);
    $technicianId = (int) ($technicianLookup->get_result()->fetch_assoc()['id'] ?? 0);
    $dealerLookup->close();
    $technicianLookup->close();
    if (($dealerId > 0) === ($technicianId > 0)) {
        $conn->close();
        sendResponse(false, 'The account must be linked to exactly one Dealer or Technician record.', [], [], 403);
    }
    $ownerType = $dealerId > 0 ? 'dealer' : 'technician';
    $ownerTable = $dealerId > 0 ? 'dealers' : 'technicians';
}

$ownerStmt = $conn->prepare("SELECT id FROM {$ownerTable} WHERE user_id = ? LIMIT 1");
if (!$ownerStmt) {
    $conn->close();
    sendResponse(false, 'Unable to prepare personnel stock lookup.', [], [], 500);
}
$ownerStmt->bind_param('i', $userId);
if (!$ownerStmt->execute()) {
    $ownerStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to resolve the logged-in personnel account.', [], [], 500);
}
$ownerId = (int) ($ownerStmt->get_result()->fetch_assoc()['id'] ?? 0);
$ownerStmt->close();
if ($ownerId <= 0) {
    $conn->close();
    sendResponse(false, 'The logged-in account is not linked to a personnel record.', [], [], 403);
}

$search = trim((string) ($_GET['search'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$offset = ($page - 1) * $pageSize;

if ($asset === 'device') {
    $joins = 'JOIN devices d ON d.id = sa.device_id
              JOIN device_types dm ON dm.id = d.device_model_id';
    $selectedFields = 'sa.id AS allocation_id, d.imei_no, dm.device_type AS device_model,
                       d.purchase_date, sa.allocation_date, sa.software';
    $searchCondition = '(d.imei_no LIKE ? OR dm.device_type LIKE ? OR sa.software LIKE ?)';
    $unusedCondition = "d.deleted_at IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM customer_vehicle_details cvd
            WHERE cvd.device_id = d.id OR BINARY cvd.imei_no = BINARY d.imei_no
        )
        AND NOT EXISTS (
            SELECT 1 FROM stock_transactions st
            WHERE st.device_id = d.id
              AND st.from_owner_type = sa.owner_type
              AND st.from_owner_id = sa.owner_id
              AND st.id = (
                  SELECT MAX(x.id) FROM stock_transactions x
                  WHERE x.device_id = d.id
                    AND x.from_owner_type = sa.owner_type
                    AND x.from_owner_id = sa.owner_id
              )
              AND st.transaction_type = 'USE'
        )";
} else {
    $activationDate = $ownerType === 'dealer' ? 'sa.sim_activation_date' : 'NULL';
    $joins = 'JOIN sims s ON s.id = sa.sim_id
              LEFT JOIN sim_validities sv ON sv.id = COALESCE(sa.sim_validity_id, s.sim_validity_id)';
    $selectedFields = "sa.id AS allocation_id, s.sim_no, s.sim_type,
                       sv.months AS validity_months, COALESCE(sa.sim_status, 'Available') AS sim_status,
                       sa.allocation_date, {$activationDate} AS activation_date";
    $searchCondition = '(s.sim_no LIKE ? OR s.sim_type LIKE ?)';
    $unusedCondition = "s.deleted_at IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM customer_vehicle_details cvd
            WHERE cvd.sim_id_1 = s.id OR cvd.sim_id_2 = s.id
               OR BINARY TRIM(cvd.sim_no_1) = BINARY s.sim_no
               OR (cvd.sim_no_2 IS NOT NULL AND BINARY TRIM(cvd.sim_no_2) = BINARY s.sim_no)
        )
        AND NOT EXISTS (
            SELECT 1 FROM stock_transactions st
            WHERE st.sim_id = s.id
              AND st.from_owner_type = sa.owner_type
              AND st.from_owner_id = sa.owner_id
              AND st.id = (
                  SELECT MAX(x.id) FROM stock_transactions x
                  WHERE x.sim_id = s.id
                    AND x.from_owner_type = sa.owner_type
                    AND x.from_owner_id = sa.owner_id
              )
              AND st.transaction_type = 'USE'
        )";
}

$where = 'sa.owner_type = ? AND sa.owner_id = ? AND sa.' . $asset . '_id IS NOT NULL AND ' . $unusedCondition;
$params = [$ownerType, $ownerId];
$types = 'si';
if ($search !== '') {
    $where .= ' AND ' . $searchCondition;
    $like = '%' . $search . '%';
    $searchParamCount = $asset === 'device' ? 3 : 2;
    for ($i = 0; $i < $searchParamCount; $i++) {
        $params[] = $like;
    }
    $types .= str_repeat('s', $searchParamCount);
}

$countStmt = $conn->prepare("SELECT COUNT(*) AS total FROM stock_allocations sa {$joins} WHERE {$where}");
if (!$countStmt) {
    $conn->close();
    sendResponse(false, 'Unable to prepare available stock count.', [], [], 500);
}
$countStmt->bind_param($types, ...$params);
if (!$countStmt->execute()) {
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count available allocated stock.', [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();

$listParams = $params;
$listParams[] = $pageSize;
$listParams[] = $offset;
$listTypes = $types . 'ii';
$listStmt = $conn->prepare(
    "SELECT {$selectedFields} FROM stock_allocations sa {$joins}
     WHERE {$where}
     ORDER BY sa.allocation_date DESC, sa.id DESC
     LIMIT ? OFFSET ?"
);
if (!$listStmt) {
    $conn->close();
    sendResponse(false, 'Unable to prepare available stock list.', [], [], 500);
}
$listStmt->bind_param($listTypes, ...$listParams);
if (!$listStmt->execute()) {
    $listStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to fetch available allocated stock.', [], [], 500);
}
$assets = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$listStmt->close();
$conn->close();

sendResponse(true, 'Available allocated stock fetched.', [
    'assets' => $assets,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>
