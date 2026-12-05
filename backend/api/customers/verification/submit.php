<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../middleware/auth.php';
require_once '../../../utils/customer_payment_verification.php';
require_once '../../../utils/payment_modes.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requireAnyPermission(['customers.add', 'customers.edit']);
$userId = (int) ($currentUser['user_id'] ?? 0);
$data = json_decode(file_get_contents('php://input'), true);
$submissionId = (int) ($data['submission_id'] ?? 0);
$submissionData = $data['submission_data'] ?? null;
if ($submissionId <= 0 || !is_array($submissionData)) {
    sendResponse(false, 'Submission ID and customer payment details are required.', [], [], 400);
}

$paymentCount = 0;
$firstPayment = null;
$payments = [];
if (is_array($submissionData['vehicles'] ?? null)) {
    foreach ($submissionData['vehicles'] as &$vehicle) {
        if (!empty($vehicle['changed']['paymentPart2']) && is_array($vehicle['payment_part2'] ?? null)) {
            $payments[] = &$vehicle['payment_part2'];
        }
    }
    unset($vehicle);
}
if (!$payments && is_array($submissionData['payment_part2'] ?? null)) {
    $payments[] = &$submissionData['payment_part2'];
}
foreach ($payments as &$payment) {
    $saleAmount = (float) ($payment['total_sale_amount'] ?? 0);
    $totalAmount = (float) ($payment['total_amount'] ?? 0);
    $amountPaid = (float) ($payment['amount_paid'] ?? 0);
    if ($saleAmount <= 0 || $totalAmount <= 0 || abs($totalAmount - $saleAmount) > 0.005) {
        sendResponse(false, 'Total charges must equal Total Sale Amount before verification.', [], [], 400);
    }
    if ($amountPaid < 0 || $amountPaid > $totalAmount) {
        sendResponse(false, 'Amount Paid must be between zero and Total Amount.', [], [], 400);
    }
    $entries = $payment['transaction_entries'] ?? null;
    if (is_array($entries) && $entries) {
        $entryTotal = 0.0;
        $entryIds = [];
        $allowedModes = getPaymentModes();
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                sendResponse(false, 'Each vehicle transaction entry must be an object.', [], [], 400);
            }
            $amount = $entry['amount'] ?? null;
            $mode = trim((string) ($entry['payment_mode'] ?? ''));
            $transactionId = trim((string) ($entry['transaction_id'] ?? ''));
            $transactionType = strtolower(trim((string) ($entry['transaction_type'] ?? '')));
            $paymentDate = trim((string) ($entry['payment_date'] ?? ''));
            if (!is_numeric($amount) || (float) $amount <= 0) {
                sendResponse(false, 'Each vehicle transaction entry must have a positive amount.', [], [], 400);
            }
            if (!in_array($mode, $allowedModes, true)) {
                sendResponse(false, 'Select a valid payment mode for each vehicle transaction entry.', [], [], 400);
            }
            if ($mode !== 'Cash' && !preg_match('/^[0-9]{6}$/', $transactionId)) {
                sendResponse(false, 'Each non-cash transaction entry requires a 6-digit transaction ID.', [], [], 400);
            }
            if ($transactionId !== '' && !preg_match('/^[0-9]{6}$/', $transactionId)) {
                sendResponse(false, 'Transaction ID must contain exactly 6 digits.', [], [], 400);
            }
            if (!in_array($transactionType, ['new', 'existing', 'legacy', 'none'], true)
                || ($transactionId !== '' && $transactionType === 'none')
                || ($transactionId === '' && in_array($transactionType, ['new', 'existing', 'legacy'], true))) {
                sendResponse(false, 'Each vehicle transaction entry needs a valid transaction type.', [], [], 400);
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $paymentDate);
            if (!$date || $date->format('Y-m-d') !== $paymentDate || $paymentDate > date('Y-m-d')) {
                sendResponse(false, 'Each vehicle transaction entry needs a valid payment date.', [], [], 400);
            }
            if ($transactionId !== '') {
                if (isset($entryIds[$transactionId])) {
                    sendResponse(false, 'Each transaction ID can appear only once in the vehicle payment entries.', [], [], 400);
                }
                $entryIds[$transactionId] = true;
            }
            $entryTotal += round((float) $amount, 2);
        }
        if ($entryTotal > $totalAmount) {
            sendResponse(false, 'The total transaction entries cannot exceed Total Amount.', [], [], 400);
        }
        if (abs($entryTotal - $amountPaid) > 0.005) {
            sendResponse(false, 'Amount Paid must equal the sum of the vehicle transaction entries.', [], [], 400);
        }
    }
    $computedStatus = $amountPaid >= $totalAmount
        ? 'Paid'
        : ($amountPaid > 0
            ? 'Partially Paid'
            : (($payment['payment_status'] ?? '') === 'Pending' ? 'Pending' : 'Not Paid'));
    $payment['amount_pending'] = round(max(0, $totalAmount - $amountPaid), 2);
    $payment['payment_status'] = $computedStatus;
    $paymentCount++;
    $firstPayment = $firstPayment ?? $payment;
}
unset($payment);
if ($firstPayment !== null) {
    $submissionData['payment_part2'] = $firstPayment;
}
if ($paymentCount === 0 && ($submissionData['source'] ?? '') !== 'customer_details_edit') {
    $paymentPart1 = $submissionData['payment_part1'] ?? null;
    if (!is_array($paymentPart1) || !$paymentPart1) {
        $paymentPart1 = $submissionData['step4'] ?? null;
    }
    if ((!is_array($paymentPart1) || !$paymentPart1) && is_array($submissionData['vehicles'] ?? null)) {
        foreach ($submissionData['vehicles'] as $vehicle) {
            if (is_array($vehicle['payment_part1'] ?? null) && $vehicle['payment_part1']) {
                $paymentPart1 = $vehicle['payment_part1'];
                break;
            }
        }
    }
    if (is_array($paymentPart1)
        && (float) ($paymentPart1['total_sale_amount'] ?? $paymentPart1['totalSaleAmount'] ?? 0) > 0) {
        $paymentCount = 1;
        $submissionData['payment_status'] = 'Pending';
    }
}
if ($paymentCount === 0 && ($submissionData['source'] ?? '') === 'customer_details_edit') {
    $hasCustomerChanges = !empty($submissionData['customer_changed']);
    foreach (($submissionData['vehicles'] ?? []) as $vehicle) {
        $changed = is_array($vehicle['changed'] ?? null) ? $vehicle['changed'] : [];
        foreach (['vehicle', 'installation', 'paymentPart1', 'paymentPart2'] as $section) {
            if (!empty($changed[$section])) {
                $hasCustomerChanges = true;
                break 2;
            }
        }
    }
    if (!$hasCustomerChanges) {
        sendResponse(false, 'No customer changes were provided for verification.', [], [], 400);
    }
}
if ($paymentCount === 0 && ($submissionData['source'] ?? '') !== 'customer_details_edit') {
    sendResponse(false, 'Payment details are required before submitting for verification.', [], [], 400);
}
$submissionJson = json_encode($submissionData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($submissionJson === false || strlen($submissionJson) > 2000000) {
    sendResponse(false, 'Verification submission is too large or could not be encoded.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

try {
    $conn->begin_transaction();
    $stmt = $conn->prepare(
        'SELECT submitter_user_id, status
         FROM customer_payment_verification_submissions
         WHERE id = ? FOR UPDATE'
    );
    $stmt->bind_param('i', $submissionId);
    $stmt->execute();
    $draft = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$draft || (int) $draft['submitter_user_id'] !== $userId) {
        throw new RuntimeException('Customer draft was not found for this user.');
    }
    if ($draft['status'] === 'Pending Verification') {
        $conn->commit();
        $conn->close();
        sendResponse(true, 'Customer details are already pending Admin verification.', ['submission_id' => $submissionId, 'status' => 'Pending Verification']);
    }
    if (!in_array($draft['status'], ['Draft', 'Rejected'], true)) {
        throw new RuntimeException('This customer submission cannot be submitted again.');
    }
    $stmt = $conn->prepare(
        "UPDATE customer_payment_verification_submissions
         SET submission_data = ?,
             status = 'Pending Verification',
             submitted_at = CURRENT_TIMESTAMP,
             rejection_reason = NULL,
             reviewer_user_id = NULL,
             decided_at = NULL,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?"
    );
    $stmt->bind_param('si', $submissionJson, $submissionId);
    if (!$stmt->execute()) {
        throw new RuntimeException('Failed to submit payment for verification.');
    }
    $stmt->close();
    insertCustomerPaymentVerificationHistory($conn, $submissionId, $draft['status'], 'Pending Verification', null, $userId);
    $conn->commit();
    $conn->close();
    sendResponse(true, 'Customer submitted successfully for Admin verification.', ['submission_id' => $submissionId, 'status' => 'Pending Verification']);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
