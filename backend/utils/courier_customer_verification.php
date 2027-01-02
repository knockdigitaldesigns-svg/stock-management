<?php

require_once __DIR__ . '/customer_payment_verification.php';
require_once __DIR__ . '/courier_customer_validation.php';

function courierReplacementWorkflowVehicleForRecord(array $workflow, int $vehicleId = 0): ?array
{
    $step2 = is_array($workflow['step2'] ?? null) ? $workflow['step2'] : null;
    if ($step2 && ($vehicleId <= 0 || (int) ($step2['vehicle_record_id'] ?? 0) === $vehicleId)) {
        return $step2;
    }

    foreach (($workflow['vehicles'] ?? []) as $vehicle) {
        if (!is_array($vehicle)) {
            continue;
        }
        if ($vehicleId <= 0 || (int) ($vehicle['vehicle_record_id'] ?? 0) === $vehicleId) {
            return $vehicle;
        }
    }

    return null;
}

function courierReplacementPaymentTransactionEntries(array $replacement, string $fallbackKey = ''): array
{
    $amountPaid = (float) ($replacement['replacement_amount_paid'] ?? 0);
    if ($amountPaid <= 0) {
        return [];
    }

    $paymentMode = trim((string) ($replacement['payment_mode'] ?? ''));
    $isCash = $paymentMode === 'Cash';
    $paymentDate = trim((string) (
        $replacement['payment_date']
        ?? $replacement['replacement_date']
        ?? date('Y-m-d')
    ));
    if ($paymentDate === '') {
        $paymentDate = trim((string) ($replacement['replacement_date'] ?? date('Y-m-d')));
    }

    return [[
        'request_key' => 'replacement-' . substr(
            hash('sha256', (string) ($replacement['request_key'] ?? $fallbackKey)),
            0,
            24
        ),
        'transaction_type' => $isCash ? 'none' : 'new',
        'transaction_id' => $isCash ? '' : trim((string) ($replacement['transaction_id'] ?? '')),
        'original_transaction_amount' => $isCash ? null : $amountPaid,
        'allocation_amount' => $amountPaid,
        'amount' => $amountPaid,
        'payment_mode' => $paymentMode,
        'payment_date' => $paymentDate
    ]];
}

function normalizeCourierReplacementWorkflowPaymentEntries(array $workflow): array
{
    if (($workflow['source'] ?? '') !== 'customer_vehicle_replacement'
        || !is_array($workflow['vehicles'] ?? null)) {
        return $workflow;
    }

    foreach ($workflow['vehicles'] as $index => $vehicle) {
        if (!is_array($vehicle) || !is_array($vehicle['payment_part2'] ?? null)) {
            continue;
        }

        $part2 = $vehicle['payment_part2'];
        $amountPaid = (float) ($part2['amount_paid'] ?? $part2['amountPaid'] ?? 0);
        $entries = is_array($part2['transaction_entries'] ?? null)
            ? $part2['transaction_entries']
            : [];
        $entryTotal = 0.0;
        foreach ($entries as $entry) {
            if (is_array($entry)) {
                $entryTotal += (float) ($entry['allocation_amount'] ?? $entry['amount'] ?? 0);
            }
        }
        if (round($entryTotal * 100) === round($amountPaid * 100)) {
            $part2['transaction_entries'] = $entries;
            $vehicle['payment_part2'] = $part2;
            $workflow['vehicles'][$index] = $vehicle;
            continue;
        }

        $part1 = is_array($vehicle['payment_part1'] ?? null) ? $vehicle['payment_part1'] : [];
        $replacement = is_array($workflow['replacement'] ?? null) ? $workflow['replacement'] : [];
        $replacement['replacement_amount_paid'] = $amountPaid;
        $replacement['request_key'] = (string) (
            $replacement['request_key']
            ?? ('courier-replacement-' . (int) ($vehicle['vehicle_record_id'] ?? $index))
        );
        $replacement['payment_mode'] = (string) (
            $part2['payment_mode']
            ?? $part2['paymentMode']
            ?? $part1['payment_mode']
            ?? $part1['paymentMode']
            ?? ''
        );
        $replacement['transaction_id'] = (string) (
            $part2['transaction_id']
            ?? $part2['transactionId']
            ?? $part1['transaction_id']
            ?? $part1['transactionId']
            ?? ''
        );
        $replacement['payment_date'] = (string) (
            $part2['payment_date']
            ?? $part2['paymentDate']
            ?? $replacement['payment_date']
            ?? date('Y-m-d')
        );
        $part2['transaction_entries'] = courierReplacementPaymentTransactionEntries(
            $replacement,
            (string) $replacement['request_key']
        );
        $vehicle['payment_part2'] = $part2;
        $workflow['vehicles'][$index] = $vehicle;
    }

    return $workflow;
}

function resolveCourierReplacementContext(mysqli $conn, array $submissionData): ?array
{
    if (($submissionData['source'] ?? '') !== 'courier') {
        return null;
    }

    $context = $submissionData['replacement_courier'] ?? null;
    if (is_array($context)
        && (int) ($context['replacement_submission_id'] ?? 0) > 0
        && (int) ($context['customer_id'] ?? 0) > 0
        && (int) ($context['vehicle_id'] ?? 0) > 0) {
        return [
            'replacement_submission_id' => (int) $context['replacement_submission_id'],
            'customer_id' => (int) $context['customer_id'],
            'vehicle_id' => (int) $context['vehicle_id'],
            'courier_request_id' => (int) ($context['courier_request_id'] ?? 0)
        ];
    }

    $requestIds = array_values(array_unique(array_filter(
        array_map('intval', is_array($submissionData['courier_request_ids'] ?? null)
            ? $submissionData['courier_request_ids']
            : []),
        static function (int $requestId): bool {
            return $requestId > 0;
        }
    )));
    $customerId = (int) ($submissionData['existing_customer_id'] ?? 0);
    if (count($requestIds) !== 1 || $customerId <= 0) {
        return null;
    }

    $requestStmt = $conn->prepare(
        'SELECT customer_id, device_id, sim_id, new_customer_data
         FROM courier_requests WHERE id = ? LIMIT 1'
    );
    if (!$requestStmt) {
        throw new RuntimeException('Unable to prepare replacement courier lookup.');
    }
    $requestStmt->bind_param('i', $requestIds[0]);
    if (!$requestStmt->execute()) {
        $requestStmt->close();
        throw new RuntimeException('Unable to load replacement courier details.');
    }
    $request = $requestStmt->get_result()->fetch_assoc();
    $requestStmt->close();
    if (!$request || (int) ($request['customer_id'] ?? 0) !== $customerId) {
        return null;
    }

    $workflow = json_decode((string) ($request['new_customer_data'] ?? ''), true);
    $vehicle = is_array($workflow) ? courierReplacementWorkflowVehicleForRecord($workflow) : null;
    $vehicle = is_array($vehicle) ? $vehicle : [];
    $vehicleId = (int) ($vehicle['vehicle_record_id'] ?? 0);
    if ($vehicleId <= 0) {
        return null;
    }

    $replacementStmt = $conn->prepare(
        'SELECT id, status, submission_data
         FROM customer_payment_verification_submissions
         WHERE existing_customer_id = ?
         ORDER BY id DESC LIMIT 100'
    );
    if (!$replacementStmt) {
        throw new RuntimeException('Unable to prepare replacement verification lookup.');
    }
    $replacementStmt->bind_param('i', $customerId);
    if (!$replacementStmt->execute()) {
        $replacementStmt->close();
        throw new RuntimeException('Unable to load the linked replacement verification.');
    }
    $result = $replacementStmt->get_result();
    $match = null;
    while ($candidate = $result->fetch_assoc()) {
        $data = json_decode((string) $candidate['submission_data'], true);
        $replacement = is_array($data['replacement'] ?? null) ? $data['replacement'] : [];
        if (($data['source'] ?? '') !== 'customer_vehicle_replacement'
            || empty($replacement['via_courier'])
            || (int) ($replacement['vehicle_id'] ?? 0) !== $vehicleId) {
            continue;
        }

        $replacementType = (string) ($replacement['replacement_type'] ?? '');
        $changesDevice = in_array($replacementType, ['Device Change', 'Both Change (Device + SIM)'], true);
        $changesSim = in_array($replacementType, ['SIM Change', 'Both Change (Device + SIM)'], true);
        $deviceMatches = $changesDevice
            ? (int) ($request['device_id'] ?? 0) > 0
                && (string) ($replacement['new_imei_no'] ?? '') === (string) ($vehicle['imei_no'] ?? '')
            : (int) ($request['device_id'] ?? 0) === 0;
        $simMatches = $changesSim
            ? (int) ($request['sim_id'] ?? 0) > 0
                && (string) ($replacement['new_sim_no_1'] ?? '') === (string) ($vehicle['sim_no_1'] ?? '')
            : (int) ($request['sim_id'] ?? 0) === 0;
        if (!$deviceMatches || !$simMatches) {
            continue;
        }

        $match = [
            'replacement_submission_id' => (int) $candidate['id'],
            'customer_id' => $customerId,
            'vehicle_id' => $vehicleId,
            'courier_request_id' => $requestIds[0],
            'replacement_status' => (string) $candidate['status']
        ];
        break;
    }
    $replacementStmt->close();
    return $match;
}

function createCourierCustomerVerification(mysqli $conn, array $courierRows, int $submitterUserId): int
{
    if (!$courierRows) {
        throw new RuntimeException('No courier requests were found for verification.');
    }

    $request = $courierRows[0];
    $workflow = json_decode((string) ($request['new_customer_data'] ?? ''), true);
    $workflow = is_array($workflow) ? $workflow : [];
    unset($workflow['_verification']);
    $workflow = mapCourierSoftwareToCustomerPlatform(
        $conn,
        $workflow,
        (string) ($request['software'] ?? '')
    );

    $customer = is_array($workflow['step1'] ?? null) ? $workflow['step1'] : [];
    $customerId = !empty($request['is_new_customer']) ? 0 : (int) ($request['customer_id'] ?? 0);

    if ($customerId <= 0 && !empty($request['is_new_customer'])) {
        $username = trim((string) ($customer['username'] ?? ''));
        $mobile = trim((string) ($customer['primary_mobile_no'] ?? ''));
        $platformId = (int) ($customer['platform_id'] ?? 0);
        if ($platformId > 0 && $username !== '' && $mobile !== '') {
            $match = $conn->prepare(
                'SELECT id FROM customers
                 WHERE platform_id = ?
                   AND LOWER(TRIM(username)) = LOWER(?)
                   AND TRIM(primary_mobile_no) = ?
                 ORDER BY id ASC LIMIT 1 FOR UPDATE'
            );
            if (!$match) {
                throw new RuntimeException('Unable to prepare customer identity lookup.');
            }
            $match->bind_param('iss', $platformId, $username, $mobile);
            if (!$match->execute()) {
                $match->close();
                throw new RuntimeException('Unable to identify an existing customer.');
            }
            $customerId = (int) ($match->get_result()->fetch_assoc()['id'] ?? 0);
            $match->close();
        }
    }

    if ($customerId > 0) {
        $customerStmt = $conn->prepare(
            'SELECT platform_id, username, primary_mobile_no, secondary_mobile_no,
                    email, location, pincode, status
             FROM customers WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        if (!$customerStmt) {
            throw new RuntimeException('Unable to prepare customer details lookup.');
        }
        $customerStmt->bind_param('i', $customerId);
        if (!$customerStmt->execute()) {
            $customerStmt->close();
            throw new RuntimeException('Unable to load the existing customer details.');
        }
        $existingCustomer = $customerStmt->get_result()->fetch_assoc() ?: [];
        $customerStmt->close();
        $submittedCustomer = array_filter($customer, static function ($value): bool {
            return $value !== null && trim((string) $value) !== '';
        });
        $customer = array_replace($existingCustomer, $submittedCustomer);
    }

    $requestIds = [];
    foreach ($courierRows as $row) {
        $requestIds[] = (int) $row['id'];
    }
    $requestIds = array_values(array_unique($requestIds));
    $isVehicleReplacement = ($workflow['source'] ?? '') === 'customer_vehicle_replacement'
        && is_array($workflow['replacement'] ?? null);

    $submission = [
        'source' => $isVehicleReplacement ? 'customer_vehicle_replacement' : 'courier',
        'existing_customer_id' => $customerId ?: null,
        'customer_changed' => $customerId > 0 && !empty($workflow['step1']),
        'step1' => $customer,
        'customer' => $customer,
        'courier_request_ids' => $requestIds,
    ];
    if ($isVehicleReplacement) {
        if (count($requestIds) !== 1 || $customerId <= 0) {
            throw new InvalidArgumentException('A replacement courier verification must link to one existing customer request.');
        }
        $submission['courier_request_id'] = $requestIds[0];
        $submission['replacement'] = $workflow['replacement'];
        $submission['replacement_display'] = is_array($workflow['replacement_display'] ?? null)
            ? $workflow['replacement_display']
            : [];
    }
    if (isset($workflow['vehicles']) && is_array($workflow['vehicles'])) {
        $vehicleDataList = $workflow['vehicles'];
        $vehicleCount = filter_var(
            $workflow['vehicle_count'] ?? count($vehicleDataList),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($vehicleCount === false || count($vehicleDataList) !== $vehicleCount) {
            throw new InvalidArgumentException('Total Vehicle Count must match the submitted vehicle details.');
        }

        $submissionVehicles = [];
        foreach ($vehicleDataList as $vehicleIndex => $vehicleData) {
            if (!is_array($vehicleData)) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' details are invalid.');
            }
            $installation = is_array($vehicleData['installation'] ?? null)
                ? $vehicleData['installation']
                : [];
            $paymentPart1 = is_array($vehicleData['payment_part1'] ?? null)
                ? $vehicleData['payment_part1']
                : null;
            $paymentPart2 = is_array($vehicleData['payment_part2'] ?? null)
                ? $vehicleData['payment_part2']
                : null;
            $vehicle = [
                'vehicle_no' => (string)($vehicleData['vehicle_no'] ?? ''),
                'vehicle_type_id' => (int)($vehicleData['vehicle_type_id'] ?? 0),
                'device_model_id' => (int)($vehicleData['device_model_id'] ?? 0),
                'imei_no' => (string)($vehicleData['imei_no'] ?? ''),
                'sim_no_1' => (string)($vehicleData['sim_no_1'] ?? ''),
                'sim_no_2' => (string)($vehicleData['sim_no_2'] ?? ''),
                'validity_id' => (int)($vehicleData['validity_id'] ?? 0),
                'vehicle_record_id' => max(0, (int)($vehicleData['vehicle_record_id'] ?? 0)) ?: null,
                'append_vehicle' => !empty($vehicleData['append_vehicle']),
                'changed' => is_array($vehicleData['changed'] ?? null)
                    ? $vehicleData['changed']
                    : [
                        'vehicle' => true,
                        'installation' => true,
                        'paymentPart1' => $paymentPart1 !== null,
                        'paymentPart2' => $paymentPart2 !== null
                    ],
                'installation' => $installation,
                'payment_part1' => $paymentPart1,
                'payment_part2' => $paymentPart2
            ];
            if ($customerId > 0) {
                $vehicleNo = trim($vehicle['vehicle_no']);
                $imei = trim($vehicle['imei_no']);
                if ($vehicleNo !== '' || $imei !== '') {
                    $vehicleStmt = $conn->prepare(
                        "SELECT id FROM customer_vehicle_details
                         WHERE customer_id = ?
                           AND ((? <> '' AND vehicle_no = ?) OR (? <> '' AND imei_no = ?))
                         ORDER BY id LIMIT 2 FOR UPDATE"
                    );
                    if (!$vehicleStmt) {
                        throw new RuntimeException('Unable to prepare existing vehicle lookup.');
                    }
                    $vehicleStmt->bind_param('issss', $customerId, $vehicleNo, $vehicleNo, $imei, $imei);
                    if (!$vehicleStmt->execute()) {
                        $vehicleStmt->close();
                        throw new RuntimeException('Unable to identify the existing customer vehicle.');
                    }
                    $matchedVehicles = $vehicleStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $vehicleStmt->close();
                    if (count($matchedVehicles) > 1) {
                        throw new RuntimeException('The submitted vehicle information matches multiple existing records.');
                    }
                    if ($matchedVehicles) {
                        $vehicle['vehicle_record_id'] = (int)$matchedVehicles[0]['id'];
                        $vehicle['append_vehicle'] = false;
                    } else {
                        $vehicle['append_vehicle'] = true;
                    }
                }
            } else {
                $vehicle['append_vehicle'] = true;
            }
            $submissionVehicles[] = $vehicle;
        }
        $submission['vehicle_count'] = (int)$vehicleCount;
        $submission['vehicles'] = $submissionVehicles;
        $submission['step2'] = [
            'vehicle_no' => $submissionVehicles[0]['vehicle_no'],
            'vehicle_type_id' => $submissionVehicles[0]['vehicle_type_id'],
            'device_model_id' => $submissionVehicles[0]['device_model_id'],
            'imei_no' => $submissionVehicles[0]['imei_no'],
            'sim_no_1' => $submissionVehicles[0]['sim_no_1'],
            'sim_no_2' => $submissionVehicles[0]['sim_no_2'],
            'validity_id' => $submissionVehicles[0]['validity_id']
        ];
        if ($submissionVehicles[0]['installation']) {
            $submission['step3'] = $submissionVehicles[0]['installation'];
        }
        if ($submissionVehicles[0]['payment_part1']) {
            $submission['payment_part1'] = $submissionVehicles[0]['payment_part1'];
        }
        if ($submissionVehicles[0]['payment_part2']) {
            $submission['payment_part2'] = $submissionVehicles[0]['payment_part2'];
        }
    } else {
    $step2 = is_array($workflow['step2'] ?? null) ? $workflow['step2'] : [];
    $hasVehicleData = hasCourierWorkflowStepData($step2);
    $step3 = is_array($workflow['step3'] ?? null) ? $workflow['step3'] : [];
    $step4 = is_array($workflow['step4'] ?? null) ? $workflow['step4'] : [];
    $step5 = is_array($workflow['step5'] ?? null) ? $workflow['step5'] : [];
    $hasInstallationData = hasCourierWorkflowStepData($step3);
    $hasPaymentData = hasCourierPaymentData($step4, $step5);
    $totalSaleAmount = courierPaymentTotalSaleAmount($step4, $step5);
    if ($hasPaymentData && $totalSaleAmount <= 0) {
        throw new InvalidArgumentException('Total Sale Amount is required when entering payment details.');
    }
    $paymentPart2 = null;
    if ($hasPaymentData) {
        $paymentPart2 = buildCourierPaymentPart2($step4, $step5);
    }
    if ($hasVehicleData) {
        $vehicle = [
            'vehicle_no' => (string) ($step2['vehicle_no'] ?? ''),
            'vehicle_type_id' => (int) ($step2['vehicle_type_id'] ?? 0),
            'device_model_id' => (int) ($step2['device_model_id'] ?? 0),
            'imei_no' => (string) ($step2['imei_no'] ?? ''),
            'sim_no_1' => (string) ($step2['sim_no_1'] ?? ''),
            'sim_no_2' => (string) ($step2['sim_no_2'] ?? ''),
            'validity_id' => (int) ($step2['validity_id'] ?? 0),
            'changed' => [
                'vehicle' => true,
                'installation' => $hasInstallationData,
                'paymentPart1' => $hasPaymentData,
                'paymentPart2' => $hasPaymentData
            ],
            'installation' => $hasInstallationData ? $step3 : null,
            'payment_part1' => $hasPaymentData ? $step4 : null
        ];
        if ($paymentPart2 !== null) {
            $vehicle['payment_part2'] = $paymentPart2;
        }

        if ($customerId > 0) {
            $vehicleNo = trim($vehicle['vehicle_no']);
            $imei = trim($vehicle['imei_no']);
            if ($vehicleNo !== '' || $imei !== '') {
                $vehicleStmt = $conn->prepare(
                    "SELECT id FROM customer_vehicle_details
                     WHERE customer_id = ?
                       AND ((? <> '' AND vehicle_no = ?) OR (? <> '' AND imei_no = ?))
                     ORDER BY id LIMIT 2 FOR UPDATE"
                );
                if (!$vehicleStmt) {
                    throw new RuntimeException('Unable to prepare existing vehicle lookup.');
                }
                $vehicleStmt->bind_param('issss', $customerId, $vehicleNo, $vehicleNo, $imei, $imei);
                if (!$vehicleStmt->execute()) {
                    $vehicleStmt->close();
                    throw new RuntimeException('Unable to identify the existing customer vehicle.');
                }
                $matchedVehicles = $vehicleStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $vehicleStmt->close();
                if (count($matchedVehicles) > 1) {
                    throw new RuntimeException('The submitted vehicle information matches multiple existing records.');
                }
                if ($matchedVehicles) {
                    $vehicle['vehicle_record_id'] = (int) $matchedVehicles[0]['id'];
                    $vehicle['append_vehicle'] = false;
                } else {
                    $vehicle['append_vehicle'] = true;
                }
            }
        } else {
            $vehicle['append_vehicle'] = true;
        }
        $submission['vehicles'] = [$vehicle];
    }

    $submission['step2'] = $step2;
    foreach (['step3' => $step3, 'step4' => $step4, 'step5' => $step5] as $step => $values) {
        if ($values) {
            $submission[$step] = $values;
        }
    }
    if ($hasPaymentData) {
        $submission['payment_part1'] = $step4;
        $submission['payment_part2'] = $paymentPart2;
    }
    }
    $json = json_encode($submission, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > 2000000) {
        throw new RuntimeException('Courier verification details are too large or could not be encoded.');
    }

    $insert = $conn->prepare(
        "INSERT INTO customer_payment_verification_submissions
            (submitter_user_id, existing_customer_id, status, submission_data, submitted_at)
         VALUES (?, NULLIF(?, 0), 'Pending Verification', ?, CURRENT_TIMESTAMP)"
    );
    if (!$insert) {
        throw new RuntimeException('Unable to prepare the courier verification request.');
    }
    $insert->bind_param('iis', $submitterUserId, $customerId, $json);
    if (!$insert->execute()) {
        $insert->close();
        throw new RuntimeException('Unable to save the courier verification request.');
    }
    $submissionId = (int) $insert->insert_id;
    $insert->close();

    insertCustomerPaymentVerificationHistory(
        $conn,
        $submissionId,
        null,
        'Pending Verification',
        'Courier reached its destination; customer details submitted for verification.',
        $submitterUserId
    );

    $workflow['_verification'] = [
        'submission_id' => $submissionId,
        'request_ids' => $requestIds
    ];
    $linkedWorkflowJson = json_encode($workflow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($linkedWorkflowJson === false) {
        throw new RuntimeException('Unable to link courier requests to verification.');
    }
    $link = $conn->prepare('UPDATE courier_requests SET new_customer_data = ?, customer_id = NULLIF(?, 0) WHERE id = ?');
    if (!$link) {
        throw new RuntimeException('Unable to prepare courier verification links.');
    }
    foreach ($requestIds as $requestId) {
        $link->bind_param('sii', $linkedWorkflowJson, $customerId, $requestId);
        if (!$link->execute()) {
            $link->close();
            throw new RuntimeException('Unable to link a courier request to verification.');
        }
    }
    $link->close();
    return $submissionId;
}
