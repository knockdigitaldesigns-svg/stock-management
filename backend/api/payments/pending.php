<?php

require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/renewal_history.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

requirePermission('pending_payments.view');

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(false, 'Database connection failed', [], [], 500);
}

try {
    ensureRenewalHistoryPaymentActionType($conn);
} catch (Throwable $error) {
    sendResponse(false, 'Unable to prepare renewal payment totals: ' . $error->getMessage(), [], [], 500);
}

$rows = [];
$allocationRows = [];
$customerRows = [];
$renewalRows = [];
$cashCollectionRows = [];
$courierRows = [];

/*
|--------------------------------------------------------------------------
| 1. CUSTOMER PENDING PAYMENTS
|--------------------------------------------------------------------------
|
| Pending:
| - Pending
| - Not Paid
| - Partially Paid
|
*/

$customerSql = "
    SELECT
        cp.id,
        cp.customer_id,
        DATE(cp.created_at) AS payment_date,
        c.username,
        cp.total_sale_amount,
        cp.total_amount,
        cp.amount_paid,
        cp.amount_pending,
        cp.payment_status
    FROM customer_payments cp
    INNER JOIN customers c
        ON c.id = cp.customer_id
    ORDER BY cp.created_at DESC, cp.id DESC
";

$customerResult = $conn->query($customerSql);
if (!$customerResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to fetch customer payment totals: ' . $error, [], [], 500);
}

while ($row = $customerResult->fetch_assoc()) {
    $totalAmount = (float)($row['total_amount'] ?? $row['total_sale_amount'] ?? 0);
    $amountPaid = (float)($row['amount_paid'] ?? 0);
    $pendingAmount = max(0, (float)($row['amount_pending'] ?? ($totalAmount - $amountPaid)));
    $displayStatus = $totalAmount <= 0
        ? 'No Payment Required'
        : ($pendingAmount <= 0 ? 'Paid' : ($amountPaid > 0 ? 'Partially Paid' : 'Pending'));
    $customerRow = [
        'id' => (int)$row['id'],
        'category' => 'Customer',
        'name' => $row['username'] ?? '',
        'type' => 'Customer',
        'reference' => 'Customer #' . (int)$row['customer_id'],
        'date' => $row['payment_date'] ?? null,
        'total_amount' => $totalAmount,
        'amount_paid' => $amountPaid,
        'pending_amount' => $pendingAmount,
        'status_group' => $displayStatus,
        'display_status' => $displayStatus
    ];
    $customerRows[] = $customerRow;
    if ($totalAmount > 0 && $pendingAmount > 0) {
        $rows[] = $customerRow;
    }
}

/*
|--------------------------------------------------------------------------
| 2. SIM RENEWAL PENDING PAYMENTS
|--------------------------------------------------------------------------
*/

$renewalSql = "
    SELECT
        rh.id,
        rh.renewal_id,
        rh.customer_id,
        rh.action_type,
        rh.action_date,
        rh.payment_amount,
        rh.amount_paid,
        rh.amount_pending,
        COALESCE(d.dealer_name, t.technician_name, c.username, 'Renewal') AS recipient_name,
        COALESCE(renewal_payment.amount_paid, 0) AS additional_amount_paid
    FROM renewal_history rh
    LEFT JOIN stock_allocations sa ON sa.id = rh.allocation_id
    LEFT JOIN dealers d ON sa.owner_type = 'dealer' AND sa.owner_id = d.id
    LEFT JOIN technicians t ON sa.owner_type = 'technician' AND sa.owner_id = t.id
    LEFT JOIN customers c ON c.id = rh.customer_id
    LEFT JOIN (
        SELECT source_history_id, SUM(amount_paid) AS amount_paid
        FROM renewal_history
        WHERE action_type = 'Renewal Payment'
          AND source_balance_updated = 0
        GROUP BY source_history_id
    ) renewal_payment ON renewal_payment.source_history_id = rh.id
    WHERE rh.action_type IN ('Renew SIM', 'Reactivate SIM', 'Safe Custody')
      AND rh.payment_amount > 0
      AND rh.undone_at IS NULL
    ORDER BY rh.action_date DESC, rh.id DESC
";

$renewalResult = $conn->query($renewalSql);
if (!$renewalResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to fetch renewal payment totals: ' . $error, [], [], 500);
}

while ($row = $renewalResult->fetch_assoc()) {
    $totalAmount = (float) ($row['payment_amount'] ?? 0);
    $amountPaid = (float) ($row['amount_paid'] ?? 0) + (float) ($row['additional_amount_paid'] ?? 0);
    $pendingAmount = max(0, (float) ($row['amount_pending'] ?? 0) - (float) ($row['additional_amount_paid'] ?? 0));
    $displayStatus = $pendingAmount <= 0
        ? 'Paid'
        : ($amountPaid > 0 ? 'Partially Paid' : 'Pending');
    $renewalRow = [
        'id' => (int) $row['id'],
        'category' => 'Renewal',
        'name' => $row['recipient_name'] ?? '',
        'type' => (string) $row['action_type'],
        'reference' => 'Renewal #' . (int) $row['renewal_id'],
        'date' => $row['action_date'] ?? null,
        'total_amount' => $totalAmount,
        'amount_paid' => $amountPaid,
        'pending_amount' => $pendingAmount,
        'status_group' => $displayStatus,
        'display_status' => $displayStatus
    ];
    $renewalRows[] = $renewalRow;
    if ($totalAmount > 0 && $pendingAmount > 0) {
        $rows[] = $renewalRow;
    }
}

$allocationSql = "
    SELECT
        sa.id,
        sa.owner_type,
        sa.owner_id,
        sa.allocation_date,
        COALESCE(sa.total_amount, 0) AS total_payment_amount,
        COALESCE(sa.amount_paid, 0) AS total_amount_paid,
        GREATEST(0, COALESCE(sa.total_amount, 0) - COALESCE(sa.amount_paid, 0)) AS total_amount_pending,

        CASE
            WHEN sa.owner_type = 'dealer'
                THEN d.dealer_name
            WHEN sa.owner_type = 'technician'
                THEN t.technician_name
            ELSE 'Unknown'
        END AS owner_name

    FROM stock_allocations sa

    LEFT JOIN dealers d
        ON sa.owner_type = 'dealer'
        AND sa.owner_id = d.id

    LEFT JOIN technicians t
        ON sa.owner_type = 'technician'
        AND sa.owner_id = t.id

    WHERE sa.owner_type IN ('dealer', 'technician')
      AND (sa.device_id IS NOT NULL OR sa.sim_id IS NOT NULL)

    ORDER BY sa.allocation_date DESC, sa.id DESC
";

$allocationResult = $conn->query($allocationSql);
if (!$allocationResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to fetch allocation payment totals: ' . $error, [], [], 500);
}

while ($row = $allocationResult->fetch_assoc()) {
    $ownerType = strtolower((string)($row['owner_type'] ?? ''));

    $category = $ownerType === 'dealer'
        ? 'Dealer'
        : 'Technician';

    $totalAmount = (float)($row['total_payment_amount'] ?? 0);
    $amountPaid = (float)($row['total_amount_paid'] ?? 0);
    $pendingAmount = (float)($row['total_amount_pending'] ?? 0);
    $displayStatus = $totalAmount <= 0
        ? 'No Payment Required'
        : ($pendingAmount <= 0 ? 'Paid' : ($amountPaid > 0 ? 'Partially Paid' : 'Pending'));

    $allocationRow = [
        'id' => (int)$row['id'],
        'category' => $category,
        'name' => $row['owner_name'] ?? '',
        'type' => $category,
        'reference' => 'Allocation #' . (int)$row['id'],
        'date' => $row['allocation_date'] ?? null,
        'total_amount' => $totalAmount,
        'amount_paid' => $amountPaid,
        'pending_amount' => $pendingAmount,
        'status_group' => $displayStatus,
        'display_status' => $displayStatus
    ];

    $allocationRows[] = $allocationRow;
    if ($totalAmount > 0 && $pendingAmount > 0) {
        $rows[] = $allocationRow;
    }
}

/*
|--------------------------------------------------------------------------
| 3. DEALER / TECHNICIAN CASH COLLECTIONS
|--------------------------------------------------------------------------
*/

$cashCollectionSql = "
    SELECT
        ccc.id,
        ccc.recipient_type,
        ccc.amount_collected,
        ccc.amount_remitted,
        ccc.pending_amount,
        ci.installation_date,
        c.username,
        CASE
            WHEN ccc.recipient_type = 'Dealer' THEN d.dealer_name
            WHEN ccc.recipient_type = 'Technician' THEN t.technician_name
            ELSE 'Unknown'
        END AS recipient_name
    FROM customer_cash_collections ccc
    INNER JOIN customers c ON c.id = ccc.customer_id
    INNER JOIN customer_installations ci ON ci.id = ccc.installation_id
    LEFT JOIN dealers d ON ccc.recipient_type = 'Dealer' AND ccc.recipient_id = d.id
    LEFT JOIN technicians t ON ccc.recipient_type = 'Technician' AND ccc.recipient_id = t.id
    WHERE ccc.recipient_type IN ('Dealer', 'Technician')
    ORDER BY ci.installation_date DESC, ccc.id DESC
";

$cashCollectionResult = $conn->query($cashCollectionSql);
if (!$cashCollectionResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to fetch cash collection totals: ' . $error, [], [], 500);
}

while ($row = $cashCollectionResult->fetch_assoc()) {
    $totalAmount = (float) ($row['amount_collected'] ?? 0);
    $amountPaid = (float) ($row['amount_remitted'] ?? 0);
    $pendingAmount = max(0, (float) ($row['pending_amount'] ?? 0));
    $displayStatus = $pendingAmount <= 0
        ? 'Paid'
        : ($amountPaid > 0 ? 'Partially Paid' : 'Pending');
    $ownerType = (string) ($row['recipient_type'] ?? '');
    $cashCollectionRow = [
        'id' => (int) $row['id'],
        'category' => 'Cash Collection',
        'name' => $row['recipient_name'] ?? '',
        'type' => $ownerType . ' Cash Collection - ' . ($row['username'] ?? 'Customer'),
        'reference' => 'Cash Collection #' . (int) $row['id'],
        'date' => $row['installation_date'] ?? null,
        'total_amount' => $totalAmount,
        'amount_paid' => $amountPaid,
        'pending_amount' => $pendingAmount,
        'status_group' => $displayStatus,
        'display_status' => $displayStatus
    ];
    $cashCollectionRows[] = $cashCollectionRow;
    if ($pendingAmount > 0) {
        $rows[] = $cashCollectionRow;
    }
}

/*
|--------------------------------------------------------------------------
| 4. COURIER PENDING PAYMENTS
|--------------------------------------------------------------------------
*/

$courierSql = "
    SELECT
        cr.id,
        cr.courier_date,
        cr.courier_to_person,
        cr.payment_amount,
        cr.payment_status,
        cr.approval_status,
        COALESCE(
            NULLIF(cr.delivery_recipient_name, ''),
            CASE
                WHEN cr.courier_to_person = 'Dealer' THEN d.dealer_name
                WHEN cr.courier_to_person = 'Technician' THEN t.technician_name
                WHEN cr.courier_to_person = 'Customer' THEN c.username
                ELSE 'Courier Recipient'
            END
        ) AS recipient_name
    FROM courier_requests cr
    LEFT JOIN dealers d ON d.id = cr.dealer_id
    LEFT JOIN technicians t ON t.id = cr.technician_id
    LEFT JOIN customers c ON c.id = cr.customer_id
    WHERE COALESCE(cr.payment_amount, 0) > 0
      AND cr.approval_status <> 'Rejected'
    ORDER BY cr.courier_date DESC, cr.id DESC
";

$courierResult = $conn->query($courierSql);
if (!$courierResult) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Failed to fetch courier payment totals: ' . $error, [], [], 500);
}

while ($row = $courierResult->fetch_assoc()) {
    $totalAmount = (float) ($row['payment_amount'] ?? 0);
    $isPaid = ($row['payment_status'] ?? '') === 'Paid';
    $amountPaid = $isPaid ? $totalAmount : 0;
    $pendingAmount = $isPaid ? 0 : $totalAmount;
    $courierRow = [
        'id' => (int) $row['id'],
        'category' => 'Courier',
        'name' => $row['recipient_name'] ?? '',
        'type' => 'Courier to ' . ($row['courier_to_person'] ?? 'Recipient'),
        'reference' => 'Courier #' . (int) $row['id'],
        'date' => $row['courier_date'] ?? null,
        'total_amount' => $totalAmount,
        'amount_paid' => $amountPaid,
        'pending_amount' => $pendingAmount,
        'status_group' => $isPaid ? 'Paid' : 'Pending',
        'display_status' => $isPaid ? 'Paid' : 'Pending'
    ];
    $courierRows[] = $courierRow;
    if ($pendingAmount > 0) {
        $rows[] = $courierRow;
    }
}

/*
|--------------------------------------------------------------------------
| 5. SORT ALL RECORDS TOGETHER BY DATE DESC
|--------------------------------------------------------------------------
*/

usort($rows, function ($a, $b) {
    $dateA = $a['date'] ?? '';
    $dateB = $b['date'] ?? '';

    if ($dateA === $dateB) {
        return $b['id'] <=> $a['id'];
    }

    return strcmp($dateB, $dateA);
});

sendResponse(
    true,
    'Pending payments fetched successfully',
    [
        'rows' => $rows,
        'allocation_rows' => $allocationRows,
        'customer_rows' => $customerRows,
        'renewal_rows' => $renewalRows,
        'cash_collection_rows' => $cashCollectionRows,
        'courier_rows' => $courierRows,
        'count' => count($rows)
    ]
);

$conn->close();
?>