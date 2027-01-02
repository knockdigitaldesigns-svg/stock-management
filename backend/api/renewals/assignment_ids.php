<?php
require_once __DIR__ . '/assignment_common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$assignmentStatus = trim((string) ($_GET['assignment_status'] ?? 'unassigned'));
if (!in_array($assignmentStatus, ['unassigned', 'assigned', 'all'], true)) {
    $conn->close();
    sendResponse(false, 'Invalid assignment status filter.', [], [], 400);
}
requireRenewalDistributionAccess(
    $conn,
    $assignmentStatus === 'unassigned'
        ? ['customer_renewals.assign']
        : ($assignmentStatus === 'assigned'
            ? ['customer_renewals.transfer']
            : ['customer_renewals.assign', 'customer_renewals.transfer'])
);
ensureRenewalTables($conn);
$assigneeId = renewalListAssigneeId($conn, $_GET);
$filterQuery = renewalListFilters($_GET, $assigneeId);
$condition = $filterQuery['condition'];
$params = $filterQuery['params'];
$types = $filterQuery['types'];
if ($assignmentStatus !== 'all') {
    $condition .= $condition === '' ? ' WHERE ' : ' AND ';
    if ($assignmentStatus === 'unassigned') {
        $condition .= 'cr.assigned_user_id IS NULL';
    } else {
        $condition .= 'cr.assigned_user_id IS NOT NULL';
    }
}
$sql = 'SELECT DISTINCT cr.id, cr.assigned_user_id
    FROM customer_renewals cr
    INNER JOIN customers c ON c.id = cr.customer_id
    INNER JOIN customer_vehicle_details cv ON cv.id = cr.vehicle_id AND cv.customer_id = c.id
    LEFT JOIN device_types dt ON dt.id = cv.device_model_id
    LEFT JOIN customer_installations ci ON ci.vehicle_id = cv.id AND ci.customer_id = c.id'
    . $condition . ' ORDER BY cr.id DESC';
$stmt = $conn->prepare($sql);
if (!$stmt) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to prepare filtered renewals selection: ' . $error, [], [], 500);
}
renewalBind($stmt, $types, $params);
if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to load filtered renewals selection: ' . $error, [], [], 500);
}
$result = $stmt->get_result();
$renewals = [];
while ($row = $result->fetch_assoc()) {
    $renewals[] = [
        'id' => (int) $row['id'],
        'assigned_user_id' => $row['assigned_user_id'] === null ? null : (int) $row['assigned_user_id']
    ];
}
$stmt->close();
$conn->close();

sendResponse(true, 'Filtered renewals selected successfully.', [
    'renewals' => $renewals,
    'total' => count($renewals)
]);
?>
