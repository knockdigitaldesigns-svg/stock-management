<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

requirePermission('permissions.view');
ensurePermissionDefinitions([
    'courier.view', 'courier.add', 'courier.edit', 'courier.delete', 'courier.approve',
    'stock_management.edit', 'stock_management.delete',
    'stock_transfer.edit', 'stock_transfer.delete',
    'reports.export', 'renewals.delete',
    'dealer_sim_activation.view', 'dealer_sim_activation.edit', 'dealer_sim_activation.delete',
    'dealer_sim_activation.edit_activated', 'dealer_sim_activation.undo',
    'dealer_sim_activation.import', 'dealer_sim_activation.activate', 'dealers.import', 'technicians.import',
    'support.view', 'support.add', 'support.edit', 'support.delete',
    'support.assign', 'support.close', 'support.qa.view', 'support.qa.manage',
    'crm_leads.view', 'crm_leads.assign',
    'crm_leads.transfer', 'crm_leads.transfer_bulk', 'crm_leads.transfer_history',
    'crm_pipelines.view', 'crm_pipelines.add', 'crm_pipelines.edit', 'crm_pipelines.delete',
    'crm_campaigns.view', 'crm_campaigns.add', 'crm_campaigns.edit', 'crm_campaigns.delete',
    'crm_lead_status.view', 'crm_lead_status.add', 'crm_lead_status.edit', 'crm_lead_status.activate',
    'crm_closures.view', 'crm_closures.edit',
    'crm_rejected_vehicles.view',
    'crm_installations.view', 'crm_installations.assign', 'crm_installations.manage',
    'crm_notifications.view',
    'employee_working_reports.view', 'employee_working_reports.own.view',
    'employee_working_reports.download',
    'devices.delete_advanced', 'sims.delete_advanced',
    'stock.delete_dealer_allocation', 'stock.edit_sim_given_date',
    'customer_payment_verification.review',
    'customer_payment_verification.approve',
    'customer_payment_verification.reject',
    'customer_payment_verification.delete',
    'customer_verification.delete_draft',
    'renewal_verification.review',
    'renewal_verification.approve',
    'renewal_verification.reject',
    'cash_collections.settle',
    'pending_payments.view', 'pending_payments.export',
    'personnel_assets.view',
    'customer_renewals.renew', 'customer_renewals.history',
    'customer_renewals.assign', 'customer_renewals.transfer',
    'customer_renewals.undo_request',
    'renewal_followups.view', 'renewal_followups.add',
    'renewal_followup_statuses.view', 'renewal_followup_statuses.add',
    'renewal_followup_statuses.edit', 'renewal_followup_statuses.activate',
    'customers.update', 'users.status',
    'users.reset_password', 'users.reveal_credential',
    'devices.export', 'sims.export', 'dealers.export', 'technicians.export', 'stock.export',
    'attendance.view', 'attendance.settings', 'attendance.self.view'
]);

$db = new Database();
$conn = $db->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed', [], [], 500);
}

$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$countResult = $conn->query('SELECT COUNT(*) AS total FROM permissions');
if (!$countResult) {
    $conn->close();
    sendResponse(false, 'Failed to count permissions.', [], [], 500);
}
$total = (int) ($countResult->fetch_assoc()['total'] ?? 0);
$offset = ($page - 1) * $pageSize;
$stmt = $conn->prepare('SELECT id, permission_key, permission_name, module, action FROM permissions ORDER BY module ASC, permission_name ASC, id ASC LIMIT ? OFFSET ?');
if (!$stmt) {
    $conn->close();
    sendResponse(false, 'Failed to prepare permission query.', [], [], 500);
}
$stmt->bind_param('ii', $pageSize, $offset);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Failed to fetch permissions.', [], [], 500);
}
$result = $stmt->get_result();
$permissions = [];
while ($row = $result->fetch_assoc()) {
    $permissions[] = $row;
}
$stmt->close();
$conn->close();

sendResponse(true, 'Permissions fetched successfully', [
    'permissions' => $permissions,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
?>
