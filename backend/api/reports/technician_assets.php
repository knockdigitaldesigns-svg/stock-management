<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
requirePermission('outward_reports.view');

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$technicianId = trim((string) ($_GET['technician_id'] ?? ''));
$technicianId = $technicianId === '' ? 0 : filter_var($technicianId, FILTER_VALIDATE_INT);
$asset = strtolower(trim((string) ($_GET['asset'] ?? '')));
if ($technicianId === false || $technicianId < 0 ||
    ($asset !== '' && !in_array($asset, ['device', 'sim'], true))) {
    $conn->close();
    sendResponse(false, 'Invalid technician or asset filter.', [], [], 400);
}

$search = trim((string) ($_GET['search'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));
$simType = strtolower(trim((string) ($_GET['sim_type'] ?? '')));
$simValidityInput = trim((string) ($_GET['sim_validity'] ?? ''));
$simValidity = $simValidityInput === '' ? 0 : filter_var($simValidityInput, FILTER_VALIDATE_INT);
$deviceModel = strtolower(trim((string) ($_GET['device_model'] ?? '')));
if ($simValidity === false || $simValidity < 0) {
    $conn->close();
    sendResponse(false, 'Invalid SIM validity filter.', [], [], 400);
}

$simWhere = ["sa.owner_type = 'technician'"];
$simParams = [];
$simTypes = '';
$deviceWhere = ["sa.owner_type = 'technician'"];
$deviceParams = [];
$deviceTypes = '';

if ($technicianId > 0) {
    $simWhere[] = 't.id = ?';
    $simParams[] = $technicianId;
    $simTypes .= 'i';
    $deviceWhere[] = 't.id = ?';
    $deviceParams[] = $technicianId;
    $deviceTypes .= 'i';
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $simWhere[] = '(t.technician_name LIKE ? OR s.sim_no LIKE ? OR s.sim_type LIKE ? OR sa.notes LIKE ?)';
    array_push($simParams, $like, $like, $like, $like);
    $simTypes .= 'ssss';
    $deviceWhere[] = '(t.technician_name LIKE ? OR d.imei_no LIKE ? OR dm.device_type LIKE ? OR sa.notes LIKE ?)';
    array_push($deviceParams, $like, $like, $like, $like);
    $deviceTypes .= 'ssss';
}
if ($dateFrom !== '') {
    $simWhere[] = 'sa.allocation_date >= ?';
    $simParams[] = $dateFrom;
    $simTypes .= 's';
    $deviceWhere[] = 'sa.allocation_date >= ?';
    $deviceParams[] = $dateFrom;
    $deviceTypes .= 's';
}
if ($dateTo !== '') {
    $simWhere[] = 'sa.allocation_date < DATE_ADD(?, INTERVAL 1 DAY)';
    $simParams[] = $dateTo;
    $simTypes .= 's';
    $deviceWhere[] = 'sa.allocation_date < DATE_ADD(?, INTERVAL 1 DAY)';
    $deviceParams[] = $dateTo;
    $deviceTypes .= 's';
}
if ($simType !== '') {
    $simWhere[] = 'LOWER(s.sim_type) = ?';
    $simParams[] = $simType;
    $simTypes .= 's';
}
if ($simValidity > 0) {
    $simWhere[] = 'v.months = ?';
    $simParams[] = $simValidity;
    $simTypes .= 'i';
}
if ($deviceModel !== '') {
    $deviceWhere[] = 'LOWER(dm.device_type) = ?';
    $deviceParams[] = $deviceModel;
    $deviceTypes .= 's';
}

$includeSims = $asset !== 'device' && $deviceModel === '';
$includeDevices = $asset !== 'sim' && $simType === '' && $simValidity === 0;
$queries = [];
$params = [];
$types = '';
if ($includeSims) {
    $queries[] =
        "SELECT sa.id AS allocation_id, 'SIM' AS item_type, t.technician_name,
                NULL AS model_name, NULL AS imei_no, s.sim_no, s.sim_type,
                v.months AS sim_validity_months,
                COALESCE(sa.sim_status, 'Available') AS sim_status,
                s.purchase_date AS purchase_date, sa.allocation_date, sa.notes
         FROM stock_allocations sa
         INNER JOIN sims s ON sa.sim_id = s.id
         LEFT JOIN sim_validities v ON v.id = s.sim_validity_id
         INNER JOIN technicians t ON sa.owner_type = 'technician' AND sa.owner_id = t.id
         WHERE " . implode(' AND ', $simWhere);
    if ($simParams) {
        array_push($params, ...$simParams);
    }
    $types .= $simTypes;
}
if ($includeDevices) {
    $queries[] =
        "SELECT sa.id AS allocation_id, 'Device' AS item_type, t.technician_name,
                dm.device_type AS model_name, d.imei_no, NULL AS sim_no,
                NULL AS sim_type, NULL AS sim_validity_months,
                NULL AS sim_status, d.purchase_date AS purchase_date,
                sa.allocation_date, sa.notes
         FROM stock_allocations sa
         INNER JOIN devices d ON sa.device_id = d.id
         INNER JOIN device_types dm ON d.device_model_id = dm.id
         INNER JOIN technicians t ON sa.owner_type = 'technician' AND sa.owner_id = t.id
         WHERE " . implode(' AND ', $deviceWhere);
    if ($deviceParams) {
        array_push($params, ...$deviceParams);
    }
    $types .= $deviceTypes;
}

if (!$queries) {
    $conn->close();
    sendResponse(true, 'Technician asset report fetched.', [
        'report' => [],
        'pagination' => [
            'total' => 0,
            'page' => max(1, (int) ($_GET['page'] ?? 1)),
            'page_size' => min(100, max(1, (int) ($_GET['page_size'] ?? 10))),
            'total_pages' => 1
        ]
    ]);
}

$combinedQuery = implode(' UNION ALL ', $queries);
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$offset = ($page - 1) * $pageSize;

$countStmt = $conn->prepare(
    'SELECT COUNT(*) AS total FROM (' . $combinedQuery . ') AS technician_assets'
);
if (!$countStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare technician asset report count: ' . $error, [], [], 500);
}
if ($params && !$countStmt->bind_param($types, ...$params)) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to bind technician asset report filters: ' . $error, [], [], 500);
}
if (!$countStmt->execute()) {
    $error = $countStmt->error;
    $countStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to count technician asset report rows: ' . $error, [], [], 500);
}
$total = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$countStmt->close();

$listStmt = $conn->prepare(
    'SELECT * FROM (' . $combinedQuery . ')
     AS technician_assets
     ORDER BY allocation_date DESC, allocation_id DESC
     LIMIT ? OFFSET ?'
);
if (!$listStmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare technician asset report: ' . $error, [], [], 500);
}
$listParams = $params;
$listParams[] = $pageSize;
$listParams[] = $offset;
$listTypes = $types . 'ii';
if (!$listStmt->bind_param($listTypes, ...$listParams)) {
    $error = $listStmt->error;
    $listStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to bind technician asset report pagination: ' . $error, [], [], 500);
}
if (!$listStmt->execute()) {
    $error = $listStmt->error;
    $listStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to fetch technician asset report: ' . $error, [], [], 500);
}
$report = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$listStmt->close();
$conn->close();

sendResponse(true, 'Technician asset report fetched.', [
    'report' => $report,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>
