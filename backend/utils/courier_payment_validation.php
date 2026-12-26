<?php

require_once __DIR__ . '/payment_modes.php';

function courierPaymentAmountToCents($value, string $label): int
{
    if ($value !== null && !is_string($value) && !is_int($value) && !is_float($value)) {
        throw new InvalidArgumentException($label . ' must be a non-negative amount.');
    }
    $amount = trim((string)($value ?? ''));
    if ($amount === '') {
        return 0;
    }
    if (!preg_match('/^\d+(?:\.\d*)?$/', $amount)) {
        throw new InvalidArgumentException($label . ' must be a non-negative amount.');
    }

    [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
    $whole = ltrim($whole, '0');
    $whole = $whole === '' ? '0' : $whole;
    if (strlen($whole) > 10 || (strlen($whole) === 10 && strcmp($whole, '9999999999') > 0)) {
        throw new InvalidArgumentException($label . ' exceeds the supported amount.');
    }

    $fraction = str_pad($fraction, 3, '0');
    $cents = ((int)$whole * 100) + (int)substr($fraction, 0, 2);
    if ((int)$fraction[2] >= 5) {
        $cents++;
    }
    if ($cents > 999999999999) {
        throw new InvalidArgumentException($label . ' exceeds the supported amount.');
    }

    return $cents;
}

function courierFormatInrCents(int $cents): string
{
    $rupees = (string)intdiv($cents, 100);
    if (strlen($rupees) > 3) {
        $lastThree = substr($rupees, -3);
        $prefix = substr($rupees, 0, -3);
        $groups = [];
        while (strlen($prefix) > 2) {
            array_unshift($groups, substr($prefix, -2));
            $prefix = substr($prefix, 0, -2);
        }
        array_unshift($groups, $prefix);
        $rupees = implode(',', $groups) . ',' . $lastThree;
    }

    $fraction = $cents % 100;
    return '₹' . $rupees . ($fraction > 0 ? '.' . str_pad((string)$fraction, 2, '0', STR_PAD_LEFT) : '');
}

function isCourierAis140DeviceModel(string $deviceModel): bool
{
    return stripos($deviceModel, 'bharat') !== false
        && preg_match('/ais\s*140/i', $deviceModel) === 1;
}

function isCourierAis140Device(mysqli $conn, int $deviceModelId): bool
{
    $stmt = $conn->prepare('SELECT device_type FROM device_types WHERE id = ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare courier device model lookup.');
    }
    $stmt->bind_param('i', $deviceModelId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Unable to load courier device model.');
    }
    $deviceModel = (string) ($stmt->get_result()->fetch_assoc()['device_type'] ?? '');
    $stmt->close();

    return isCourierAis140DeviceModel($deviceModel);
}

function validateCourierPaymentWorkflow(
    $requestData,
    string $recipientType,
    ?mysqli $conn = null,
    bool $allowAutoIdentifiers = false
): void
{
    if (!is_array($requestData)) {
        return;
    }

    $workflow = in_array($recipientType, ['Dealer', 'Technician'], true)
        ? ($requestData['payment_workflow'] ?? null)
        : $requestData;
    if (!is_array($workflow)) {
        return;
    }

    if (isset($workflow['vehicles']) && is_array($workflow['vehicles'])) {
        $vehicles = $workflow['vehicles'];
        $vehicleCount = filter_var(
            $workflow['vehicle_count'] ?? count($vehicles),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($vehicleCount === false || count($vehicles) !== $vehicleCount) {
            throw new InvalidArgumentException('Total Vehicle Count must match the submitted vehicle details.');
        }

        $seenNewTransactionIds = [];
        foreach ($vehicles as $vehicleIndex => $vehicle) {
            if (!is_array($vehicle)) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' details are invalid.');
            }
            $requiredFields = ['vehicle_no', 'vehicle_type_id', 'device_model_id', 'validity_id'];
            if (!$allowAutoIdentifiers) {
                $requiredFields[] = 'imei_no';
            }
            foreach ($requiredFields as $requiredField) {
                if (trim((string)($vehicle[$requiredField] ?? '')) === '') {
                    throw new InvalidArgumentException(
                        'Complete the required details for Vehicle ' . ($vehicleIndex + 1)
                        . ' (' . str_replace('_', ' ', $requiredField) . ').'
                    );
                }
            }
            $simNo1 = trim((string) ($vehicle['sim_no_1'] ?? ''));
            if ($simNo1 === '' && !$allowAutoIdentifiers) {
                $deviceModelId = (int) ($vehicle['device_model_id'] ?? 0);
                if (!$conn || $deviceModelId <= 0 || !isCourierAis140Device($conn, $deviceModelId)) {
                    throw new InvalidArgumentException('SIM No 1 is required for Vehicle ' . ($vehicleIndex + 1) . '.');
                }
            }
            foreach (['vehicle_type_id', 'device_model_id', 'validity_id'] as $idField) {
                if ((int)($vehicle[$idField] ?? 0) <= 0) {
                    throw new InvalidArgumentException('Select valid vehicle, device and SIM validity options for Vehicle ' . ($vehicleIndex + 1) . '.');
                }
            }
            if (!$allowAutoIdentifiers && !preg_match('/^\d{15}$/', trim((string)$vehicle['imei_no']))) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' IMEI must contain exactly 15 digits.');
            }
            foreach (['sim_no_1', 'sim_no_2'] as $simField) {
                $simNumber = trim((string)($vehicle[$simField] ?? ''));
                if (!$allowAutoIdentifiers && $simNumber !== '' && !preg_match('/^(?:\d{10}|\d{13})$/', $simNumber)) {
                    throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' ' . strtoupper(str_replace('_', ' ', $simField)) . ' must contain 10 or 13 digits.');
                }
            }

            $installation = $vehicle['installation'] ?? [];
            if (!is_array($installation) || trim((string)($installation['installation_date'] ?? '')) === '') {
                throw new InvalidArgumentException('Installation date is required for Vehicle ' . ($vehicleIndex + 1) . '.');
            }
            $installationType = trim((string)($installation['installation_person_type'] ?? ''));
            if ($installationType !== 'Direct' &&
                (int)($installation['installation_person_id'] ?? 0) <= 0) {
                throw new InvalidArgumentException('Select an installation person for Vehicle ' . ($vehicleIndex + 1) . '.');
            }

            $part1 = $vehicle['payment_part1'] ?? [];
            $part2 = $vehicle['payment_part2'] ?? [];
            if (!is_array($part1) || !is_array($part2)) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' payment details are invalid.');
            }
            $saleCents = courierPaymentAmountToCents(
                $part1['total_sale_amount'] ?? $part1['totalSaleAmount'] ?? '',
                'Vehicle ' . ($vehicleIndex + 1) . ' Total Sale Amount'
            );
            if ($saleCents <= 0) {
                throw new InvalidArgumentException('Total Sale Amount is required for Vehicle ' . ($vehicleIndex + 1) . '.');
            }
            $chargesCents = 0;
            foreach ([
                'device_charge' => 'deviceCharge',
                'software_charge' => 'softwareCharge',
                'technician_charge' => 'technicianCharge',
                'sim_charge' => 'simCharge',
                'courier_charge' => 'courierCharge'
            ] as $snakeField => $camelField) {
                $chargesCents += courierPaymentAmountToCents(
                    $part2[$snakeField] ?? $part2[$camelField] ?? '',
                    'Vehicle ' . ($vehicleIndex + 1) . ' ' . ucfirst(str_replace('_', ' ', $snakeField))
                );
            }
            if ($chargesCents !== $saleCents) {
                throw new InvalidArgumentException(
                    'Payment amount mismatch for Vehicle ' . ($vehicleIndex + 1) . ': Payment Part 1 Total Amount (' .
                    courierFormatInrCents($saleCents) . ') must match Payment Part 2 Total Charges (' .
                    courierFormatInrCents($chargesCents) . ').'
                );
            }

            $entries = $part2['transaction_entries'] ?? [];
            if (!is_array($entries)) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' transaction entries must be a list.');
            }
            $entryTotalCents = 0;
            $requestKeys = [];
            $transactionIds = [];
            foreach ($entries as $entryIndex => $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException('Transaction ' . ($entryIndex + 1) . ' for Vehicle ' . ($vehicleIndex + 1) . ' is invalid.');
                }
                $entryAmount = courierPaymentAmountToCents(
                    $entry['allocation_amount'] ?? $entry['amount'] ?? '',
                    'Vehicle ' . ($vehicleIndex + 1) . ' transaction allocation'
                );
                if ($entryAmount <= 0) {
                    throw new InvalidArgumentException('Transaction allocations must be greater than zero.');
                }
                $entryTotalCents += $entryAmount;
                $entryType = strtolower(trim((string)($entry['transaction_type'] ?? '')));
                $entryTransactionId = trim((string)($entry['transaction_id'] ?? ''));
                $entryMode = trim((string)($entry['payment_mode'] ?? ''));
                if ($entryMode === '') {
                    throw new InvalidArgumentException('Payment Mode is required for every transaction allocation.');
                }
                if (!in_array($entryMode, getPaymentModes(), true)) {
                    throw new InvalidArgumentException('Select a valid payment mode for every transaction allocation.');
                }
                if ($entryType === 'none') {
                    if ($entryTransactionId !== '' || $entryMode !== 'Cash') {
                        throw new InvalidArgumentException('Cash / No Transaction ID entries must use Cash mode without a transaction ID.');
                    }
                } elseif (in_array($entryType, ['new', 'existing'], true)) {
                    if (!preg_match('/^\d{6}$/', $entryTransactionId) || $entryMode === 'Cash') {
                        throw new InvalidArgumentException('Each non-cash transaction must have a six-digit ID and a payment mode.');
                    }
                    if (isset($transactionIds[$entryTransactionId])) {
                        throw new InvalidArgumentException('A transaction ID can appear only once in a vehicle payment.');
                    }
                    $transactionIds[$entryTransactionId] = true;
                    if ($entryType === 'new') {
                        $originalCents = courierPaymentAmountToCents(
                            $entry['original_transaction_amount'] ?? '',
                            'Original transaction amount'
                        );
                        if ($originalCents < $entryAmount) {
                            throw new InvalidArgumentException('A new transaction allocation cannot exceed its original amount.');
                        }
                        if (isset($seenNewTransactionIds[$entryTransactionId])) {
                            throw new InvalidArgumentException('A transaction ID can be created only once; select Existing Transaction for later allocations.');
                        }
                        $seenNewTransactionIds[$entryTransactionId] = true;
                    }
                } else {
                    throw new InvalidArgumentException('Select New Transaction, Existing Transaction, or Cash / No Transaction ID.');
                }
                $paymentDate = trim((string)($entry['payment_date'] ?? ''));
                $parsedPaymentDate = DateTime::createFromFormat('!Y-m-d', $paymentDate);
                if (!$parsedPaymentDate || $parsedPaymentDate->format('Y-m-d') !== $paymentDate
                    || $paymentDate > date('Y-m-d')) {
                    throw new InvalidArgumentException('Payment Date must be valid and no later than today.');
                }
                $requestKey = trim((string)($entry['request_key'] ?? ''));
                if ($requestKey !== '') {
                    if (isset($requestKeys[$requestKey])) {
                        throw new InvalidArgumentException('Transaction request keys must be unique within a vehicle.');
                    }
                    $requestKeys[$requestKey] = true;
                }
            }
            if ($entryTotalCents > $saleCents) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' transaction allocations exceed its payable amount.');
            }
            $amountPaidCents = courierPaymentAmountToCents(
                $part2['amount_paid'] ?? $part2['amountPaid'] ?? 0,
                'Vehicle ' . ($vehicleIndex + 1) . ' Amount Paid'
            );
            if ($amountPaidCents !== $entryTotalCents) {
                throw new InvalidArgumentException('Vehicle ' . ($vehicleIndex + 1) . ' Amount Paid must equal its transaction allocations.');
            }

            $firstEntry = $entries[0] ?? null;
            if (is_array($firstEntry) && !empty($firstEntry['transaction_id'])) {
                $part1TransactionId = trim((string)($part1['transaction_id'] ?? $part1['transactionId'] ?? ''));
                if ($part1TransactionId !== trim((string)$firstEntry['transaction_id'])) {
                    throw new InvalidArgumentException('Payment Part 1 must reference the first transaction allocation for Vehicle ' . ($vehicleIndex + 1) . '.');
                }
            }
        }
        return;
    }

    $step4 = $workflow['step4'] ?? [];
    $step5 = $workflow['step5'] ?? [];
    if (!is_array($step4) || !is_array($step5)) {
        throw new InvalidArgumentException('Courier payment details are invalid.');
    }
    $hasPaymentAmount = array_key_exists('totalSaleAmount', $step4) ||
        array_key_exists('totalAmount', $step5) ||
        array_intersect(['deviceCharge', 'softwareCharge', 'technicianCharge', 'simCharge', 'courierCharge'], array_keys($step5));
    if (!$hasPaymentAmount) {
        return;
    }

    $saleAmount = courierPaymentAmountToCents(
        $step4['totalSaleAmount'] ?? '',
        'Payment Part 1 Total Sale Amount'
    );
    $charges = 0;
    foreach ([
        'deviceCharge' => 'Device Charge',
        'softwareCharge' => 'Software Charge',
        'technicianCharge' => 'Technician Charge',
        'simCharge' => 'SIM Charge',
        'courierCharge' => 'Courier Charge'
    ] as $field => $label) {
        $charges += courierPaymentAmountToCents($step5[$field] ?? '', $label);
    }

    if ($saleAmount !== $charges) {
        throw new InvalidArgumentException(
            'Payment amount mismatch! Payment Part 1 Total Amount (' . courierFormatInrCents($saleAmount) .
            ') must match Payment Part 2 Total Charges (' . courierFormatInrCents($charges) .
            '). Please correct the amounts before saving.'
        );
    }

    $entries = $step5['transaction_entries'] ?? [];
    if (!is_array($entries)) {
        throw new InvalidArgumentException('Courier transaction entries must be a list.');
    }
    if (count($entries) === 0) {
        return;
    }
    $entryTotalCents = 0;
    $transactionIds = [];
    foreach ($entries as $entryIndex => $entry) {
        if (!is_array($entry)) {
            throw new InvalidArgumentException('Courier transaction entry is invalid.');
        }
        $entryAmount = courierPaymentAmountToCents(
            $entry['allocation_amount'] ?? $entry['amount'] ?? '',
            'Courier transaction allocation'
        );
        if ($entryAmount <= 0) {
            throw new InvalidArgumentException('Courier transaction allocations must be greater than zero.');
        }
        $entryTotalCents += $entryAmount;
        $entryType = strtolower(trim((string)($entry['transaction_type'] ?? '')));
        $entryTransactionId = trim((string)($entry['transaction_id'] ?? ''));
        $entryMode = trim((string)($entry['payment_mode'] ?? ''));
        if (!in_array($entryMode, getPaymentModes(), true)) {
            throw new InvalidArgumentException('Select a valid payment mode for every courier transaction.');
        }
        if ($entryType === 'none') {
            if ($entryTransactionId !== '' || $entryMode !== 'Cash') {
                throw new InvalidArgumentException('Cash / No Transaction ID entries must use Cash mode without a transaction ID.');
            }
        } elseif (in_array($entryType, ['new', 'existing'], true)) {
            if (!preg_match('/^\d{6}$/', $entryTransactionId) || $entryMode === 'Cash') {
                throw new InvalidArgumentException('Each non-cash courier transaction must have a six-digit ID and payment mode.');
            }
            if (isset($transactionIds[$entryTransactionId])) {
                throw new InvalidArgumentException('A transaction ID can appear only once in courier payment entries.');
            }
            $transactionIds[$entryTransactionId] = true;
            if ($entryType === 'new') {
                $originalCents = courierPaymentAmountToCents(
                    $entry['original_transaction_amount'] ?? '',
                    'Original transaction amount'
                );
                if ($originalCents < $entryAmount) {
                    throw new InvalidArgumentException('A new courier transaction allocation cannot exceed its original amount.');
                }
            }
        } else {
            throw new InvalidArgumentException('Select New Transaction, Existing Transaction, or Cash / No Transaction ID.');
        }
        $paymentDate = trim((string)($entry['payment_date'] ?? ''));
        $parsedPaymentDate = DateTime::createFromFormat('!Y-m-d', $paymentDate);
        if (!$parsedPaymentDate || $parsedPaymentDate->format('Y-m-d') !== $paymentDate
            || $paymentDate > date('Y-m-d')) {
            throw new InvalidArgumentException('Payment Date must be valid and no later than today.');
        }
    }
    $amountPaid = courierPaymentAmountToCents(
        $step5['amountPaid'] ?? 0,
        'Courier Amount Paid'
    );
    if ($entryTotalCents !== $amountPaid) {
        throw new InvalidArgumentException('Courier Amount Paid must equal its transaction allocations.');
    }
}
