<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../middleware/auth.php';
require_once '../../../utils/customer_payment_verification.php';
require_once '../../renewals/common.php';

function collectCustomerVerificationValues(array $source, array $allowedKeys): array
{
    $values = [];
    foreach ($source as $key => $value) {
        if (is_array($value)) {
            $values = array_merge($values, collectCustomerVerificationValues($value, $allowedKeys));
            continue;
        }
        if (is_string($key) && isset($allowedKeys[strtolower($key)])
            && is_scalar($value) && trim((string) $value) !== '') {
            $values[] = trim((string) $value);
        }
    }
    return array_values(array_unique($values));
}

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
$currentUser = authenticate();
requireAnyPermission([
    'customers.add',
    'customers.edit',
    'courier.add',
    'customer_verification.delete_draft',
    'customer_renewals.view',
    'customer_renewals.edit',
    'customer_renewals.renew'
]);
$userId = (int) ($currentUser['user_id'] ?? 0);
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = min(100, max(1, (int) ($_GET['page_size'] ?? 10)));
$offset = ($page - 1) * $pageSize;
$search = trim((string) ($_GET['search'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$requestTypeFilter = trim((string) ($_GET['request_type'] ?? ''));

$normalize = static function (string $value): string {
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
};
$searchTerms = preg_split('/\s+/u', $normalize($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
$customerKeys = array_fill_keys([
    'username', 'customer_name', 'customer_username', 'customername', 'name'
], true);

$stmt = $conn->prepare(
    'SELECT id, status, submission_data, rejection_reason, submitted_at, decided_at
     FROM customer_payment_verification_submissions
     WHERE submitter_user_id = ?
       AND status <> \'Committed\'
     ORDER BY COALESCE(submitted_at, created_at) DESC, id DESC
    '
);
if (!$stmt) {
    $conn->close();
    sendResponse(false, 'Unable to prepare your submissions query.', [], [], 500);
}
$stmt->bind_param('i', $userId);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->close();
    sendResponse(false, 'Unable to fetch your submissions.', [], [], 500);
}
$result = $stmt->get_result();
$allSubmissions = [];
$total = 0;
$statusCounts = [
    'Draft' => 0,
    'Pending Verification' => 0,
    'Approved' => 0,
    'Rejected' => 0
];
while ($row = $result->fetch_assoc()) {
    try {
        $submission = decodeCustomerPaymentSubmission((string) $row['submission_data']);
    } catch (Throwable $error) {
        $stmt->close();
        $conn->close();
        sendResponse(false, 'A saved customer draft could not be read.', [], [], 500);
    }
    $customerSources = array_filter([
        $submission['customer'] ?? null,
        $submission['step1'] ?? null
    ], 'is_array');
    $customerValues = [];
    foreach ($customerSources as $customerSource) {
        $customerValues = array_merge($customerValues, collectCustomerVerificationValues($customerSource, $customerKeys));
    }
    $customerValues = array_values(array_unique($customerValues));
    $customerName = (string) ($customerValues[0] ?? '—');
    $payment = $submission['payment_part2'] ?? [];
    $vehicleSources = [];
    foreach (['vehicle', 'step2', 'vehicles'] as $vehicleKey) {
        if (is_array($submission[$vehicleKey] ?? null)) {
            $vehicleSources[] = $submission[$vehicleKey];
        }
    }
    $vehicleValues = [
        'vehicle_numbers' => [],
        'imei_numbers' => [],
        'sim_numbers' => []
    ];
    foreach ($vehicleSources as $vehicleSource) {
        $vehicleValues['vehicle_numbers'] = array_merge($vehicleValues['vehicle_numbers'], collectCustomerVerificationValues($vehicleSource, array_fill_keys([
            'vehicle_no', 'vehicle_number', 'registration_number'
        ], true)));
        $vehicleValues['imei_numbers'] = array_merge($vehicleValues['imei_numbers'], collectCustomerVerificationValues($vehicleSource, array_fill_keys([
            'imei_no', 'imei'
        ], true)));
        $vehicleValues['sim_numbers'] = array_merge($vehicleValues['sim_numbers'], collectCustomerVerificationValues($vehicleSource, array_fill_keys([
            'sim_no_1', 'sim_no_2', 'sim_no', 'sim_number', 'sim1', 'sim2'
        ], true)));
    }
    foreach ($vehicleValues as &$values) {
        $values = array_values(array_unique($values));
    }
    unset($values);
    $source = (string) ($submission['source'] ?? '');
    $requestType = $source === 'courier'
        ? 'courier'
        : ($source === 'customer_vehicle_replacement' ? 'vehicle_replacement' : 'customer_payment');
    if ($source === 'customer_vehicle_replacement') {
        $replacementDisplay = is_array($submission['replacement_display'] ?? null)
            ? $submission['replacement_display']
            : [];
        $vehicleValues['vehicle_numbers'] = array_values(array_filter([
            $replacementDisplay['Vehicle Number'] ?? null
        ], static function ($value): bool {
            return is_scalar($value) && trim((string) $value) !== '';
        }));
        $vehicleValues['imei_numbers'] = array_values(array_filter([
            $replacementDisplay['Existing IMEI Number'] ?? null,
            $replacementDisplay['New IMEI Number'] ?? null
        ], static function ($value): bool {
            return is_scalar($value) && trim((string) $value) !== '';
        }));
        $vehicleValues['sim_numbers'] = array_values(array_filter([
            $replacementDisplay['Existing SIM Number 1'] ?? null,
            $replacementDisplay['New SIM Number 1'] ?? null,
            $replacementDisplay['Existing SIM Number 2 (retained)'] ?? null
        ], static function ($value): bool {
            return is_scalar($value) && trim((string) $value) !== '';
        }));
    }
    if ($requestTypeFilter !== '' && $requestType !== $requestTypeFilter) {
        continue;
    }
    $searchableValues = array_merge(
        $customerValues,
        $vehicleValues['vehicle_numbers'],
        $vehicleValues['imei_numbers'],
        $vehicleValues['sim_numbers']
    );
    $matchesSearch = true;
    foreach ($searchTerms as $searchTerm) {
        $termMatched = false;
        foreach ($searchableValues as $value) {
            $position = function_exists('mb_stripos')
                ? mb_stripos($normalize($value), $searchTerm, 0, 'UTF-8')
                : stripos($value, $searchTerm);
            if ($position !== false) {
                $termMatched = true;
                break;
            }
        }
        if (!$termMatched) {
            $matchesSearch = false;
            break;
        }
    }
    if (!$matchesSearch) {
        continue;
    }
    if ($row['status'] === 'Applying' || $row['status'] === 'Pending Verification') {
        $statusCounts['Pending Verification']++;
    } elseif (isset($statusCounts[$row['status']])) {
        $statusCounts[$row['status']]++;
    }
    $matchesStatus = $statusFilter === ''
        || ($statusFilter === 'Pending Verification'
            ? in_array($row['status'], ['Pending Verification', 'Applying'], true)
            : $row['status'] === $statusFilter);
    if (!$matchesStatus) {
        continue;
    }
    $allSubmissions[] = [
        'id' => (int) $row['id'],
        'row_key' => 'customer-' . (int) $row['id'],
        'submission_type' => $requestType === 'courier'
            ? 'Courier Request'
            : ($requestType === 'vehicle_replacement' ? 'Vehicle Replacement' : 'Customer Payment'),
        'status' => $row['status'],
        'customer_name' => $customerName,
        'primary_mobile_no' => (string) (($customerSources[0]['primary_mobile_no'] ?? $customerSources[1]['primary_mobile_no'] ?? '') ?: ''),
        'location' => (string) (($customerSources[0]['location'] ?? $customerSources[1]['location'] ?? '') ?: ''),
        'vehicle_numbers' => $vehicleValues['vehicle_numbers'],
        'imei_numbers' => $vehicleValues['imei_numbers'],
        'sim_numbers' => $vehicleValues['sim_numbers'],
        'payment_status' => (string) ($payment['payment_status'] ?? ''),
        'rejection_reason' => $row['rejection_reason'],
        'submitted_at' => $row['submitted_at'],
        'decided_at' => $row['decided_at']
    ];
    $total++;
}
$stmt->close();

ensureRenewalTables($conn);
$renewalStmt = $conn->prepare(
    'SELECT r.id, r.renewal_id, r.request_type, r.action_type, r.payload, r.status,
            r.rejection_reason, r.submitted_at, r.decided_at,
            c.username AS customer_name, c.primary_mobile_no, c.location,
            cv.vehicle_no
     FROM renewal_action_verification_requests r
     LEFT JOIN customer_renewals cr ON cr.id = r.renewal_id
     LEFT JOIN customers c ON c.id = cr.customer_id
     LEFT JOIN customer_vehicle_details cv ON cv.id = cr.vehicle_id
     WHERE r.submitter_user_id = ?
     ORDER BY r.submitted_at DESC, r.id DESC'
);
if (!$renewalStmt) {
    $conn->close();
    sendResponse(false, 'Unable to prepare your renewal verification requests query.', [], [], 500);
}
$renewalStmt->bind_param('i', $userId);
if (!$renewalStmt->execute()) {
    $renewalStmt->close();
    $conn->close();
    sendResponse(false, 'Unable to fetch your renewal verification requests.', [], [], 500);
}
$renewalResult = $renewalStmt->get_result();
while ($row = $renewalResult->fetch_assoc()) {
    if ($requestTypeFilter !== '' && $requestTypeFilter !== 'renewal_action') {
        continue;
    }
    $renewalPayload = json_decode((string) $row['payload'], true);
    if (!is_array($renewalPayload)) {
        $renewalStmt->close();
        $conn->close();
        sendResponse(false, 'A saved renewal verification request could not be read.', [], [], 500);
    }
    $renewalId = (int) $row['renewal_id'];
    $customerName = trim((string) ($row['customer_name'] ?? ''));
    if ($customerName === '') {
        $customerName = 'Renewal #' . $renewalId;
    }
    $vehicleNumber = trim((string) ($row['vehicle_no'] ?? ''));
    $searchable = $normalize(implode(' ', array_filter([
        $customerName,
        (string) ($row['primary_mobile_no'] ?? ''),
        $vehicleNumber,
        (string) ($row['action_type'] ?? ''),
        (string) json_encode($renewalPayload)
    ])));
    $matchesSearch = true;
    foreach ($searchTerms as $searchTerm) {
        $position = function_exists('mb_stripos')
            ? mb_stripos($searchable, $searchTerm, 0, 'UTF-8')
            : stripos($searchable, $searchTerm);
        if ($position === false) {
            $matchesSearch = false;
            break;
        }
    }
    if (!$matchesSearch) {
        continue;
    }
    if ($row['status'] === 'Pending Verification') {
        $statusCounts['Pending Verification']++;
    } elseif (isset($statusCounts[$row['status']])) {
        $statusCounts[$row['status']]++;
    }
    if ($statusFilter !== '' && $row['status'] !== $statusFilter) {
        continue;
    }

    $allSubmissions[] = [
        'id' => (int) $row['id'],
        'row_key' => 'renewal-' . (int) $row['id'],
        'is_renewal_verification' => true,
        'renewal_request_id' => (int) $row['id'],
        'renewal_id' => $renewalId,
        'renewal_request_type' => (string) $row['request_type'],
        'renewal_action_type' => (string) $row['action_type'],
        'renewal_payload' => $renewalPayload,
        'submission_type' => 'Renewal Action',
        'status' => (string) $row['status'],
        'customer_name' => $customerName,
        'primary_mobile_no' => (string) ($row['primary_mobile_no'] ?? ''),
        'location' => (string) ($row['location'] ?? ''),
        'vehicle_numbers' => $vehicleNumber !== '' ? [$vehicleNumber] : [],
        'imei_numbers' => [],
        'sim_numbers' => [],
        'payment_status' => (string) ($renewalPayload['payment_status'] ?? ''),
        'rejection_reason' => $row['rejection_reason'],
        'submitted_at' => $row['submitted_at'],
        'decided_at' => $row['decided_at'],
        'submission_data' => [
            'customer' => [
                'username' => $customerName,
                'primary_mobile_no' => (string) ($row['primary_mobile_no'] ?? ''),
                'location' => (string) ($row['location'] ?? '')
            ],
            'vehicle' => ['vehicle_no' => $vehicleNumber],
            'renewal_action' => $renewalPayload
        ]
    ];
    $total++;
}
$renewalStmt->close();
$conn->close();

usort($allSubmissions, static function (array $left, array $right): int {
    $leftTime = strtotime((string) ($left['submitted_at'] ?? '')) ?: 0;
    $rightTime = strtotime((string) ($right['submitted_at'] ?? '')) ?: 0;
    if ($leftTime !== $rightTime) {
        return $rightTime <=> $leftTime;
    }
    return strcmp((string) ($right['row_key'] ?? ''), (string) ($left['row_key'] ?? ''));
});
$submissions = array_slice($allSubmissions, $offset, $pageSize);
sendResponse(true, 'Your customer submissions were fetched.', [
    'submissions' => $submissions,
    'status_counts' => $statusCounts,
    'pagination' => [
        'total' => $total,
        'page' => $page,
        'page_size' => $pageSize,
        'total_pages' => max(1, (int) ceil($total / $pageSize))
    ]
]);
