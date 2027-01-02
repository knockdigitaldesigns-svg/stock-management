<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../utils/audit.php';
require_once '../../../middleware/auth.php';
require_once '../../../utils/payment_modes.php';
require_once '../../../utils/transaction_ids.php';
require_once '../../../utils/customer_payment_verification.php';
require_once '../../../utils/customer_shared_payment_allocations.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(
        false,
        'Method not allowed',
        [],
        [],
        405
    );
}

$currentUser = authenticate();
requireAnyPermission(['customers.add', 'customers.edit']);

$data = json_decode(
    file_get_contents('php://input')
);

if (!$data) {
    sendResponse(
        false,
        'Invalid request data.',
        [],
        [],
        400
    );
}

$customerId = isset($data->customer_id)
    ? (int) $data->customer_id
    : 0;
$vehicleId = isset($data->vehicle_id) ? (int) $data->vehicle_id : 0;
$requestedPaymentId = max(0, (int) ($data->payment_id ?? 0));
$verificationSubmissionId = max(0, (int) ($data->verification_submission_id ?? 0));
$transactionType = strtolower(trim((string) ($data->transaction_type ?? '')));
$originalTransactionAmount = $data->original_transaction_amount ?? null;
$allocationAmount = $data->allocation_amount ?? null;
$isCourierVerification = false;

$paymentStep = isset($data->payment_step)
    ? (int) $data->payment_step
    : 1;

$totalSaleAmount = isset($data->total_sale_amount)
    ? (float) $data->total_sale_amount
    : 0;

$transactionId = (string) ($data->transaction_id ?? '');

$paymentMode = trim(
    (string) ($data->payment_mode ?? '')
);

$deviceCharge = isset($data->device_charge)
    ? (float) $data->device_charge
    : 0;

$softwareCharge = isset($data->software_charge)
    ? (float) $data->software_charge
    : 0;

$technicianCharge = isset($data->technician_charge)
    ? (float) $data->technician_charge
    : 0;

$simCharge = isset($data->sim_charge)
    ? (float) $data->sim_charge
    : 0;

$courierCharge = isset($data->courier_charge)
    ? (float) $data->courier_charge
    : 0;

$totalAmount = isset($data->total_amount)
    ? (float) $data->total_amount
    : 0;

$amountPaid = isset($data->amount_paid)
    ? (float) $data->amount_paid
    : 0;
$transactionEntriesInput = $data->transaction_entries ?? null;
$transactionEntries = null;
if (is_array($transactionEntriesInput)) {
    $transactionEntries = array_map(
        static function ($entry): array {
            if (is_object($entry)) {
                return get_object_vars($entry);
            }
            return is_array($entry) ? $entry : [];
        },
        $transactionEntriesInput
    );
} elseif ($transactionEntriesInput !== null) {
    sendResponse(false, 'Transaction entries must be provided as a list.', [], [], 400);
}

$amountPending = isset($data->amount_pending)
    ? (float) $data->amount_pending
    : 0;

$paymentStatus = trim(
    (string) ($data->payment_status ?? '')
);

$cashToTechnician = !empty($data->cash_to_technician);
$cashToDealer = !empty($data->cash_to_dealer);
$cashToEt = !empty($data->cash_to_et);


/*
|--------------------------------------------------------------------------
| Basic validation
|--------------------------------------------------------------------------
*/

if ($customerId <= 0) {
    sendResponse(
        false,
        'Customer ID is required.',
        [],
        [],
        400
    );
}

if ($paymentStep !== 1 && $paymentStep !== 2) {
    sendResponse(
        false,
        'Invalid payment step.',
        [],
        [],
        400
    );
}

if ($totalSaleAmount <= 0) {
    sendResponse(
        false,
        'Total Sale Amount is required.',
        [],
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| Transaction ID validation
|--------------------------------------------------------------------------
*/

if (
    $transactionId !== '' &&
    !preg_match('/^[0-9]{6}$/', $transactionId)
) {
    sendResponse(
        false,
        'Transaction ID must contain exactly 6 digits.',
        [],
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| Payment mode validation
|--------------------------------------------------------------------------
*/

$allowedPaymentModes = getPaymentModes();

if (
    $paymentMode !== '' &&
    !in_array(
        $paymentMode,
        $allowedPaymentModes,
        true
    )
) {
    sendResponse(
        false,
        'Invalid payment mode.',
        [],
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| Payment Part 1 rules
|--------------------------------------------------------------------------
|
| No mode:
|   Transaction ID must also be empty.
|
| Cash:
|   Transaction ID is optional.
|
| UPI/Card/Bank Transfer:
|   Transaction ID is mandatory.
|
|--------------------------------------------------------------------------
*/

if (
    $transactionId !== '' &&
    $paymentMode === ''
) {
    sendResponse(
        false,
        'Payment Mode is required when Transaction ID is entered.',
        [],
        [],
        400
    );
}

if (
    $paymentMode !== '' &&
    $paymentMode !== 'Cash' &&
    $transactionId === ''
) {
    sendResponse(
        false,
        'Transaction ID is required for UPI, Card and Bank Transfer.',
        [],
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| Charge validation
|--------------------------------------------------------------------------
*/

if (
    $deviceCharge < 0 ||
    $softwareCharge < 0 ||
    $technicianCharge < 0 ||
    $simCharge < 0 ||
    $courierCharge < 0
) {
    sendResponse(
        false,
        'Charges cannot be negative.',
        [],
        [],
        400
    );
}

if ($amountPaid < 0) {
    sendResponse(
        false,
        'Amount Paid cannot be negative.',
        [],
        [],
        400
    );
}

if ($paymentStep === 2) {
    if ((int) $cashToTechnician + (int) $cashToDealer + (int) $cashToEt > 1) {
        sendResponse(false, 'Select only one Cash Collection Recipient.', [], [], 400);
    }

    $chargeValues = [
        'Device Charge' => $deviceCharge,
        'Software Charge' => $softwareCharge,
        'Technician Charge' => $technicianCharge,
        'SIM Charge' => $simCharge,
        'Courier Charge' => $courierCharge
    ];
    foreach ($chargeValues as $chargeName => $chargeValue) {
        if ($chargeValue > $totalSaleAmount) {
            sendResponse(false, $chargeName . ' cannot exceed Total Sale Amount.', [], [], 400);
        }
    }

    if (is_array($transactionEntries) && count($transactionEntries) > 0) {
        $normalizedEntries = [];
        $seenTransactionIds = [];
        foreach ($transactionEntries as $index => $entry) {
            $transactionEntryId = trim((string) ($entry['transaction_id'] ?? ''));
            $entryMode = trim((string) ($entry['payment_mode'] ?? ''));
            $entryType = strtolower(trim((string) ($entry['transaction_type'] ?? '')));
            $rawEntryAmount = $entry['amount'] ?? '';
            $hasAnyValue = $transactionEntryId !== ''
                || $entryMode !== ''
                || ($rawEntryAmount !== '' && $rawEntryAmount !== null);
            if (!$hasAnyValue) {
                continue;
            }
            if (!is_numeric($rawEntryAmount)) {
                sendResponse(false, 'Each transaction entry must have a valid amount.', [], [], 400);
            }
            $entryAmountCents = customerSharedPaymentAmountToCents(
                $rawEntryAmount,
                'Transaction entry amount'
            );
            $entryDate = trim((string) ($entry['payment_date'] ?? ''));
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $entryDate);
            if (!$date || $date->format('Y-m-d') !== $entryDate || $entryDate > date('Y-m-d')) {
                sendResponse(false, 'Each transaction entry must have a valid payment date not in the future.', [], [], 400);
            }
            if (!in_array($entryMode, $allowedPaymentModes, true)) {
                sendResponse(false, 'Select a valid payment mode for each transaction entry.', [], [], 400);
            }
            if (!in_array($entryType, ['new', 'existing', 'legacy', 'none'], true)) {
                sendResponse(false, 'Each transaction entry must have a valid transaction type.', [], [], 400);
            }
            if ($transactionEntryId !== '' && !preg_match('/^[0-9]{6}$/', $transactionEntryId)) {
                sendResponse(false, 'Transaction ID must contain exactly 6 digits.', [], [], 400);
            }
            if ($entryMode !== 'Cash' && $transactionEntryId === '') {
                sendResponse(false, 'Transaction ID is required for UPI, Card and Bank Transfer entries.', [], [], 400);
            }
            if ($entryType === 'none' && $transactionEntryId !== '') {
                sendResponse(false, 'A transaction ID requires New, Existing or legacy transaction type.', [], [], 400);
            }
            if (in_array($entryType, ['new', 'existing', 'legacy'], true) && $transactionEntryId === '') {
                sendResponse(false, 'Transaction ID is required for this transaction entry.', [], [], 400);
            }
            if ($transactionEntryId !== '') {
                if (isset($seenTransactionIds[$transactionEntryId])) {
                    sendResponse(false, 'Each transaction ID can appear only once in the vehicle payment entries.', [], [], 400);
                }
                $seenTransactionIds[$transactionEntryId] = true;
            }
            $requestKey = trim((string) ($entry['request_key'] ?? ''));
            if ($requestKey !== '' && strlen($requestKey) > 64) {
                sendResponse(false, 'Transaction entry request key is too long.', [], [], 400);
            }
            $normalizedEntries[] = [
                'transaction_type' => $entryType,
                'transaction_id' => $transactionEntryId,
                'amount' => $entryAmountCents / 100,
                'payment_mode' => $entryMode,
                'payment_date' => $entryDate,
                'request_key' => $requestKey,
                'notes' => trim((string) ($entry['notes'] ?? ''))
            ];
        }
        if (!$normalizedEntries && $amountPaid > 0) {
            sendResponse(false, 'Add at least one transaction entry for the Amount Paid.', [], [], 400);
        }
        $amountPaid = sumCustomerPaymentEntryAmounts($normalizedEntries) / 100;
        $transactionEntries = $normalizedEntries;
    }
    if ($amountPaid > $totalAmount) {
        sendResponse(false, 'Amount Paid cannot exceed Total Amount.', [], [], 400);
    }
}


/*
|--------------------------------------------------------------------------
| Part 1
|--------------------------------------------------------------------------
|
| Part 1 only creates/updates the payment header.
|
| Example:
|
| Sale Amount = 4000
| Mode        = empty
|
| payment_status = Pending
|
| Cash:
| Sale Amount = 4000
| Mode        = Cash
| Transaction = empty
|
| Still Pending until Part 2 is completed.
|
|--------------------------------------------------------------------------
*/

if ($paymentStep === 1) {

    /*
     * Part 1 intentionally keeps charge
     * breakdown at zero.
     */
    $deviceCharge = 0;
    $softwareCharge = 0;
    $technicianCharge = 0;
    $simCharge = 0;
    $courierCharge = 0;

    $totalAmount = 0;
    $amountPaid = 0;
    $amountPending = 0;

    $paymentStatus = 'Pending';
}


/*
|--------------------------------------------------------------------------
| Part 2
|--------------------------------------------------------------------------
*/

if ($paymentStep === 2) {

    if (
        abs(
            $totalAmount -
            $totalSaleAmount
        ) > 0.005
    ) {

        $formattedSaleAmount = rtrim(
            rtrim(
                number_format(
                    $totalSaleAmount,
                    2,
                    '.',
                    ''
                ),
                '0'
            ),
            '.'
        );

        sendResponse(
            false,
            'Total Amount must equal Total Sale Amount (₹' .
                $formattedSaleAmount .
                ').',
            [],
            [],
            400
        );
    }

    /*
     * Always calculate pending on server.
     */
    $amountPending = round(
        max(
            0,
            $totalAmount - $amountPaid
        ),
        2
    );

    /*
     * Always calculate status on server.
     */
    if ($amountPaid <= 0) {

        $paymentStatus = ($paymentStatus === 'Pending') ? 'Pending' : 'Not Paid';

    } elseif ($amountPaid < $totalAmount) {

        $paymentStatus = 'Partially Paid';

    } else {

        $paymentStatus = 'Paid';
    }
}


/*
|--------------------------------------------------------------------------
| Database
|--------------------------------------------------------------------------
*/

$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    sendResponse(
        false,
        'Database connection failed.',
        [],
        [],
        500
    );
}

try {

    /*
     * ---------------------------------------------------------------
     * Customer validation
     * ---------------------------------------------------------------
     */

    $customerStmt = $conn->prepare(
        'SELECT *
         FROM customers
         WHERE id = ?
         LIMIT 1'
    );

    if (!$customerStmt) {
        throw new Exception(
            'Failed to prepare customer query.'
        );
    }

    $customerStmt->bind_param(
        'i',
        $customerId
    );

    if (!$customerStmt->execute()) {
        $customerStmt->close();

        throw new Exception(
            'Failed to validate customer.'
        );
    }

    $customerResult =
        $customerStmt->get_result();

    if ($customerResult->num_rows === 0) {
        $customerStmt->close();

        throw new Exception(
            'Customer not found.'
        );
    }

    $customerStmt->close();


    /*
     * ---------------------------------------------------------------
     * Transaction
     * ---------------------------------------------------------------
     */

    $conn->begin_transaction();

    if ($verificationSubmissionId > 0) {
        assertCustomerVerificationCommitAccess(
            $conn,
            $verificationSubmissionId,
            (int) ($currentUser['user_id'] ?? 0)
        );
        $submissionStmt = $conn->prepare(
            'SELECT submission_data FROM customer_payment_verification_submissions
             WHERE id = ? AND status = \'Applying\' FOR UPDATE'
        );
        if (!$submissionStmt) {
            throw new Exception('Unable to verify the customer payment submission.');
        }
        $submissionStmt->bind_param('i', $verificationSubmissionId);
        if (!$submissionStmt->execute()) {
            $submissionStmt->close();
            throw new Exception('Unable to load the customer payment submission.');
        }
        $submissionData = json_decode(
            (string) ($submissionStmt->get_result()->fetch_assoc()['submission_data'] ?? ''),
            true
        );
        $submissionStmt->close();
        $isCourierVerification = is_array($submissionData) && ($submissionData['source'] ?? '') === 'courier';
    }

    if ($vehicleId > 0) {
        $vehicleCheck = $conn->prepare('SELECT id FROM customer_vehicle_details WHERE id = ? AND customer_id = ? LIMIT 1');
        $vehicleCheck->bind_param('ii', $vehicleId, $customerId);
        $vehicleCheck->execute();
        if ($vehicleCheck->get_result()->num_rows === 0) {
            $vehicleCheck->close();
            throw new Exception('Selected customer vehicle was not found.');
        }
        $vehicleCheck->close();
    }

    $completeCustomerStock = static function ($conn, $customerId, $vehicleId) use ($currentUser) {
        $vehicleStmt = $conn->prepare('SELECT id, device_id, imei_no, sim_id_1, sim_id_2 FROM customer_vehicle_details WHERE ' . ($vehicleId > 0 ? 'id = ? AND customer_id = ?' : 'customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 1') . ' FOR UPDATE');
        $stockTargetId = $vehicleId > 0 ? $vehicleId : $customerId;
        if ($vehicleId > 0) {
            $vehicleStmt->bind_param('ii', $stockTargetId, $customerId);
        } else {
            $vehicleStmt->bind_param('i', $stockTargetId);
        }
        $vehicleStmt->execute();
        $vehicle = $vehicleStmt->get_result()->fetch_assoc();
        $vehicleStmt->close();
        if (!$vehicle) {
            throw new Exception('Customer vehicle details are required before completing payment.');
        }

        if (trim((string) ($vehicle['imei_no'] ?? '')) !== '') {
            $deviceLookup = $conn->prepare(
                'SELECT id FROM devices
                 WHERE BINARY imei_no = BINARY ? AND deleted_at IS NULL
                 LIMIT 1 FOR UPDATE'
            );
            $deviceLookup->bind_param('s', $vehicle['imei_no']);
            $deviceLookup->execute();
            $device = $deviceLookup->get_result()->fetch_assoc();
            $deviceLookup->close();
            if (!$device) {
                throw new Exception('Customer device IMEI was not found in active device inventory.');
            }
            $deviceId = (int) $device['id'];
            $vehicleRecordId = (int) $vehicle['id'];
            if (!empty($vehicle['device_id']) && (int) $vehicle['device_id'] !== $deviceId) {
                throw new Exception('Customer device ID does not match the saved IMEI.');
            }
            $assignmentCheck = $conn->prepare(
                'SELECT id FROM customer_vehicle_details
                 WHERE (device_id = ? OR BINARY imei_no = BINARY ?)
                   AND id <> ? LIMIT 1 FOR UPDATE'
            );
            $assignmentCheck->bind_param('isi', $deviceId, $vehicle['imei_no'], $vehicleRecordId);
            $assignmentCheck->execute();
            $assignedElsewhere = $assignmentCheck->get_result()->num_rows > 0;
            $assignmentCheck->close();
            if ($assignedElsewhere) {
                throw new Exception('Customer device is already linked to another vehicle.');
            }

            if (empty($vehicle['device_id'])) {
                writeChangedFields(
                    $conn,
                    $vehicleRecordId,
                    'Customer Vehicle Details',
                    ['device_id' => null],
                    ['device_id' => $deviceId],
                    $currentUser
                );
                $linkStmt = $conn->prepare(
                    'UPDATE customer_vehicle_details
                     SET device_id = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND device_id IS NULL AND BINARY imei_no = BINARY ?'
                );
                $linkStmt->bind_param('iis', $deviceId, $vehicleRecordId, $vehicle['imei_no']);
                if (!$linkStmt->execute() || $linkStmt->affected_rows !== 1) {
                    $linkStmt->close();
                    throw new Exception('Failed to link the customer device before completing payment.');
                }
                $linkStmt->close();
                $vehicle['device_id'] = $deviceId;
            }
        }

        $consume = static function ($conn, $assetType, $assetId, $customerId) {
            if (!$assetId) {
                return;
            }
            $column = $assetType === 'device' ? 'device_id' : 'sim_id';
            $table = $assetType === 'device' ? 'devices' : 'sims';
            $assetStmt = $conn->prepare("SELECT id, status FROM {$table} WHERE id = ? FOR UPDATE");
            $assetStmt->bind_param('i', $assetId);
            $assetStmt->execute();
            $asset = $assetStmt->get_result()->fetch_assoc();
            $assetStmt->close();
            if (!$asset) {
                throw new Exception('Customer stock asset was not found.');
            }

            $allocationStmt = $conn->prepare("SELECT owner_type, owner_id FROM stock_allocations WHERE {$column} = ? ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE");
            $allocationStmt->bind_param('i', $assetId);
            $allocationStmt->execute();
            $allocation = $allocationStmt->get_result()->fetch_assoc();
            $allocationStmt->close();

            if ($allocation) {
                $allocationOwnerType = (string) $allocation['owner_type'];
                $allocationOwnerId = (int) $allocation['owner_id'];
                $transactionStmt = $conn->prepare("SELECT id FROM stock_transactions WHERE {$column} = ? AND from_owner_type = ? AND from_owner_id = ? AND transaction_type = 'USE' AND usage_type = 'ET' LIMIT 1");
                $transactionStmt->bind_param('isi', $assetId, $allocationOwnerType, $allocationOwnerId);
                $transactionStmt->execute();
                $hasEtTransaction = $transactionStmt->get_result()->num_rows > 0;
                $transactionStmt->close();
                if (!$hasEtTransaction) {
                    $transactionStmt = $conn->prepare("INSERT INTO stock_transactions ({$column}, from_owner_type, from_owner_id, transaction_type, usage_type, transaction_date, notes) VALUES (?, ?, ?, 'USE', 'ET', CURDATE(), ?)");
                    $notes = 'Customer vehicle completion';
                    $transactionStmt->bind_param('isis', $assetId, $allocationOwnerType, $allocationOwnerId, $notes);
                    if (!$transactionStmt->execute()) {
                        throw new Exception('Failed to record customer stock usage.');
                    }
                    $transactionStmt->close();
                }
            }

            $statusStmt = $conn->prepare("UPDATE {$table} SET status = 'used', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $statusStmt->bind_param('i', $assetId);
            if (!$statusStmt->execute()) {
                throw new Exception('Failed to mark customer stock asset as used.');
            }
            $statusStmt->close();
        };

        $consume($conn, 'device', (int) ($vehicle['device_id'] ?? 0), $customerId);
        $consume($conn, 'sim', (int) ($vehicle['sim_id_1'] ?? 0), $customerId);
        $consume($conn, 'sim', (int) ($vehicle['sim_id_2'] ?? 0), $customerId);
    };

    $syncCashCollection = static function ($conn, int $customerId, int $vehicleId, int $paymentId, float $totalAmount, bool $cashToTechnician, bool $cashToDealer, bool $cashToEt, array $currentUser): void {
        $selectedType = $cashToTechnician ? 'Technician' : ($cashToDealer ? 'Dealer' : ($cashToEt ? 'ET' : null));
        $existingStmt = $conn->prepare('SELECT * FROM customer_cash_collections WHERE customer_id = ? AND payment_id = ? LIMIT 1 FOR UPDATE');
        $existingStmt->bind_param('ii', $customerId, $paymentId);
        $existingStmt->execute();
        $existing = $existingStmt->get_result()->fetch_assoc();
        $existingStmt->close();

        if ($selectedType === null) {
            if ($existing) {
                $deleteStmt = $conn->prepare('DELETE FROM customer_cash_collections WHERE id = ?');
                $collectionId = (int) $existing['id'];
                $deleteStmt->bind_param('i', $collectionId);
                if (!$deleteStmt->execute()) throw new Exception('Failed to remove customer cash collection.');
                $deleteStmt->close();
                writeDeleteSnapshot($conn, $collectionId, 'Customer Cash Collection', $existing, $currentUser);
            }
            return;
        }

        $installationStmt = $conn->prepare('SELECT id, installation_person_type, installation_person_id FROM customer_installations WHERE ' . ($vehicleId > 0 ? 'vehicle_id = ?' : 'customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 1') . ' FOR UPDATE');
        $installationTargetId = $vehicleId > 0 ? $vehicleId : $customerId;
        $installationStmt->bind_param('i', $installationTargetId);
        $installationStmt->execute();
        $installation = $installationStmt->get_result()->fetch_assoc();
        $installationStmt->close();
        if (!$installation) throw new Exception('Installation details are required before assigning customer cash.');
        $recipientId = null;
        if ($selectedType !== 'ET') {
            $installationPersonType = $installation['installation_person_type'];
            if ($installationPersonType === '') {
                $dealerCheck = $conn->prepare('SELECT id FROM dealers WHERE id = ? LIMIT 1');
                $installationPersonId = (int) $installation['installation_person_id'];
                $dealerCheck->bind_param('i', $installationPersonId);
                $dealerCheck->execute();
                $isDealer = $dealerCheck->get_result()->num_rows > 0;
                $dealerCheck->close();
                $installationPersonType = $isDealer ? 'Dealer' : 'Technician';
            }
            $installationRecipientType = in_array(
                $installationPersonType,
                ['Onsite Dealer', 'Offsite Dealer', 'Dealer'],
                true
            ) ? 'Dealer' : $installationPersonType;
            if ($installationRecipientType !== $selectedType) {
                throw new Exception('Cash recipient must match the installation person type.');
            }
            $recipientId = (int) $installation['installation_person_id'];
        }

        $amountCollected = round($totalAmount, 2);
        $amountRemitted = $selectedType === 'ET'
            ? $amountCollected
            : ($existing ? round((float) $existing['amount_remitted'], 2) : 0.0);
        if ($amountRemitted > $amountCollected) {
            throw new Exception('Collected amount cannot be less than the amount already remitted.');
        }
        $pendingAmount = round($amountCollected - $amountRemitted, 2);
        $status = $pendingAmount <= 0 ? 'Paid' : ($amountRemitted > 0 ? 'Partially Paid' : 'Pending');

        $existingRecipientId = $existing && $existing['recipient_id'] !== null
            ? (int) $existing['recipient_id']
            : null;
        if ($existing && ($existing['recipient_type'] !== $selectedType || $existingRecipientId !== $recipientId)) {
            $deleteStmt = $conn->prepare('DELETE FROM customer_cash_collections WHERE id = ?');
            $collectionId = (int) $existing['id'];
            $deleteStmt->bind_param('i', $collectionId);
            if (!$deleteStmt->execute()) throw new Exception('Failed to replace customer cash collection.');
            $deleteStmt->close();
            $existing = null;
        }

        if ($existing) {
            $updateStmt = $conn->prepare("UPDATE customer_cash_collections SET amount_collected = ?, amount_remitted = ?, pending_amount = ?, settlement_status = ?, settlement_date = CASE WHEN recipient_type = 'ET' THEN CURDATE() ELSE settlement_date END, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $collectionId = (int) $existing['id'];
            $updateStmt->bind_param('dddsi', $amountCollected, $amountRemitted, $pendingAmount, $status, $collectionId);
            if (!$updateStmt->execute()) throw new Exception('Failed to update customer cash collection.');
            $updateStmt->close();
            writeChangedFields($conn, $collectionId, 'Customer Cash Collection', $existing, ['amount_collected' => $amountCollected, 'amount_remitted' => $amountRemitted, 'pending_amount' => $pendingAmount, 'settlement_status' => $status], $currentUser);
            return;
        }

        $insertStmt = $conn->prepare("INSERT INTO customer_cash_collections (customer_id, payment_id, installation_id, recipient_type, recipient_id, amount_collected, amount_remitted, pending_amount, settlement_status, settlement_date) VALUES (?, ?, ?, ?, NULLIF(?, 0), ?, ?, ?, ?, IF(? = 'ET', CURDATE(), NULL))");
        $installationId = (int) $installation['id'];
        $recipientIdValue = $recipientId ?? 0;
        $insertStmt->bind_param('iiisidddss', $customerId, $paymentId, $installationId, $selectedType, $recipientIdValue, $amountCollected, $amountRemitted, $pendingAmount, $status, $selectedType);
        if (!$insertStmt->execute()) throw new Exception('Failed to create customer cash collection.');
        $collectionId = $insertStmt->insert_id;
        $insertStmt->close();
        writeCreatedFields($conn, $collectionId, 'Customer Cash Collection', ['customer_id' => $customerId, 'payment_id' => $paymentId, 'recipient_type' => $selectedType, 'recipient_id' => $recipientId, 'amount_collected' => $amountCollected, 'amount_remitted' => $amountRemitted, 'pending_amount' => $pendingAmount, 'settlement_status' => $status], $currentUser);
    };

    $recordInitialPayment = static function (
        $conn,
        int $paymentId,
        int $customerId,
        float $amount,
        ?string $mode,
        ?string $transactionId,
        string $status,
        array $currentUser,
        ?array $entries = null,
        int $vehicleId = 0
    ) use ($verificationSubmissionId, $totalAmount, $isCourierVerification): void {
        if (is_array($entries) && count($entries) > 0) {
            $cumulativeAmount = 0.0;
            foreach ($entries as $index => $entry) {
                $entryAmount = round((float) $entry['amount'], 2);
                $entryMode = (string) $entry['payment_mode'];
                $entryTransactionId = (string) $entry['transaction_id'];
                $entryDate = (string) $entry['payment_date'];
                $requestKey = (string) ($entry['request_key'] ?? '');
                if ($requestKey === '') {
                    $requestKey = 'initial-split-' . ($verificationSubmissionId > 0
                        ? $verificationSubmissionId
                        : $paymentId) . '-' . ($index + 1);
                }
                $cumulativeAmount = round($cumulativeAmount + $entryAmount, 2);
                $entryStatus = $cumulativeAmount >= $totalAmount
                    ? 'Paid'
                    : 'Partially Paid';
                $notes = (string) ($entry['notes'] ?? '');
                if ($notes === '') {
                    $notes = 'Initial customer payment';
                }

                $existingHistoryStmt = $conn->prepare(
                    'SELECT id, payment_id, customer_id, amount, payment_mode, transaction_id, payment_date
                     FROM customer_payment_transactions
                     WHERE request_key = ? LIMIT 1 FOR UPDATE'
                );
                if (!$existingHistoryStmt) {
                    throw new Exception('Failed to prepare split payment idempotency check.');
                }
                $existingHistoryStmt->bind_param('s', $requestKey);
                if (!$existingHistoryStmt->execute()) {
                    $existingHistoryStmt->close();
                    throw new Exception('Failed to check split payment history.');
                }
                $existingHistory = $existingHistoryStmt->get_result()->fetch_assoc();
                $existingHistoryStmt->close();
                if ($existingHistory) {
                    $isSameEntry = (int) $existingHistory['payment_id'] === $paymentId
                        && (int) $existingHistory['customer_id'] === $customerId
                        && abs((float) $existingHistory['amount'] - $entryAmount) < 0.005
                        && (string) $existingHistory['payment_mode'] === $entryMode
                        && (string) ($existingHistory['transaction_id'] ?? '') === $entryTransactionId
                        && (string) $existingHistory['payment_date'] === $entryDate;
                    if (!$isSameEntry) {
                        throw new Exception('A split payment request key is already associated with different payment details.');
                    }
                    $historyId = (int) $existingHistory['id'];
                } else {
                    $insert = $conn->prepare(
                        "INSERT INTO customer_payment_transactions
                            (payment_id, customer_id, request_key, amount, payment_mode, transaction_id,
                             payment_date, payment_status, notes, created_by_user_id)
                         VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), ?)"
                    );
                    if (!$insert) {
                        throw new Exception('Failed to prepare split payment history entry.');
                    }
                    $createdBy = (int) ($currentUser['user_id'] ?? 0);
                    $insert->bind_param(
                        'iisdsssssi',
                        $paymentId,
                        $customerId,
                        $requestKey,
                        $entryAmount,
                        $entryMode,
                        $entryTransactionId,
                        $entryDate,
                        $entryStatus,
                        $notes,
                        $createdBy
                    );
                    if (!$insert->execute()) {
                        $insert->close();
                        throw new Exception('Failed to record split customer payment history.');
                    }
                    $historyId = (int) $insert->insert_id;
                    $insert->close();
                }

                if ($entryTransactionId !== '') {
                    $entryType = (string) $entry['transaction_type'];
                    if ($entryType === 'legacy'
                        && loadSharedTransaction($conn, $entryTransactionId, true)) {
                        $entryType = 'existing';
                    }
                    if (in_array($entryType, ['new', 'existing'], true)) {
                        saveCustomerPaymentTransactionAllocation(
                            $conn,
                            $historyId,
                            $paymentId,
                            $customerId,
                            $vehicleId,
                            $entryType,
                            $entryTransactionId,
                            $entryAmount,
                            $entryMode,
                            (int) ($currentUser['auth_user_id'] ?? $currentUser['user_id'] ?? 0),
                            $isCourierVerification
                                ? ($entry['original_transaction_amount'] ?? null)
                                : null
                        );
                    }
                }
            }
            return;
        }

        if ($amount <= 0) {
            return;
        }

        $check = $conn->prepare('SELECT id FROM customer_payment_transactions WHERE payment_id = ? LIMIT 1');
        if (!$check) {
            throw new Exception('Failed to check customer payment history.');
        }
        $check->bind_param('i', $paymentId);
        if (!$check->execute()) {
            $check->close();
            throw new Exception('Failed to load customer payment history.');
        }
        $hasHistory = $check->get_result()->num_rows > 0;
        $check->close();
        if ($hasHistory) {
            return;
        }

        $insert = $conn->prepare(
            "INSERT INTO customer_payment_transactions
                (payment_id, customer_id, request_key, amount, payment_mode, transaction_id, payment_date, payment_status, notes, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), CURDATE(), ?, 'Initial customer payment', ?)"
        );
        if (!$insert) {
            throw new Exception('Failed to prepare initial customer payment history.');
        }
        $requestKey = 'initial-' . $paymentId;
        $paymentMode = $mode ?: 'Cash';
        $createdBy = (int) ($currentUser['user_id'] ?? 0);
        $insert->bind_param(
            'iisdsssi',
            $paymentId,
            $customerId,
            $requestKey,
            $amount,
            $paymentMode,
            $transactionId,
            $status,
            $createdBy
        );
        if (!$insert->execute()) {
            $insert->close();
            throw new Exception('Failed to record initial customer payment history.');
        }
        $insert->close();
    };


    /*
     * ---------------------------------------------------------------
     * Check existing payment row
     * ---------------------------------------------------------------
     */

    if ($requestedPaymentId > 0) {
        $checkStmt = $conn->prepare(
            'SELECT *
             FROM customer_payments
             WHERE id = ? AND customer_id = ?
               AND (vehicle_id = NULLIF(?, 0) OR vehicle_id IS NULL)
             LIMIT 1
             FOR UPDATE'
        );
    } else {
        $paymentWhere = $vehicleId > 0 ? 'vehicle_id = ?' : 'vehicle_id IS NULL AND customer_id = ?';
        $checkStmt = $conn->prepare(
            "SELECT *
             FROM customer_payments
             WHERE {$paymentWhere}
             " . ($vehicleId > 0 ? 'AND customer_id = ?' : '') . "
             ORDER BY created_at DESC, id DESC
             LIMIT 1
             FOR UPDATE"
        );
    }

    if (!$checkStmt) {
        throw new Exception(
            'Failed to prepare existing payment check.'
        );
    }
    if ($requestedPaymentId > 0) {
        $checkStmt->bind_param('iii', $requestedPaymentId, $customerId, $vehicleId);
    } elseif ($vehicleId > 0) {
        $checkStmt->bind_param('ii', $vehicleId, $customerId);
    } else {
        $checkStmt->bind_param('i', $customerId);
    }

    if (!$checkStmt->execute()) {
        $checkStmt->close();

        throw new Exception(
            'Failed to check existing payment.'
        );
    }

    $existingResult =
        $checkStmt->get_result();

    $existingPaymentId = null;
    $existingRow = null;

    if ($existingResult->num_rows > 0) {
        $existingRow = $existingResult->fetch_assoc();
        $existingPaymentId = (int) $existingRow['id'];
    }

    $checkStmt->close();
    if ($requestedPaymentId > 0 && $existingPaymentId === null) {
        throw new Exception('Selected payment record does not belong to this customer and vehicle.');
    }

    if ($transactionType !== ''
        && !in_array($transactionType, ['new', 'existing', 'legacy'], true)) {
        throw new InvalidArgumentException('Invalid transaction type.');
    }
    if (in_array($transactionType, ['new', 'existing'], true) && $paymentStep !== 1) {
        throw new InvalidArgumentException('Transaction allocations can only be saved with Payment Part 1.');
    }

    $allocationTablesInstalled = transactionIdTableExists($conn, 'customer_payment_allocations');
    if (in_array($transactionType, ['new', 'existing'], true) && !$allocationTablesInstalled) {
        throw new RuntimeException(
            'Shared transaction allocation is not installed. Apply backend/migrations/customer_shared_transaction_allocations.sql.'
        );
    }
    $existingSharedAllocation = $existingPaymentId !== null && $allocationTablesInstalled
        ? getActiveCustomerPaymentAllocation($conn, $existingPaymentId, true)
        : null;

    if ($transactionType === 'legacy') {
        $existingTransactionId = trim((string) ($existingRow['transaction_id'] ?? ''));
        if ($paymentStep !== 1
            || $existingPaymentId === null
            || $existingSharedAllocation
            || $existingTransactionId === ''
            || $existingTransactionId !== trim($transactionId)) {
            throw new InvalidArgumentException('The saved legacy transaction can only be kept unchanged.');
        }
    }


    /*
     * ---------------------------------------------------------------
     * Prepare nullable values
     * ---------------------------------------------------------------
     */

    $transactionIdValue =
        $transactionId === ''
            ? null
            : $transactionId;
    if (in_array($transactionType, ['new', 'existing'], true) && $transactionId !== '') {
        $transactionIdValue = null;
    } elseif ($existingSharedAllocation) {
        $transactionIdValue = null;
    }

    $paymentModeValue =
        $paymentMode === ''
            ? null
            : $paymentMode;


    /*
     * ---------------------------------------------------------------
     * UPDATE existing payment
     * ---------------------------------------------------------------
     */

if ($existingPaymentId !== null) {
    $paymentChanges = [
        'total_sale_amount' => $totalSaleAmount,
        'transaction_id' => $transactionIdValue,
        'payment_mode' => $paymentModeValue
    ];
    if ($paymentStep !== 1) {
        $paymentChanges += [
            'device_charge' => $deviceCharge,
            'software_charge' => $softwareCharge,
            'technician_charge' => $technicianCharge,
            'sim_charge' => $simCharge,
            'courier_charge' => $courierCharge,
            'total_amount' => $totalAmount,
            'amount_paid' => $amountPaid,
            'amount_pending' => $amountPending,
            'payment_status' => $paymentStatus
        ];
    }
    writeChangedFields($conn, $existingPaymentId, 'Customer Payment', $existingRow, $paymentChanges, $currentUser);
    if ($paymentStep === 1) {
        // Only update header fields for step 1
        $updateStmt = $conn->prepare(
            'UPDATE customer_payments
             SET total_sale_amount = ?,
                 transaction_id = ?,
                 payment_mode = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if (!$updateStmt) {
            throw new Exception('Failed to prepare payment update (step 1).');
        }
        $bindResult = $updateStmt->bind_param(
            'dssi',
            $totalSaleAmount,
            $transactionIdValue,
            $paymentModeValue,
            $existingPaymentId
        );
    } else {
        // Full update for step 2
        $updateStmt = $conn->prepare(
            'UPDATE customer_payments
             SET total_sale_amount = ?,
                 transaction_id = ?,
                 payment_mode = ?,
                 device_charge = ?,
                 software_charge = ?,
                 technician_charge = ?,
                 sim_charge = ?,
                 courier_charge = ?,
                 total_amount = ?,
                 amount_paid = ?,
                 amount_pending = ?,
                 payment_status = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        if (!$updateStmt) {
            throw new Exception('Failed to prepare payment update.');
        }
        $bindResult = $updateStmt->bind_param(
            'dssddddddddsi',
            $totalSaleAmount,
            $transactionIdValue,
            $paymentModeValue,
            $deviceCharge,
            $softwareCharge,
            $technicianCharge,
            $simCharge,
            $courierCharge,
            $totalAmount,
            $amountPaid,
            $amountPending,
            $paymentStatus,
            $existingPaymentId
        );
    }
    if (!$bindResult) {
        $updateStmt->close();
        throw new Exception('Failed to bind payment update parameters.');
    }
    if (!$updateStmt->execute()) {
        $updateStmt->close();
        throw new Exception('Failed to update payment details.');
    }
    $updateStmt->close();
    reserveTransactionId($conn, (string) ($transactionIdValue ?? ''), 'customer_payments', (string) $existingPaymentId);
    if ($paymentStep === 1 && in_array($transactionType, ['new', 'existing'], true)) {
        saveCustomerSharedPaymentAllocation(
            $conn,
            $existingPaymentId,
            $customerId,
            $vehicleId,
            $transactionType,
            $transactionId,
            $originalTransactionAmount,
            $allocationAmount,
            $paymentModeValue,
            (int) ($currentUser['auth_user_id'] ?? $currentUser['user_id'] ?? 0)
        );
    }
    if ($paymentStep === 2) {
        $recordInitialPayment(
            $conn,
            $existingPaymentId,
            $customerId,
            $amountPaid,
            $paymentModeValue,
            $transactionIdValue,
            $paymentStatus,
            $currentUser,
            $transactionEntries,
            $vehicleId
        );
        $syncCashCollection($conn, $customerId, $vehicleId, $existingPaymentId, $totalAmount, $cashToTechnician, $cashToDealer, $cashToEt, $currentUser);
        if (!$isCourierVerification) {
            $completeCustomerStock($conn, $customerId, $vehicleId);
        }
    }
    $conn->commit();
    $conn->close();
    sendResponse(
        true,
        $paymentStep === 1
            ? 'Payment Part 1 updated successfully.'
            : 'Payment details updated successfully.',
        [
            'customer_id' => $customerId,
            'payment_id' => $existingPaymentId,
            'action' => 'update'
        ]
    );
}


    /*
     * ---------------------------------------------------------------
     * INSERT new payment
     * ---------------------------------------------------------------
     */

    $insertStmt = $conn->prepare(
        'INSERT INTO customer_payments (
            customer_id,
            vehicle_id,
            total_sale_amount,
            transaction_id,
            payment_mode,
            device_charge,
            software_charge,
            technician_charge,
            sim_charge,
            courier_charge,
            total_amount,
            amount_paid,
            amount_pending,
            payment_status
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    if (!$insertStmt) {
        throw new Exception(
            'Failed to prepare payment insert.'
        );
    }

    $paymentVehicleId = $vehicleId > 0 ? $vehicleId : null;
    $bindResult = $insertStmt->bind_param(
        'iidssdddddddds',
        $customerId,
        $paymentVehicleId,
        $totalSaleAmount,
        $transactionIdValue,
        $paymentModeValue,
        $deviceCharge,
        $softwareCharge,
        $technicianCharge,
        $simCharge,
        $courierCharge,
        $totalAmount,
        $amountPaid,
        $amountPending,
        $paymentStatus
    );

    if (!$bindResult) {
        $insertStmt->close();

        throw new Exception(
            'Failed to bind payment insert parameters.'
        );
    }

    if (!$insertStmt->execute()) {
        $insertStmt->close();

        throw new Exception(
            'Failed to create payment details.'
        );
    }

    $paymentId =
        $insertStmt->insert_id;

    $insertStmt->close();
    reserveTransactionId($conn, (string) ($transactionIdValue ?? ''), 'customer_payments', (string) $paymentId);
    if ($paymentStep === 1 && in_array($transactionType, ['new', 'existing'], true)) {
        saveCustomerSharedPaymentAllocation(
            $conn,
            $paymentId,
            $customerId,
            $vehicleId,
            $transactionType,
            $transactionId,
            $originalTransactionAmount,
            $allocationAmount,
            $paymentModeValue,
            (int) ($currentUser['auth_user_id'] ?? $currentUser['user_id'] ?? 0)
        );
    }

    writeCreatedFields($conn, $paymentId, 'Customer Payment', [
        'customer_id' => $customerId,
        'total_sale_amount' => $totalSaleAmount,
        'transaction_id' => $transactionIdValue,
        'payment_mode' => $paymentModeValue,
        'device_charge' => $deviceCharge,
        'software_charge' => $softwareCharge,
        'technician_charge' => $technicianCharge,
        'sim_charge' => $simCharge,
        'courier_charge' => $courierCharge,
        'total_amount' => $totalAmount,
        'amount_paid' => $amountPaid,
        'amount_pending' => $amountPending,
        'payment_status' => $paymentStatus
    ], $currentUser);

    if ($paymentStep === 2) {
        $recordInitialPayment(
            $conn,
            $paymentId,
            $customerId,
            $amountPaid,
            $paymentModeValue,
            $transactionIdValue,
            $paymentStatus,
            $currentUser,
            $transactionEntries,
            $vehicleId
        );
        $syncCashCollection($conn, $customerId, $vehicleId, $paymentId, $totalAmount, $cashToTechnician, $cashToDealer, $cashToEt, $currentUser);
        if (!$isCourierVerification) {
            $completeCustomerStock($conn, $customerId, $vehicleId);
        }
    }


    /*
     * ---------------------------------------------------------------
     * Commit
     * ---------------------------------------------------------------
     */

    $conn->commit();
    $conn->close();

    sendResponse(
        true,
        $paymentStep === 1
            ? 'Payment Part 1 saved successfully.'
            : 'Payment details saved successfully.',
        [
            'customer_id' => $customerId,
            'payment_id' => $paymentId,
            'action' => 'insert'
        ]
    );

} catch (Throwable $e) {

    if ($conn) {
        $conn->rollback();
        $conn->close();
    }

    error_log(
        'Customer Payment Error: ' .
        $e->getMessage()
    );

    sendResponse(
        false,
        $e->getMessage(),
        [],
        [],
        400
    );
}

?>