<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/renewal_history.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, "Method not allowed", [], [], 405);
}

authenticate();
requireAnyPermission([
    'dealers.view',
    'stock.view',
    'stock_transfer.view',
    'customers.view',
    'outward_reports.view'
]);

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, "Database connection failed", [], [], 500);
}

// Lightweight dealer lookup for Stock Transfer page Start
$referer = $_SERVER['HTTP_REFERER'] ?? '';
$refererPath = parse_url($referer, PHP_URL_PATH);

if (
    $refererPath === '/stock-transfer' &&
    ($_GET['active_only'] ?? '') === '1'
) {
    $result = $conn->query("
        SELECT *
        FROM dealers
        WHERE LOWER(TRIM(COALESCE(status, ''))) = 'active'
        ORDER BY dealer_name ASC, id ASC
    ");

    if (!$result) {
        $conn->close();
        sendResponse(false, 'Failed to fetch active dealers.', [], [], 500);
    }

    $dealers = [];

    while ($row = $result->fetch_assoc()) {
        $dealers[] = $row;
    }

    $total = count($dealers);

    $result->free();
    $conn->close();

    sendResponse(true, 'Dealers fetched successfully', [
        'dealers' => $dealers,
        'pagination' => [
            'total' => $total,
            'page' => 1,
            'page_size' => $total,
            'total_pages' => 1
        ]
    ]);
}
// Lightweight dealer lookup for Stock Transfer page End

if (isset($_GET['for_lookup']) && $_GET['for_lookup'] === '1') {
    if (isset($_GET['search']) || isset($_GET['limit'])) {
        $search = trim((string) ($_GET['search'] ?? ''));
        $limit = min(50, max(1, (int) ($_GET['limit'] ?? 20)));
        $sql = 'SELECT id, dealer_name, status FROM dealers';
        $where = [];
        if ($search !== '') {
            $where[] = 'dealer_name LIKE ?';
        }
        if (isset($_GET['active_only']) && $_GET['active_only'] === '1') {
            $where[] = "LOWER(TRIM(COALESCE(status, ''))) = 'active'";
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY dealer_name ASC, id ASC LIMIT ?';
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            $conn->close();
            sendResponse(false, 'Failed to prepare dealer lookup search.', [], [], 500);
        }
        if ($search !== '') {
            $searchPattern = '%' . $search . '%';
            $stmt->bind_param('si', $searchPattern, $limit);
        } else {
            $stmt->bind_param('i', $limit);
        }
        if (!$stmt->execute()) {
            $stmt->close();
            $conn->close();
            sendResponse(false, 'Failed to search dealer lookup options.', [], [], 500);
        }
        $result = $stmt->get_result();
        $dealers = [];
        while ($row = $result->fetch_assoc()) {
            $dealers[] = $row;
        }
        $stmt->close();
        $conn->close();
        sendResponse(true, 'Dealer lookup options fetched successfully.', ['dealers' => $dealers]);
    }

    $activeOnly = isset($_GET['active_only']) && $_GET['active_only'] === '1';
    $activeCondition = $activeOnly
        ? " WHERE LOWER(TRIM(COALESCE(status, ''))) = 'active'"
        : '';
    $result = $conn->query('SELECT id, dealer_name, status FROM dealers' . $activeCondition . ' ORDER BY dealer_name ASC, id ASC');
    if (!$result) {
        $conn->close();
        sendResponse(false, 'Failed to fetch dealer lookup options.', [], [], 500);
    }
    $dealers = [];
    while ($row = $result->fetch_assoc()) {
        $dealers[] = $row;
    }
    $conn->close();
    sendResponse(true, 'Dealer lookup options fetched successfully.', ['dealers' => $dealers]);
}

if (isset($_GET['for_installation_statuses']) && $_GET['for_installation_statuses'] === '1') {
    $result = $conn->query("
        SELECT DISTINCT TRIM(installation_status) AS installation_status
        FROM dealers
        WHERE installation_status IS NOT NULL AND TRIM(installation_status) <> ''
        ORDER BY installation_status ASC
    ");
    if (!$result) {
        $conn->close();
        sendResponse(false, 'Failed to fetch dealer installation statuses.', [], [], 500);
    }

    $statuses = [];
    while ($row = $result->fetch_assoc()) {
        $status = trim((string) $row['installation_status']);
        $key = strtolower($status);
        if (!isset($statuses[$key])) {
            $statuses[$key] = $status;
        }
    }

    $result->free();
    $conn->close();
    sendResponse(true, 'Dealer installation statuses fetched successfully.', [
        'installation_statuses' => array_values($statuses)
    ]);
}

if (isset($_GET['for_installation']) && $_GET['for_installation'] === '1') {
    $result = $conn->query("
        SELECT id, dealer_name, installation_status
        FROM dealers
        WHERE LOWER(TRIM(installation_status)) IN ('onsite', 'offsite')
        ORDER BY dealer_name ASC, id ASC
    ");
    if (!$result) {
        $conn->close();
        sendResponse(false, 'Failed to fetch installation dealer options.', [], [], 500);
    }

    $dealers = [];
    while ($row = $result->fetch_assoc()) {
        $dealers[] = $row;
    }

    $result->free();
    $conn->close();
    sendResponse(true, 'Installation dealer options fetched successfully.', ['dealers' => $dealers]);
}

try {
    ensureRenewalHistoryPaymentActionType($conn);
} catch (Throwable $error) {
    sendResponse(false, 'Unable to prepare renewal payment totals: ' . $error->getMessage(), [], [], 500);
}

$dealerTotalAmountSql = '(COALESCE(allocation_summary.total_amount, 0) + COALESCE(renewal_summary.total_amount, 0))';
$dealerAmountPaidSql = '(COALESCE(allocation_summary.amount_paid, 0) + COALESCE(renewal_summary.amount_paid, 0))';
$dealerPendingAmountSql = '(COALESCE(allocation_summary.pending_amount, 0) + COALESCE(renewal_summary.pending_amount, 0))';
$dealerPaymentStatusSql = "CASE
    WHEN $dealerTotalAmountSql <= 0 THEN 'No Payment Required'
    WHEN $dealerPendingAmountSql <= 0 THEN 'Paid'
    WHEN $dealerAmountPaidSql > 0 THEN 'Partially Paid'
    ELSE 'Not Paid'
END";
if (isset($_GET['for_allocation']) && $_GET['for_allocation'] === '1') {
    $result = $conn->query("
        SELECT
            d.id,
            d.dealer_name,
            d.status,
            d.installation_status,
            d.software,
            d.threshold_amount,
            $dealerPendingAmountSql AS pending_amount,
            (
                SELECT GROUP_CONCAT(ds.software ORDER BY ds.id SEPARATOR '||')
                FROM dealer_software ds
                WHERE ds.dealer_id = d.id
            ) AS assigned_software
        FROM dealers d
        LEFT JOIN (
            SELECT owner_id, SUM(total_amount) AS total_amount,
                   SUM(amount_paid) AS amount_paid,
                   SUM(GREATEST(0, total_amount - amount_paid)) AS pending_amount
            FROM stock_allocations
            WHERE owner_type = 'dealer' AND (device_id IS NOT NULL OR sim_id IS NOT NULL)
            GROUP BY owner_id
        ) allocation_summary ON allocation_summary.owner_id = d.id
        LEFT JOIN (
            SELECT sa.owner_id, SUM(rh.payment_amount) AS total_amount,
                   SUM(rh.amount_paid + COALESCE(rp.amount_paid, 0)) AS amount_paid,
                   SUM(GREATEST(0, rh.amount_pending - COALESCE(rp.amount_paid, 0))) AS pending_amount
            FROM stock_allocations sa
            INNER JOIN renewal_history rh ON rh.allocation_id = sa.id
                AND rh.action_type IN ('Renew SIM', 'Reactivate SIM', 'Safe Custody')
            LEFT JOIN (
                SELECT source_history_id, SUM(amount_paid) AS amount_paid
                FROM renewal_history
                WHERE action_type = 'Renewal Payment' AND source_balance_updated = 0
                GROUP BY source_history_id
            ) rp ON rp.source_history_id = rh.id
            WHERE sa.owner_type = 'dealer' AND sa.sim_id IS NOT NULL
            GROUP BY sa.owner_id
        ) renewal_summary ON renewal_summary.owner_id = d.id
        WHERE LOWER(TRIM(COALESCE(d.status, ''))) = 'active'
        ORDER BY d.dealer_name ASC, d.id ASC
    ");
    if (!$result) {
        $conn->close();
        sendResponse(false, 'Failed to fetch active dealer allocation options.', [], [], 500);
    }

    $dealers = [];
    while ($row = $result->fetch_assoc()) {
        $assignedSoftware = trim((string) ($row['assigned_software'] ?? ''));
        $row['software_list'] = $assignedSoftware !== ''
            ? array_values(array_filter(array_map('trim', explode('||', $assignedSoftware))))
            : array_values(array_filter(array_map('trim', explode(',', (string) ($row['software'] ?? '')))));
        unset($row['assigned_software']);
        $dealers[] = $row;
    }

    $result->free();
    $conn->close();
    sendResponse(true, 'Active dealer allocation options fetched successfully.', ['dealers' => $dealers]);
}

$whereConditions = [];
$params = [];
$types = '';

if (isset($_GET['active_only']) && $_GET['active_only'] === '1') {
    $whereConditions[] = "LOWER(TRIM(COALESCE(d.status, ''))) = 'active'";
}

$dealerIdInput = trim((string)($_GET['dealer_id'] ?? ''));
if ($dealerIdInput !== '') {
    $dealerId = filter_var($dealerIdInput, FILTER_VALIDATE_INT);
    if ($dealerId === false || $dealerId <= 0) {
        sendResponse(false, 'Invalid dealer ID.', [], [], 400);
    }
    $whereConditions[] = 'd.id = ?';
    $params[] = $dealerId;
    $types .= 'i';
}

if (isset($_GET['for_alert']) && $_GET['for_alert'] === '1') {
    $whereConditions[] = "LOWER(TRIM(d.installation_status)) IN ('onsite', 'offsite')";
} elseif (isset($_GET['installation_status']) && trim((string)$_GET['installation_status']) !== '') {
    $rawStatuses = array_filter(array_map('trim', explode(',', (string) $_GET['installation_status'])));
    if (!empty($rawStatuses)) {
        $placeholders = implode(',', array_fill(0, count($rawStatuses), '?'));
        $whereConditions[] = "LOWER(TRIM(d.installation_status)) IN ($placeholders)";
        foreach ($rawStatuses as $status) {
            $params[] = strtolower($status);
            $types .= 's';
        }
    }
}

if (($search = trim((string)($_GET['search'] ?? ''))) !== '') {
    $whereConditions[] = "(
        LOWER(TRIM(d.dealer_code)) LIKE ?
        OR
        LOWER(TRIM(d.dealer_name)) LIKE ?
        OR LOWER(TRIM(d.mobile_no)) LIKE ?
        OR LOWER(TRIM(d.location)) LIKE ?
        OR LOWER(TRIM(d.notes)) LIKE ?
        OR EXISTS (
            SELECT 1
            FROM stock_allocations sa_search
            JOIN sims s_search ON s_search.id = sa_search.sim_id
            WHERE sa_search.owner_type = 'dealer'
              AND sa_search.owner_id = d.id
              AND LOWER(TRIM(s_search.sim_no)) LIKE ?
        )
        OR EXISTS (
            SELECT 1
            FROM stock_allocations sa_search_device
            JOIN devices d_search_device ON d_search_device.id = sa_search_device.device_id
            WHERE sa_search_device.owner_type = 'dealer'
              AND sa_search_device.owner_id = d.id
              AND d_search_device.status = 'allocated'
              AND LOWER(TRIM(d_search_device.imei_no)) LIKE ?
              AND NOT EXISTS (
                  SELECT 1
                  FROM customer_vehicle_details cvd_search
                  WHERE cvd_search.device_id = sa_search_device.device_id
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM stock_transactions st_search
                  WHERE st_search.device_id = sa_search_device.device_id
                    AND st_search.from_owner_type = sa_search_device.owner_type
                    AND st_search.from_owner_id = sa_search_device.owner_id
                    AND st_search.id = (
                        SELECT MAX(x_search.id)
                        FROM stock_transactions x_search
                        WHERE x_search.device_id = sa_search_device.device_id
                          AND x_search.from_owner_type = sa_search_device.owner_type
                          AND x_search.from_owner_id = sa_search_device.owner_id
                    )
                    AND st_search.transaction_type = 'USE'
              )
        )
        OR LOWER(TRIM(COALESCE(d.software, ''))) LIKE ?
        OR EXISTS (
            SELECT 1
            FROM dealer_software ds_search
            WHERE ds_search.dealer_id = d.id
              AND LOWER(TRIM(ds_search.software)) LIKE ?
        )
        OR EXISTS (
            SELECT 1
            FROM stock_allocations sa_search_software
            WHERE sa_search_software.owner_type = 'dealer'
              AND sa_search_software.owner_id = d.id
              AND LOWER(TRIM(COALESCE(sa_search_software.software, ''))) LIKE ?
        )
    )";
    $like = '%' . strtolower($search) . '%';
    $params = array_merge($params, array_fill(0, 10, $like));
    $types .= str_repeat('s', 10);
}

if (($platform = trim((string)($_GET['platform'] ?? ''))) !== '') {
    $whereConditions[] = "(
        LOWER(TRIM(COALESCE(d.software, ''))) = ?
        OR EXISTS (
            SELECT 1
            FROM dealer_software ds_filter
            WHERE ds_filter.dealer_id = d.id
              AND LOWER(TRIM(ds_filter.software)) = ?
        )
        OR EXISTS (
            SELECT 1
            FROM stock_allocations sa_filter
            WHERE sa_filter.owner_type = 'dealer'
              AND sa_filter.owner_id = d.id
              AND LOWER(TRIM(COALESCE(sa_filter.software, ''))) = ?
        )
    )";
    $params[] = strtolower($platform);
    $params[] = strtolower($platform);
    $params[] = strtolower($platform);
    $types .= 'sss';
}

if (($deviceModel = trim((string)($_GET['device_model'] ?? ''))) !== '') {
    $whereConditions[] = "EXISTS (SELECT 1 FROM stock_allocations sa2 JOIN devices dv2 ON dv2.id = sa2.device_id JOIN device_types dt2 ON dt2.id = dv2.device_model_id WHERE sa2.owner_type = 'dealer' AND sa2.owner_id = d.id AND LOWER(TRIM(dt2.device_type)) = ?)";
    $params[] = strtolower($deviceModel);
    $types .= 's';
}

if (($simType = trim((string)($_GET['sim_type'] ?? ''))) !== '') {
    $whereConditions[] = "EXISTS (SELECT 1 FROM stock_allocations sa2 JOIN sims s2 ON s2.id = sa2.sim_id WHERE sa2.owner_type = 'dealer' AND sa2.owner_id = d.id AND LOWER(TRIM(COALESCE(s2.sim_type, ''))) = ?)";
    $params[] = strtolower($simType);
    $types .= 's';
}

if (($simValidity = trim((string)($_GET['sim_validity'] ?? ''))) !== '') {
    $cleanValidity = preg_replace('/[^0-9]/', '', $simValidity);
    if ($cleanValidity !== '') {
        $whereConditions[] = "EXISTS (SELECT 1 FROM stock_allocations sa2 JOIN sims s2 ON s2.id = sa2.sim_id JOIN sim_validities sv2 ON sv2.id = COALESCE(sa2.sim_validity_id, s2.sim_validity_id) WHERE sa2.owner_type = 'dealer' AND sa2.owner_id = d.id AND CAST(sv2.months AS CHAR) = ?)";
        $params[] = $cleanValidity;
        $types .= 's';
    }
}

if (($paymentStatus = trim((string)($_GET['payment_status'] ?? ''))) !== '') {
    $whereConditions[] = "$dealerPaymentStatusSql = ?";
    $params[] = $paymentStatus;
    $types .= 's';
}

if (($year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT)) !== false && $year) {
    $whereConditions[] = 'YEAR(d.enrolled_date) = ?';
    $params[] = $year;
    $types .= 'i';
}

if (($month = filter_input(INPUT_GET, 'month', FILTER_VALIDATE_INT)) !== false && $month >= 1 && $month <= 12) {
    $whereConditions[] = 'MONTH(d.enrolled_date) = ?';
    $params[] = $month;
    $types .= 'i';
}

if (($dateFrom = trim((string) ($_GET['date_from'] ?? ''))) !== '') {
    $whereConditions[] = 'd.enrolled_date >= ?';
    $params[] = $dateFrom;
    $types .= 's';
}

if (($dateTo = trim((string) ($_GET['date_to'] ?? ''))) !== '') {
    $whereConditions[] = 'd.enrolled_date <= ?';
    $params[] = $dateTo;
    $types .= 's';
}

$givenDate = trim((string)($_GET['given_date'] ?? ''));
if ($givenDate !== '') {
    $givenOperator = strtolower(trim((string)($_GET['given_date_operator'] ?? 'exact')));
    $givenCondition = "EXISTS (SELECT 1 FROM stock_allocations sa2 WHERE sa2.owner_type = 'dealer' AND sa2.owner_id = d.id AND sa2.sim_given_date IS NOT NULL";
    if ($givenOperator === 'year' && preg_match('/^\d{4}$/', $givenDate)) { $givenCondition .= " AND YEAR(sa2.sim_given_date) = ?"; }
    elseif ($givenOperator === 'month' && preg_match('/^\d{4}-\d{2}$/', $givenDate)) { $givenCondition .= " AND DATE_FORMAT(sa2.sim_given_date, '%Y-%m') = ?"; }
    else { $givenCondition .= " AND sa2.sim_given_date = ?"; }
    $givenCondition .= ')';
    $whereConditions[] = $givenCondition;
    $params[] = $givenDate;
    $types .= 's';
}

$activationDate = trim((string)($_GET['activation_date'] ?? ''));
if ($activationDate !== '') {
    $activationOperator = strtolower(trim((string)($_GET['activation_date_operator'] ?? 'exact')));
    $activationCondition = "EXISTS (SELECT 1 FROM stock_allocations sa2 WHERE sa2.owner_type = 'dealer' AND sa2.owner_id = d.id AND sa2.sim_activation_date IS NOT NULL";
    if ($activationOperator === 'year' && preg_match('/^\d{4}$/', $activationDate)) { $activationCondition .= " AND YEAR(sa2.sim_activation_date) = ?"; }
    elseif ($activationOperator === 'month' && preg_match('/^\d{4}-\d{2}$/', $activationDate)) { $activationCondition .= " AND DATE_FORMAT(sa2.sim_activation_date, '%Y-%m') = ?"; }
    else { $activationCondition .= " AND sa2.sim_activation_date = ?"; }
    $activationCondition .= ')';
    $whereConditions[] = $activationCondition;
    $params[] = $activationDate;
    $types .= 's';
}

$whereClause = $whereConditions ? ' WHERE ' . implode(' AND ', $whereConditions) : '';
$paginated = true;
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$pagination = null;

if ($paginated) {
    $countSql = "
        SELECT COUNT(*) AS total
        FROM dealers d
        LEFT JOIN (
            SELECT owner_id, SUM(total_amount) AS total_amount,
                   SUM(amount_paid) AS amount_paid,
                   SUM(GREATEST(0, total_amount - amount_paid)) AS pending_amount
            FROM stock_allocations
            WHERE owner_type = 'dealer' AND (device_id IS NOT NULL OR sim_id IS NOT NULL)
            GROUP BY owner_id
        ) allocation_summary ON allocation_summary.owner_id = d.id
        LEFT JOIN (
            SELECT sa.owner_id, SUM(rh.payment_amount) AS total_amount,
                   SUM(rh.amount_paid + COALESCE(rp.amount_paid, 0)) AS amount_paid,
                   SUM(GREATEST(0, rh.amount_pending - COALESCE(rp.amount_paid, 0))) AS pending_amount
            FROM stock_allocations sa
            INNER JOIN renewal_history rh ON rh.allocation_id = sa.id
                AND rh.action_type IN ('Renew SIM', 'Reactivate SIM', 'Safe Custody')
            LEFT JOIN (
                SELECT source_history_id, SUM(amount_paid) AS amount_paid
                FROM renewal_history
                WHERE action_type = 'Renewal Payment' AND source_balance_updated = 0
                GROUP BY source_history_id
            ) rp ON rp.source_history_id = rh.id
            WHERE sa.owner_type = 'dealer' AND sa.sim_id IS NOT NULL
            GROUP BY sa.owner_id
        ) renewal_summary ON renewal_summary.owner_id = d.id
        $whereClause
    ";
    $countStmt = $conn->prepare($countSql);
    if (!$countStmt) {
        $conn->close();
        sendResponse(false, 'Unable to prepare dealer count query: ' . $conn->error, [], [], 500);
    }
    if ($params) $countStmt->bind_param($types, ...$params);
    if (!$countStmt->execute()) {
        $countStmt->close();
        $conn->close();
        sendResponse(false, 'Unable to count dealers.', [], [], 500);
    }
    $pagination = [
        'total' => (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0),
        'page' => $page,
        'page_size' => $pageSize
    ];
    $pagination['total_pages'] = max(1, (int) ceil($pagination['total'] / $pageSize));
    $countStmt->close();
}

$sql = "
    SELECT 
        d.id, 
        d.dealer_code,
        d.dealer_name, 
        d.user_id,
        d.mobile_no, 
        d.alternate_mobile_no,
        d.location,
        d.delivery_address_line1,
        d.delivery_address_line2,
        d.delivery_city,
        d.delivery_district,
        d.delivery_state,
        d.delivery_pincode,
        d.installation_service_areas,
        d.enrolled_date, 
        d.installation_status,
        d.status,
        d.software,
        d.threshold_amount,
        d.notes,
        (SELECT sa.sim_given_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as sim_given_date,
        (SELECT sa.sim_given_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as given_date,
        (SELECT sa.sim_activation_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as sim_activation_date,
        (SELECT sa.sim_activation_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as activation_date,
        (SELECT CASE WHEN sa.sim_validity_id IS NOT NULL THEN sv.months ELSE NULL END FROM stock_allocations sa LEFT JOIN sim_validities sv ON sv.id = sa.sim_validity_id WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as sim_validity_months,
        (SELECT sa.sim_expiry_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as sim_expiry_date,
        (SELECT sa.sim_expiry_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as expiry_date,
        (SELECT sa.sim_deactivation_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as sim_deactivation_date,
        (SELECT sa.sim_deactivation_date FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as deactivation_date,
        (SELECT sa.sim_status FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL ORDER BY sa.created_at DESC, sa.id DESC LIMIT 1) as sim_status,
        GREATEST(0, COALESCE((SELECT COUNT(DISTINCT device_id) FROM stock_allocations WHERE owner_type='dealer' AND owner_id=d.id AND device_id IS NOT NULL), 0) - COALESCE((SELECT COUNT(DISTINCT sa.device_id) FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.device_id IS NOT NULL AND (EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE cvd.device_id=sa.device_id) OR EXISTS (SELECT 1 FROM stock_transactions st WHERE st.device_id=sa.device_id AND st.from_owner_type=sa.owner_type AND st.from_owner_id=sa.owner_id AND st.id=(SELECT MAX(x.id) FROM stock_transactions x WHERE x.device_id=sa.device_id AND x.from_owner_type=sa.owner_type AND x.from_owner_id=sa.owner_id) AND st.transaction_type='USE'))), 0)) as device_count,
        GREATEST(0, COALESCE((SELECT COUNT(DISTINCT sim_id) FROM stock_allocations WHERE owner_type='dealer' AND owner_id=d.id AND sim_id IS NOT NULL), 0) - COALESCE((SELECT COUNT(DISTINCT sa.sim_id) FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL AND (EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE cvd.sim_id_1=sa.sim_id OR cvd.sim_id_2=sa.sim_id) OR EXISTS (SELECT 1 FROM stock_transactions st WHERE st.sim_id=sa.sim_id AND st.from_owner_type=sa.owner_type AND st.from_owner_id=sa.owner_id AND st.id=(SELECT MAX(x.id) FROM stock_transactions x WHERE x.sim_id=sa.sim_id AND x.from_owner_type=sa.owner_type AND x.from_owner_id=sa.owner_id) AND st.transaction_type='USE'))), 0)) as sim_count,
        COALESCE((SELECT COUNT(DISTINCT device_id) FROM stock_allocations WHERE owner_type='dealer' AND owner_id=d.id AND device_id IS NOT NULL), 0) as total_device_count,
        COALESCE((SELECT COUNT(DISTINCT sim_id) FROM stock_allocations WHERE owner_type='dealer' AND owner_id=d.id AND sim_id IS NOT NULL), 0) as total_sim_count,
        COALESCE((SELECT COUNT(DISTINCT sa.device_id) FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.device_id IS NOT NULL AND (EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE cvd.device_id=sa.device_id) OR EXISTS (SELECT 1 FROM stock_transactions st WHERE st.device_id=sa.device_id AND st.from_owner_type=sa.owner_type AND st.from_owner_id=sa.owner_id AND st.id=(SELECT MAX(x.id) FROM stock_transactions x WHERE x.device_id=sa.device_id AND x.from_owner_type=sa.owner_type AND x.from_owner_id=sa.owner_id) AND st.transaction_type='USE'))), 0) as used_device_count,
        COALESCE((SELECT COUNT(DISTINCT sa.sim_id) FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL AND (EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE cvd.sim_id_1=sa.sim_id OR cvd.sim_id_2=sa.sim_id) OR EXISTS (SELECT 1 FROM stock_transactions st WHERE st.sim_id=sa.sim_id AND st.from_owner_type=sa.owner_type AND st.from_owner_id=sa.owner_id AND st.id=(SELECT MAX(x.id) FROM stock_transactions x WHERE x.sim_id=sa.sim_id AND x.from_owner_type=sa.owner_type AND x.from_owner_id=sa.owner_id) AND st.transaction_type='USE'))), 0) as used_sim_count,
        GREATEST(0, COALESCE((SELECT COUNT(DISTINCT device_id) FROM stock_allocations WHERE owner_type='dealer' AND owner_id=d.id AND device_id IS NOT NULL), 0) - COALESCE((SELECT COUNT(DISTINCT sa.device_id) FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.device_id IS NOT NULL AND (EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE cvd.device_id=sa.device_id) OR EXISTS (SELECT 1 FROM stock_transactions st WHERE st.device_id=sa.device_id AND st.from_owner_type=sa.owner_type AND st.from_owner_id=sa.owner_id AND st.id=(SELECT MAX(x.id) FROM stock_transactions x WHERE x.device_id=sa.device_id AND x.from_owner_type=sa.owner_type AND x.from_owner_id=sa.owner_id) AND st.transaction_type='USE'))), 0)) as available_device_count,
        GREATEST(0, COALESCE((SELECT COUNT(DISTINCT sim_id) FROM stock_allocations WHERE owner_type='dealer' AND owner_id=d.id AND sim_id IS NOT NULL), 0) - COALESCE((SELECT COUNT(DISTINCT sa.sim_id) FROM stock_allocations sa WHERE sa.owner_type='dealer' AND sa.owner_id=d.id AND sa.sim_id IS NOT NULL AND (EXISTS (SELECT 1 FROM customer_vehicle_details cvd WHERE cvd.sim_id_1=sa.sim_id OR cvd.sim_id_2=sa.sim_id) OR EXISTS (SELECT 1 FROM stock_transactions st WHERE st.sim_id=sa.sim_id AND st.from_owner_type=sa.owner_type AND st.from_owner_id=sa.owner_id AND st.id=(SELECT MAX(x.id) FROM stock_transactions x WHERE x.sim_id=sa.sim_id AND x.from_owner_type=sa.owner_type AND x.from_owner_id=sa.owner_id) AND st.transaction_type='USE'))), 0)) as available_sim_count,
        $dealerTotalAmountSql as total_amount,
        $dealerAmountPaidSql as amount_paid,
        $dealerPendingAmountSql as pending_amount,
        $dealerPaymentStatusSql as payment_status,
        COALESCE((SELECT sas.minimum_device_count FROM stock_alert_settings sas WHERE sas.owner_type='dealer' AND sas.owner_id=d.id LIMIT 1), 0) as minimum_device_count,
        COALESCE((SELECT sas.minimum_sim_count FROM stock_alert_settings sas WHERE sas.owner_type='dealer' AND sas.owner_id=d.id LIMIT 1), 0) as minimum_sim_count,
        (SELECT GROUP_CONCAT(DISTINCT dt.device_type SEPARATOR '||')
         FROM stock_allocations sa
         JOIN devices dev ON dev.id = sa.device_id
         JOIN device_types dt ON dt.id = dev.device_model_id
         WHERE sa.owner_type = 'dealer' AND sa.owner_id = d.id) as allocated_device_models,
        (SELECT GROUP_CONCAT(DISTINCT s.sim_type SEPARATOR '||')
         FROM stock_allocations sa
         JOIN sims s ON s.id = sa.sim_id
         WHERE sa.owner_type = 'dealer' AND sa.owner_id = d.id AND s.sim_type IS NOT NULL AND s.sim_type != '') as allocated_sim_types,
        (SELECT GROUP_CONCAT(DISTINCT sv.months SEPARATOR '||')
         FROM stock_allocations sa
         JOIN sims s ON s.id = sa.sim_id
         JOIN sim_validities sv ON sv.id = COALESCE(sa.sim_validity_id, s.sim_validity_id)
         WHERE sa.owner_type = 'dealer' AND sa.owner_id = d.id) as allocated_sim_validities,
        (SELECT GROUP_CONCAT(DISTINCT sa.software SEPARATOR '||')
         FROM stock_allocations sa
         WHERE sa.owner_type = 'dealer' AND sa.owner_id = d.id AND sa.software IS NOT NULL AND sa.software != '') as allocated_platforms
    FROM dealers d
    LEFT JOIN (
        SELECT
            owner_id,
            SUM(total_amount) AS total_amount,
            SUM(amount_paid) AS amount_paid,
            SUM(GREATEST(0, total_amount - amount_paid)) AS pending_amount
        FROM stock_allocations
        WHERE owner_type = 'dealer'
          AND (device_id IS NOT NULL OR sim_id IS NOT NULL)
        GROUP BY owner_id
    ) allocation_summary ON allocation_summary.owner_id = d.id
    LEFT JOIN (
        SELECT
            sa.owner_id,
            SUM(rh.payment_amount) AS total_amount,
            SUM(rh.amount_paid + COALESCE(rp.amount_paid, 0)) AS amount_paid,
            SUM(GREATEST(0, rh.amount_pending - COALESCE(rp.amount_paid, 0))) AS pending_amount
        FROM stock_allocations sa
        INNER JOIN renewal_history rh
            ON rh.allocation_id = sa.id
           AND rh.action_type IN ('Renew SIM', 'Reactivate SIM', 'Safe Custody')
        LEFT JOIN (
            SELECT source_history_id, SUM(amount_paid) AS amount_paid
            FROM renewal_history
            WHERE action_type = 'Renewal Payment'
              AND source_balance_updated = 0
            GROUP BY source_history_id
        ) rp ON rp.source_history_id = rh.id
        WHERE sa.owner_type = 'dealer'
          AND sa.sim_id IS NOT NULL
        GROUP BY sa.owner_id
    ) renewal_summary ON renewal_summary.owner_id = d.id
    $whereClause
    ORDER BY d.dealer_name ASC, d.id ASC
";

$dataParams = $params;
$dataTypes = $types;
if ($paginated) {
    $sql .= ' LIMIT ? OFFSET ?';
    $dataParams[] = $pageSize;
    $dataParams[] = ($page - 1) * $pageSize;
    $dataTypes .= 'ii';
}

$stmt = $conn->prepare($sql);
if (!$stmt) {
    sendResponse(false, 'Unable to fetch dealers: ' . $conn->error, [], [], 500);
}
if ($dataParams) {
    $stmt->bind_param($dataTypes, ...$dataParams);
}
if (!$stmt->execute()) {
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to fetch dealers.', [], [], 500);
}
$result = $stmt->get_result();

$dealerIds = [];
$dealerRows = [];
while ($result && ($row = $result->fetch_assoc())) {
    $dealerIds[] = (int) $row['id'];
    $dealerRows[] = $row;
}

$simsByDealer = [];
$softwareByDealer = [];
if (!empty($dealerIds)) {
    $dealerIdList = implode(',', array_map('intval', $dealerIds));
    $simDetailsSql = "
        SELECT sa.owner_id, sa.id AS allocation_id, s.sim_no, s.sim_type,
               sa.software, sa.sim_given_date, sa.sim_activation_date,
               COALESCE(sa.sim_validity_id, s.sim_validity_id) AS sim_validity_id,
               v.months AS sim_validity_months, sa.sim_expiry_date,
               sa.sim_deactivation_date, COALESCE(sa.sim_status, 'Available') AS sim_status
        FROM stock_allocations sa
        INNER JOIN sims s ON s.id = sa.sim_id
        LEFT JOIN sim_validities v ON v.id = COALESCE(sa.sim_validity_id, s.sim_validity_id)
        WHERE sa.owner_type = 'dealer' AND sa.owner_id IN ({$dealerIdList})
        ORDER BY sa.owner_id, sa.id ASC
    ";
    $simDetailsResult = $conn->query($simDetailsSql);
    if ($simDetailsResult) {
        while ($sim = $simDetailsResult->fetch_assoc()) {
            $ownerId = (int) $sim['owner_id'];
            $simsByDealer[$ownerId][] = [
                'allocation_id' => (int) $sim['allocation_id'],
                'sim_no' => $sim['sim_no'],
                'sim_type' => $sim['sim_type'],
                'software' => $sim['software'],
                'given_date' => $sim['sim_given_date'],
                'activation_date' => $sim['sim_activation_date'],
                'sim_validity_id' => $sim['sim_validity_id'] !== null ? (int) $sim['sim_validity_id'] : null,
                'validity_months' => $sim['sim_validity_months'] !== null ? (int) $sim['sim_validity_months'] : null,
                'expiry_date' => $sim['sim_expiry_date'],
                'deactivation_date' => $sim['sim_deactivation_date'],
                'status' => $sim['sim_status']
            ];
        }
    }

    $swRes = $conn->query("SELECT dealer_id, software FROM dealer_software WHERE dealer_id IN ({$dealerIdList}) ORDER BY id ASC");
    if ($swRes) {
        while ($swRow = $swRes->fetch_assoc()) {
            $dId = (int) $swRow['dealer_id'];
            $softwareByDealer[$dId][] = $swRow['software'];
        }
    }
}

$dealers = [];
foreach ($dealerRows as $row) {
        $row['sims'] = $simsByDealer[(int) $row['id']] ?? [];
        $minDev = (int) ($row['minimum_device_count'] ?? 0);
        $availDev = (int) ($row['available_device_count'] ?? 0);
        if ($minDev > 0) {
            if ($availDev < $minDev) {
                $row['device_alert_status'] = 'ALERT';
            } elseif ($availDev === $minDev) {
                $row['device_alert_status'] = 'WARNING';
            } else {
                $row['device_alert_status'] = 'SAFE';
            }
        } else {
            $row['device_alert_status'] = 'SAFE';
        }

        $assignedSw = $softwareByDealer[(int)$row['id']] ?? [];
        if (!empty($assignedSw)) {
            $row['software_list'] = $assignedSw;
            $row['software'] = implode(', ', $assignedSw);
        } else {
            $swList = !empty($row['software']) ? array_values(array_filter(array_map('trim', explode(',', $row['software'])))) : [];
            $row['software_list'] = $swList;
        }

        $platformsList = [];
        if (!empty($row['software'])) {
            foreach (explode(',', $row['software']) as $p) {
                $p = trim($p);
                if ($p !== '' && !in_array($p, $platformsList, true)) {
                    $platformsList[] = $p;
                }
            }
        }
        if (!empty($row['allocated_platforms'])) {
            foreach (explode('||', $row['allocated_platforms']) as $p) {
                $p = trim($p);
                if ($p !== '' && !in_array($p, $platformsList, true)) {
                    $platformsList[] = $p;
                }
            }
        }
        $row['platforms'] = $platformsList;
        $row['device_models'] = !empty($row['allocated_device_models']) ? array_values(array_filter(array_map('trim', explode('||', $row['allocated_device_models'])))) : [];
        $row['sim_types'] = !empty($row['allocated_sim_types']) ? array_values(array_filter(array_map('trim', explode('||', $row['allocated_sim_types'])))) : [];
        $row['sim_validities'] = !empty($row['allocated_sim_validities']) ? array_values(array_filter(array_map('trim', explode('||', $row['allocated_sim_validities'])))) : [];

        $dealers[] = $row;
}

$responseData = ["dealers" => $dealers];
if ($paginated) $responseData['pagination'] = $pagination;
sendResponse(true, "Dealers fetched successfully", $responseData);

$stmt->close();
$conn->close();
?>
