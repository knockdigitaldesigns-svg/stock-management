<?php
require_once __DIR__ . '/date.php';
require_once __DIR__ . '/validation.php';

function validateTechnicianFields($input, $rowNumber = null) {
    $prefix = $rowNumber !== null ? "Row {$rowNumber}: " : "";
    $errors = [];

    $technicianName = trim((string) ($input['technician_name'] ?? $input['Technician Name'] ?? ''));
    $mobileNo = (string) ($input['mobile_no'] ?? $input['Mobile No'] ?? '');
    $alternateMobileNo = (string) ($input['alternate_mobile_no'] ?? $input['Alternate Mobile No'] ?? '');
    $location = trim((string) ($input['location'] ?? $input['Location'] ?? ''));
    $deliveryAddressLine1 = trim((string) ($input['delivery_address_line1'] ?? ''));
    $deliveryAddressLine2 = trim((string) ($input['delivery_address_line2'] ?? ''));
    $deliveryCity = trim((string) ($input['delivery_city'] ?? ''));
    $deliveryDistrict = trim((string) ($input['delivery_district'] ?? ''));
    $deliveryState = trim((string) ($input['delivery_state'] ?? ''));
    $deliveryPincode = trim((string) ($input['delivery_pincode'] ?? ''));
    $installationServiceAreas = trim((string) ($input['installation_service_areas'] ?? ''));
    $enrolledDate = trim((string) ($input['enrolled_date'] ?? $input['Enrolled Date'] ?? ''));
    $notes = trim((string) ($input['notes'] ?? $input['Notes'] ?? ''));

    // 1. Technician Name
    if ($technicianName === '') {
        $errors[] = "{$prefix}Technician Name is required.";
    }

    // 2. Mobile No — must be exactly 10 digits
    if ($mobileNo === '') {
        $errors[] = "{$prefix}Mobile No is required.";
    } elseif (!preg_match('/^[0-9]{10}$/', $mobileNo)) {
        $errors[] = "{$prefix}Mobile number must contain exactly 10 digits.";
    }
    if ($alternateMobileNo !== '' && !preg_match('/^[0-9]{10}$/', $alternateMobileNo)) {
        $errors[] = "{$prefix}Alternate mobile number must contain exactly 10 digits.";
    }

    // 3. Location
    if ($location === '') {
        $errors[] = "{$prefix}Location is required.";
    }
    if ($deliveryAddressLine1 === '') {
        $errors[] = "{$prefix}Delivery Address Line 1 is required.";
    }
    if ($deliveryCity === '') {
        $errors[] = "{$prefix}Delivery City is required.";
    }
    if ($deliveryState === '') {
        $errors[] = "{$prefix}Delivery State is required.";
    }
    if ($deliveryPincode === '' || !preg_match('/^\d{6}$/', $deliveryPincode)) {
        $errors[] = "{$prefix}Delivery Pincode must contain exactly 6 digits.";
    }
    if (mb_strlen($installationServiceAreas) > 2000) {
        $errors[] = "{$prefix}Installation service areas cannot exceed 2,000 characters.";
    }

    // 4. Enrolled Date
    $isoDate = '';
    if ($enrolledDate === '') {
        $errors[] = "{$prefix}Enrolled Date is required.";
    } else {
        $parsed = parseAndNormalizeDate($enrolledDate);
        if ($parsed === false) {
            $errors[] = "{$prefix}Invalid Enrolled Date.";
        } else {
            $isoDate = $parsed;
            if (isFutureDate($isoDate)) {
                $errors[] = "{$prefix}Future dates are not allowed.";
            }
        }
    }

    return [
        'errors' => $errors,
        'data' => [
            'technician_name' => $technicianName,
            'mobile_no' => $mobileNo,
            'raw_mobile' => $mobileNo,
            'alternate_mobile_no' => $alternateMobileNo !== '' ? $alternateMobileNo : null,
            'location' => $location,
            'delivery_address_line1' => $deliveryAddressLine1,
            'delivery_address_line2' => $deliveryAddressLine2,
            'delivery_city' => $deliveryCity,
            'delivery_district' => $deliveryDistrict,
            'delivery_state' => $deliveryState,
            'delivery_pincode' => $deliveryPincode,
            'installation_service_areas' => $installationServiceAreas,
            'enrolled_date' => $isoDate,
            'notes' => $notes
        ]
    ];
}

function checkTechnicianDuplicatesInDb($conn, $technicianName, $normalizedMobile, $excludeId = null, $rowNumber = null) {
    $prefix = $rowNumber !== null ? "Row {$rowNumber}: " : "";
    $errors = [];

    if ($normalizedMobile !== '') {
        $sql = "SELECT id FROM technicians WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(mobile_no, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') = ?";
        if ($excludeId !== null) {
            $sql .= " AND id != " . (int) $excludeId;
        }
        $sql .= " LIMIT 1";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('s', $normalizedMobile);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $errors[] = "{$prefix}Mobile No already exists.";
            }
            $stmt->close();
        }
    }

    if ($technicianName !== '') {
        $sql = "SELECT id FROM technicians WHERE LOWER(TRIM(technician_name)) = LOWER(TRIM(?))";
        if ($excludeId !== null) {
            $sql .= " AND id != " . (int) $excludeId;
        }
        $sql .= " LIMIT 1";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('s', $technicianName);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $errors[] = "{$prefix}Technician Name already exists.";
            }
            $stmt->close();
        }
    }

    return $errors;
}
?>