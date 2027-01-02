<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../utils/customer_payment_verification.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}
$reviewer = requireCustomerPaymentVerificationReviewer();
requirePermission('customer_payment_verification.approve');
$data = json_decode(file_get_contents('php://input'), true);
$submissionId = (int) ($data['submission_id'] ?? 0);
$customerId = max(0, (int) ($data['customer_id'] ?? 0));
$vehicleId = max(0, (int) ($data['vehicle_id'] ?? 0));
$paymentId = max(0, (int) ($data['payment_id'] ?? 0));
$vehicleIndex = array_key_exists('vehicle_index', $data)
    ? filter_var($data['vehicle_index'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
    : null;
if ($submissionId <= 0) {
    sendResponse(false, 'A valid submission ID is required.', [], [], 400);
}
$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
$reviewerId = (int) ($reviewer['user_id'] ?? 0);
$conn->begin_transaction();
try {
    $select = $conn->prepare(
        "SELECT submission_data
         FROM customer_payment_verification_submissions
         WHERE id = ? AND status = 'Applying' AND reviewer_user_id = ?
         LIMIT 1 FOR UPDATE"
    );
    if (!$select) {
        throw new RuntimeException('Unable to prepare approval progress lookup.');
    }
    $select->bind_param('ii', $submissionId, $reviewerId);
    if (!$select->execute()) {
        $select->close();
        throw new RuntimeException('Unable to load approval progress.');
    }
    $row = $select->get_result()->fetch_assoc();
    $select->close();
    if (!$row) {
        throw new RuntimeException('This submission is not being applied by the current reviewer.');
    }

    $submissionData = decodeCustomerPaymentSubmission((string)$row['submission_data']);
    $submissionJson = null;
    if ($vehicleIndex !== null && $vehicleIndex !== false) {
        if (isset($submissionData['vehicles']) && is_array($submissionData['vehicles'])) {
            if (!isset($submissionData['vehicles'][$vehicleIndex]) ||
                !is_array($submissionData['vehicles'][$vehicleIndex])) {
                throw new RuntimeException('The vehicle index is not present in this verification submission.');
            }
            if ($vehicleId > 0) {
                $submissionData['vehicles'][$vehicleIndex]['vehicle_record_id'] = $vehicleId;
            }
            if ($paymentId > 0) {
                $submissionData['vehicles'][$vehicleIndex]['payment_id'] = $paymentId;
            }
        } elseif ($vehicleIndex === 0 && isset($submissionData['vehicle']) &&
            is_array($submissionData['vehicle'])) {
            if ($vehicleId > 0) {
                $submissionData['vehicle']['vehicle_record_id'] = $vehicleId;
            }
            if ($paymentId > 0) {
                $submissionData['vehicle']['payment_id'] = $paymentId;
            }
        } else {
            throw new RuntimeException('The vehicle index is not present in this verification submission.');
        }
        $submissionJson = json_encode($submissionData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($submissionJson === false) {
            throw new RuntimeException('Unable to encode vehicle approval progress.');
        }
    } elseif (array_key_exists('vehicle_index', $data)) {
        throw new RuntimeException('The vehicle index must be a non-negative integer.');
    }

    $stmt = $conn->prepare(
        'UPDATE customer_payment_verification_submissions
         SET linked_customer_id = IF(? > 0, ?, linked_customer_id),
             linked_vehicle_id = IF(? > 0, ?, linked_vehicle_id),
             linked_payment_id = IF(? > 0, ?, linked_payment_id),
             submission_data = COALESCE(?, submission_data),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND status = \'Applying\' AND reviewer_user_id = ?'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare approval progress update.');
    }
    $stmt->bind_param(
        'iiiiiisii',
        $customerId,
        $customerId,
        $vehicleId,
        $vehicleId,
        $paymentId,
        $paymentId,
        $submissionJson,
        $submissionId,
        $reviewerId
    );
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to save approval progress.');
    }
    $stmt->close();
    $conn->commit();
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 500);
}
$conn->close();
sendResponse(true, 'Approval progress saved.');
