<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/customer_payment_verification.php';
handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') sendResponse(false, 'Method not allowed.', [], [], 405);
$reviewer = requireRenewalVerificationReviewer();
$reviewerId = (int)($reviewer['user_id'] ?? 0);
$canApprove = userHasPermission($reviewerId, 'renewal_verification.approve');
$canReject = userHasPermission($reviewerId, 'renewal_verification.reject');
$status = trim((string)($_GET['status'] ?? 'Pending Verification'));
$search = trim((string)($_GET['search'] ?? ''));
$allowedStatuses = ['Pending Verification', 'Approved', 'Rejected'];
if (!in_array($status, $allowedStatuses, true)) sendResponse(false, 'Invalid verification status.', [], [], 400);
$page = max(1, (int)($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int)($_GET['page_size'] ?? 10)));
$offset = ($page - 1) * $pageSize;
$conn = (new Database())->getConnection();
if (!$conn) sendResponse(false, 'Database connection failed.', [], [], 500);
try {
    ensureRenewalTables($conn);
    $pattern = '%' . $search . '%';
    $baseFrom = " FROM renewal_action_verification_requests r
        INNER JOIN users submitter ON submitter.id = r.submitter_user_id
        LEFT JOIN users reviewer ON reviewer.id = r.reviewer_user_id
        LEFT JOIN customer_renewals cr ON cr.id = r.renewal_id
        LEFT JOIN customers c ON c.id = cr.customer_id
        LEFT JOIN customer_vehicle_details cv ON cv.id = cr.vehicle_id
        WHERE r.status = ?
          AND (? = '' OR r.action_type LIKE ? OR r.payload LIKE ?
               OR submitter.employee_name LIKE ? OR submitter.username LIKE ?
               OR c.username LIKE ? OR cv.vehicle_no LIKE ?
               OR cv.sim_no_1 LIKE ? OR cv.imei_no LIKE ?)";
    $countStmt = $conn->prepare('SELECT COUNT(*) AS total' . $baseFrom);
    if (!$countStmt) throw new RuntimeException('Unable to prepare renewal verification count query.');
    $countStmt->bind_param('ssssssssss', $status, $search, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern, $pattern);
    if (!$countStmt->execute()) {
        $countStmt->close();
        throw new RuntimeException('Unable to count renewal verification requests.');
    }
    $total = (int)($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
    $countStmt->close();

    $stmt = $conn->prepare(
        'SELECT r.id, r.renewal_id, r.request_type, r.action_type, r.payload, r.status,
                r.submitter_user_id, r.reviewer_user_id, r.submitted_at, r.decided_at,
                r.rejection_reason, submitter.employee_name AS submitted_by,
                reviewer.employee_name AS reviewed_by, c.username AS customer_name,
                c.primary_mobile_no, cv.vehicle_no, cr.sim_status AS current_sim_status,
                cv.sim_no_1 AS current_sim_no, cv.imei_no AS current_imei_no,
                cr.validity_months AS current_validity_months,
                cr.next_renewal_date AS current_next_renewal_date,
                cr.installation_date AS current_installation_date
         ' . $baseFrom . '
         ORDER BY r.submitted_at DESC, r.id DESC
         LIMIT ? OFFSET ?'
    );
    if (!$stmt) throw new RuntimeException('Unable to prepare renewal verification queue query.');
    $stmt->bind_param(
        'ssssssssssii',
        $status,
        $search,
        $pattern,
        $pattern,
        $pattern,
        $pattern,
        $pattern,
        $pattern,
        $pattern,
        $pattern,
        $pageSize,
        $offset
    );
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load renewal verification requests.');
    }
    $result = $stmt->get_result();
    $requests = [];
    while ($row = $result->fetch_assoc()) {
        $requestPayload = json_decode((string)$row['payload'], true);
        if (!is_array($requestPayload)) throw new RuntimeException('A saved renewal verification request could not be read.');
        $actionType = (string)($row['action_type'] ?? '');
        $oldStatus = (string)($row['current_sim_status'] ?? '');
        $oldValidity = (int)($row['current_validity_months'] ?? 0);
        $oldNextRenewal = (string)($row['current_next_renewal_date'] ?? '');
        $oldInstallation = (string)($row['current_installation_date'] ?? '');
        $newStatus = $oldStatus;
        $newValidity = (int)($requestPayload['validity_months'] ?? $oldValidity);
        $newNextRenewal = $oldNextRenewal;
        $actionDate = trim((string)($requestPayload['action_date']
            ?? $requestPayload['reactivation_date']
            ?? $requestPayload['installation_date']
            ?? ''));
        if (in_array($actionType, ['Renew SIM', 'Reactivate SIM'], true)) {
            $newStatus = $actionType === 'Renew SIM' ? 'Renewed' : 'Active';
            if ($oldNextRenewal !== '' && $newValidity > 0) {
                $newNextRenewal = renewalAddCalendarMonths($oldNextRenewal, $newValidity);
            }
        } elseif ($actionType === 'Deactivate SIM') {
            $newStatus = 'Deactive';
        } elseif ($actionType === 'Safe Custody') {
            $newStatus = 'Safe Custody';
        }
        $renewalDetails = [
            'Action' => $actionType,
            'Old SIM Status' => $oldStatus,
            'New SIM Status' => $newStatus,
            'Old Validity' => $oldValidity > 0 ? $oldValidity . ' months' : '—',
            'New Validity' => $newValidity > 0 ? $newValidity . ' months' : '—',
            'Old Next Renewal Date' => $oldNextRenewal,
            'New Next Renewal Date' => $newNextRenewal,
            'Installation Date' => $oldInstallation,
            'Action Date' => $actionDate ?: '—',
            'Expired to Safe Custody Days' => $requestPayload['expired_to_safe_days'] ?? '—',
            'Safe Custody to Deactive Days' => $requestPayload['safe_to_deactive_days'] ?? '—'
        ];
        $totalAmount = is_numeric($requestPayload['payment_amount'] ?? null)
            ? (float)$requestPayload['payment_amount']
            : 0;
        $amountPaid = is_numeric($requestPayload['amount_paid'] ?? null)
            ? (float)$requestPayload['amount_paid']
            : 0;
        $pendingAmount = max(0, $totalAmount - $amountPaid);
        $paymentDetails = [
            'Renewal Total Amount' => $totalAmount,
            'Amount Paid' => $amountPaid,
            'Pending Amount' => $pendingAmount,
            'Payment Status' => (string)($requestPayload['payment_status'] ?? (
                $pendingAmount <= 0 && $totalAmount > 0
                    ? 'Paid'
                    : ($amountPaid > 0 ? 'Partially Paid' : 'Not Paid')
            )),
            'Payment Mode' => (string)($requestPayload['payment_mode'] ?? '—'),
            'Transaction ID' => (string)($requestPayload['transaction_id'] ?? '—'),
            'Payment Date' => (string)($requestPayload['payment_date'] ?? '—')
        ];
        $requestPayload['renewal_details'] = $renewalDetails;
        $requestPayload['payment_details'] = $paymentDetails;
        $paymentEntries = is_array($requestPayload['payment_entries'] ?? null)
            ? $requestPayload['payment_entries']
            : [];
        $reviewPaymentEntries = [];
        foreach ($paymentEntries as $entry) {
            if (!is_array($entry)) continue;
            $transactionType = (string)($entry['transaction_type'] ?? '');
            $transactionId = trim((string)($entry['transaction_id'] ?? ''));
            $allocatedAmount = is_numeric($entry['amount'] ?? null)
                ? max(0, (float)$entry['amount'])
                : 0;
            $originalAmount = is_numeric($entry['original_transaction_amount'] ?? null)
                ? (float)$entry['original_transaction_amount']
                : 0;
            $reviewEntry = [
                'transaction_type' => $transactionType,
                'transaction_id' => $transactionId,
                'original_transaction_amount' => $originalAmount > 0 ? $originalAmount : null,
                'allocated_amount' => $allocatedAmount,
                'payment_mode' => (string)($entry['payment_mode'] ?? ''),
                'payment_date' => (string)($entry['payment_date'] ?? '')
            ];
            if ($transactionType === 'shared_new' && $originalAmount > 0) {
                $reviewEntry['already_allocated'] = 0;
                $reviewEntry['available_balance_now'] = $originalAmount;
                $reviewEntry['remaining_balance_after'] = max(0, $originalAmount - $allocatedAmount);
            } elseif ($transactionType === 'shared_existing' && preg_match('/^[0-9]{6}$/', $transactionId)) {
                $sharedTransaction = renewalSharedTransactionDetails($conn, $transactionId);
                if ($sharedTransaction) {
                    $originalCents = renewalPaymentAmountToCents(
                        $sharedTransaction['original_amount'],
                        'Original transaction amount'
                    );
                    $allocatedCents = renewalSharedTransactionBalance($conn, $sharedTransaction['id']);
                    $availableAmount = max(0, $originalCents - $allocatedCents) / 100;
                    $reviewEntry['original_transaction_amount'] = $sharedTransaction['original_amount'];
                    $reviewEntry['already_allocated'] = $allocatedCents / 100;
                    $reviewEntry['available_balance_now'] = $availableAmount;
                    $reviewEntry['remaining_balance_after'] = max(0, $availableAmount - $allocatedAmount);
                }
            }
            $reviewPaymentEntries[] = $reviewEntry;
        }
        $requestPayload['review_payment_entries'] = $reviewPaymentEntries;
        unset($row['payload']);
        $row['payload'] = $requestPayload;
        $row['can_approve'] = $canApprove && $row['status'] === 'Pending Verification';
        $row['can_reject'] = $canReject && $row['status'] === 'Pending Verification';
        $row['can_decide'] = $row['can_approve'] || $row['can_reject'];
        $requests[] = $row;
    }
    $stmt->close();
    $conn->close();
    sendResponse(true, 'Renewal verification requests loaded successfully.', [
        'requests' => $requests,
        'counts' => [
            'Pending Verification' => $status === 'Pending Verification' ? $total : null
        ],
        'pagination' => [
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'total_pages' => max(1, (int)ceil($total / $pageSize))
        ],
        'can_decide' => $canApprove || $canReject,
        'can_approve' => $canApprove,
        'can_reject' => $canReject
    ]);
} catch (Throwable $error) {
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 500);
}
?>
