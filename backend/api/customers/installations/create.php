<?php

require_once '../../../config/database.php';
require_once '../../../utils/response.php';
require_once '../../../utils/audit.php';
require_once '../../../middleware/auth.php';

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

$installationPersonType = trim(
    (string) (
        $data->installation_person_type ?? ''
    )
);

$installationPersonId = isset(
    $data->installation_person_id
)
    ? (int) $data->installation_person_id
    : 0;

$leadClosureByUserId = isset(
    $data->lead_closure_by_user_id
)
    ? (int) $data->lead_closure_by_user_id
    : 0;
$leadClosureByType = trim(
    (string) ($data->lead_closure_by_type ?? 'ET Office')
);
$leadClosureByTechnicianId = isset(
    $data->lead_closure_by_technician_id
)
    ? (int) $data->lead_closure_by_technician_id
    : 0;
if ($leadClosureByType === 'Technician') {
    $leadClosureByUserId = 0;
} else {
    $leadClosureByTechnicianId = 0;
}

$installationDate = trim(
    (string) (
        $data->installation_date ?? ''
    )
);
$persistedInstallationPersonType = $installationPersonType === 'Direct'
    ? 'Direct'
    : ($installationPersonType === 'Technician' ? 'Technician' : 'Dealer');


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

$allowedPersonTypes = [
    'Technician',
    'Onsite Dealer',
    'Offsite Dealer',
    'Direct'
];

if (
    !in_array(
        $installationPersonType,
        $allowedPersonTypes,
        true
    )
) {
    sendResponse(
        false,
        'Invalid installation person type.',
        [],
        [],
        400
    );
}

if ($installationPersonType !== 'Direct' && $installationPersonId <= 0) {
    sendResponse(
        false,
        'Installation Person is required.',
        [],
        [],
        400
    );
}

if (!in_array($leadClosureByType, ['ET Office', 'Technician'], true)) {
    sendResponse(
        false,
        'Invalid Lead Closure By type.',
        [],
        [],
        400
    );
}

if (
    ($leadClosureByType === 'ET Office' && $leadClosureByUserId <= 0) ||
    ($leadClosureByType === 'Technician' && $leadClosureByTechnicianId <= 0)
) {
    sendResponse(
        false,
        $leadClosureByType === 'Technician'
            ? 'Lead Closure By technician is required.'
            : 'Lead Closure By user is required.',
        [],
        [],
        400
    );
}

if ($installationDate === '') {
    sendResponse(
        false,
        'Installation Date is required.',
        [],
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| Date validation
|--------------------------------------------------------------------------
*/

if (
    !preg_match(
        '/^\d{4}-\d{2}-\d{2}$/',
        $installationDate
    )
) {
    sendResponse(
        false,
        'Invalid Installation Date.',
        [],
        [],
        400
    );
}

$installationDateObj =
    DateTime::createFromFormat(
        '!Y-m-d',
        $installationDate
    );

if (
    !$installationDateObj ||
    $installationDateObj->format('Y-m-d') !==
        $installationDate
) {
    sendResponse(
        false,
        'Invalid Installation Date.',
        [],
        [],
        400
    );
}

$currentDate = date('Y-m-d');

if ($installationDate > $currentDate) {
    sendResponse(
        false,
        'Future dates are not allowed.',
        [],
        [],
        400
    );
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

    $conn->begin_transaction();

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

    $vehicleLookup = $vehicleId > 0
        ? 'id = ? AND customer_id = ?'
        : 'customer_id = ? ORDER BY created_at DESC, id DESC LIMIT 1';
    $vehicleStmt = $conn->prepare(
        "SELECT id, device_id, sim_id_1, device_model_id
         FROM customer_vehicle_details
         WHERE {$vehicleLookup}
         FOR UPDATE"
    );
    if ($vehicleId > 0) {
        $vehicleStmt->bind_param('ii', $vehicleId, $customerId);
    } else {
        $vehicleStmt->bind_param('i', $customerId);
    }
    $vehicleStmt->execute();
    $vehicle = $vehicleStmt->get_result()->fetch_assoc();
    $vehicleStmt->close();
    if (!$vehicle || empty($vehicle['device_id'])) {
        throw new Exception('Device and SIM are required before saving installation details.');
    }

    if (empty($vehicle['sim_id_1'])) {
        $deviceTypeStmt = $conn->prepare(
            'SELECT device_type FROM device_types WHERE id = ? LIMIT 1'
        );
        if (!$deviceTypeStmt) {
            throw new Exception('Unable to prepare device model lookup.');
        }
        $deviceTypeId = (int) ($vehicle['device_model_id'] ?? 0);
        $deviceTypeStmt->bind_param('i', $deviceTypeId);
        if (!$deviceTypeStmt->execute()) {
            $deviceTypeStmt->close();
            throw new Exception('Unable to load the selected device model.');
        }
        $deviceType = $deviceTypeStmt->get_result()->fetch_assoc();
        $deviceTypeStmt->close();
        $primarySimOptional = $deviceType &&
            strtolower(trim((string) $deviceType['device_type'])) === 'bharat101 - ais 140';
        if (!$primarySimOptional) {
            throw new Exception('Device and SIM are required before saving installation details.');
        }
    }

    $assertNotUsedByAnotherCustomer = static function ($conn, string $assetColumn, int $assetId, string $assetLabel) use ($customerId): void {
        $stmt = $conn->prepare(
            "SELECT id FROM customer_vehicle_details WHERE {$assetColumn} = ? AND customer_id <> ? LIMIT 1 FOR UPDATE"
        );
        $stmt->bind_param('ii', $assetId, $customerId);
        $stmt->execute();
        $usedByAnotherCustomer = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($usedByAnotherCustomer) {
            throw new Exception("This {$assetLabel} is already used by another customer.");
        }
    };
    $assertNotUsedByAnotherCustomer($conn, 'device_id', (int) $vehicle['device_id'], 'Device');
    if (!empty($vehicle['sim_id_1'])) {
        $assertNotUsedByAnotherCustomer($conn, 'sim_id_1', (int) $vehicle['sim_id_1'], 'SIM');
    }

    $installationWhere = $vehicleId > 0 ? 'vehicle_id = ?' : 'customer_id = ?';
    $checkStmt = $conn->prepare(
        "SELECT
            id,
            installation_person_type,
            installation_person_id,
            lead_closure_id,
            lead_closure_by_user_id,
            lead_closure_by_type,
            lead_closure_by_technician_id,
            installation_date
         FROM customer_installations
         WHERE {$installationWhere}
         LIMIT 1
         FOR UPDATE"
    );

    if (!$checkStmt) {
        throw new Exception('Failed to prepare existing installation check.');
    }

    $checkTargetId = $vehicleId > 0 ? $vehicleId : $customerId;
    $checkStmt->bind_param('i', $checkTargetId);

    if (!$checkStmt->execute()) {
        $checkStmt->close();
        throw new Exception('Failed to check existing installation.');
    }

    $existingInstallation = $checkStmt->get_result()->fetch_assoc() ?: null;
    $checkStmt->close();
    $installationOwnerUnchanged = $existingInstallation
        && (string) $existingInstallation['installation_person_type'] === $persistedInstallationPersonType
        && (int) ($existingInstallation['installation_person_id'] ?? 0) === $installationPersonId;

    $resolveOwner = static function ($conn, string $assetColumn, int $assetId): ?array {
        $stmt = $conn->prepare(
            "SELECT owner_type, owner_id
             FROM stock_allocations
             WHERE {$assetColumn} = ?
             ORDER BY created_at DESC, id DESC
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->bind_param('i', $assetId);
        $stmt->execute();
        $owner = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if (!$owner) {
            return null;
        }
        if (!in_array(strtolower((string) $owner['owner_type']), ['dealer', 'technician'], true) || (int) $owner['owner_id'] <= 0) {
            return ['invalid' => true];
        }
        $ownerTable = strtolower((string) $owner['owner_type']) === 'dealer' ? 'dealers' : 'technicians';
        $ownerCheck = $conn->prepare("SELECT id FROM {$ownerTable} WHERE id = ? LIMIT 1");
        $ownerId = (int) $owner['owner_id'];
        $ownerCheck->bind_param('i', $ownerId);
        $ownerCheck->execute();
        $exists = $ownerCheck->get_result()->num_rows > 0;
        $ownerCheck->close();
        if (!$exists) {
            return ['invalid' => true];
        }
        if ($ownerId <= 0) {
            return null;
        }
        return [
            'type' => strtolower((string) $owner['owner_type']),
            'id' => $ownerId
        ];
    };

    $deviceOwner = $resolveOwner($conn, 'device_id', (int) $vehicle['device_id']);
    $simOwner = !empty($vehicle['sim_id_1'])
        ? $resolveOwner($conn, 'sim_id', (int) $vehicle['sim_id_1'])
        : null;
    if (
        !$installationOwnerUnchanged &&
        $installationPersonType !== 'Direct' &&
        (($deviceOwner && !empty($deviceOwner['invalid'])) || ($simOwner && !empty($simOwner['invalid'])))
    ) {
        throw new Exception(
            ($deviceOwner && !empty($deviceOwner['invalid']))
                ? 'The current Device owner relationship is invalid.'
                : 'The current SIM owner relationship is invalid.'
        );
    }
    if (
        !$installationOwnerUnchanged &&
        $deviceOwner &&
        $simOwner &&
        empty($deviceOwner['invalid']) &&
        empty($simOwner['invalid']) &&
        ($deviceOwner['type'] !== $simOwner['type'] || $deviceOwner['id'] !== $simOwner['id'])
    ) {
        throw new Exception('Device and SIM are allocated to different persons. Please use Stock Transfer to move them to the same person before installation.');
    }

    $currentOwner = $installationOwnerUnchanged
        ? null
        : ((!empty($deviceOwner['invalid']) ? null : $deviceOwner) ?? (!empty($simOwner['invalid']) ? null : $simOwner));
    $expectedType = $currentOwner && $currentOwner['type'] === 'technician'
        ? 'Technician'
        : 'Dealer';
    $expectedPersonType = $currentOwner && $expectedType === 'Dealer'
        ? (function () use ($conn, $currentOwner) {
            $stmt = $conn->prepare('SELECT installation_status FROM dealers WHERE id = ? LIMIT 1');
            $ownerId = $currentOwner['id'];
            $stmt->bind_param('i', $ownerId);
            $stmt->execute();
            $status = $stmt->get_result()->fetch_assoc()['installation_status'] ?? '';
            $stmt->close();
            return strcasecmp(trim((string) $status), 'Offsite') === 0 ? 'Offsite Dealer' : 'Onsite Dealer';
        })()
        : 'Technician';
    if (
        !$installationOwnerUnchanged &&
        $currentOwner &&
        $installationPersonType !== 'Direct' &&
        ($installationPersonId !== $currentOwner['id'] || !in_array($installationPersonType, [$expectedType, $expectedPersonType], true))
    ) {
        throw new Exception('Installation person must match the current Device or SIM owner.');
    }


    /*
    |--------------------------------------------------------------------------
    | 1. Customer validation
    |--------------------------------------------------------------------------
    */

    $customerStmt = $conn->prepare(
        'SELECT id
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
    |--------------------------------------------------------------------------
    | 2. Installation Person validation
    |--------------------------------------------------------------------------
    |
    | Technician:
    |     technicians.id
    |
    | Onsite Dealer:
    |     dealers.id + installation_status = Onsite
    |
    | Offsite Dealer:
    |     dealers.id + installation_status = Offsite
    |
    | Not Willing:
    |     rejected
    |
    |--------------------------------------------------------------------------
    */

    if ($installationPersonType === 'Direct') {
        $installationPersonId = 0;
    } elseif (
        $installationPersonType ===
        'Technician'
    ) {

        /*
         * IMPORTANT:
         * technicians table does NOT have status.
         */
        $personStmt = $conn->prepare(
            'SELECT id
             FROM technicians
             WHERE id = ?
             LIMIT 1'
        );

        if (!$personStmt) {
            throw new Exception(
                'Failed to prepare technician validation.'
            );
        }

        $personStmt->bind_param(
            'i',
            $installationPersonId
        );

        if (!$personStmt->execute()) {
            $personStmt->close();

            throw new Exception(
                'Failed to validate technician.'
            );
        }

        $personResult =
            $personStmt->get_result();

        if (
            $personResult->num_rows === 0
        ) {
            $personStmt->close();

            throw new Exception(
                'Selected technician does not exist.'
            );
        }

        $personStmt->close();

    } else {

        /*
         * Dealer validation.
         *
         * The dealers table uses installation_status,
         * NOT a generic status column.
         */
        $requiredInstallationStatus =
            $installationPersonType ===
            'Onsite Dealer'
                ? 'Onsite'
                : 'Offsite';

        $dealerStmt = $conn->prepare(
            'SELECT id,
                    installation_status
             FROM dealers
             WHERE id = ?
             LIMIT 1'
        );

        if (!$dealerStmt) {
            throw new Exception(
                'Failed to prepare dealer validation.'
            );
        }

        $dealerStmt->bind_param(
            'i',
            $installationPersonId
        );

        if (!$dealerStmt->execute()) {
            $dealerStmt->close();

            throw new Exception(
                'Failed to validate dealer.'
            );
        }

        $dealerResult =
            $dealerStmt->get_result();

        $dealer =
            $dealerResult->fetch_assoc();

        $dealerStmt->close();

        if (!$dealer) {
            throw new Exception(
                'Selected dealer does not exist.'
            );
        }

        $actualInstallationStatus =
            trim(
                (string) (
                    $dealer[
                        'installation_status'
                    ] ?? ''
                )
            );

        if (
            strcasecmp(
                $actualInstallationStatus,
                $requiredInstallationStatus
            ) !== 0
        ) {
            throw new Exception(
                $installationPersonType ===
                    'Onsite Dealer'
                    ? 'Selected dealer is not an Onsite Dealer.'
                    : 'Selected dealer is not an Offsite Dealer.'
            );
        }

    }


    /*
    |--------------------------------------------------------------------------
    | 3. Lead Closure By validation
    |--------------------------------------------------------------------------
    |
    | ET Office uses active regular users; Technician uses the technician list.
    |--------------------------------------------------------------------------
    */

    if ($leadClosureByType === 'ET Office') {
        $closureUserStmt = $conn->prepare(
            "SELECT u.id
             FROM users u
             LEFT JOIN roles r ON r.id = u.role_id
             WHERE u.id = ?
               AND LOWER(COALESCE(u.status, 'active')) = 'active'
               AND LOWER(COALESCE(r.status, 'active')) = 'active'
               AND LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(NULLIF(r.role_name, ''), u.role, '')), ' ', ''), '_', ''), '-', '')) NOT IN ('dealer', 'technician')
               AND NOT EXISTS (SELECT 1 FROM dealers d WHERE d.user_id = u.id)
               AND NOT EXISTS (SELECT 1 FROM technicians t WHERE t.user_id = u.id)
             LIMIT 1"
        );

        if (!$closureUserStmt) {
            throw new Exception(
                'Failed to prepare Lead Closure By user validation.'
            );
        }

        $closureUserStmt->bind_param(
            'i',
            $leadClosureByUserId
        );

        if (!$closureUserStmt->execute()) {
            $closureUserStmt->close();

            throw new Exception(
                'Failed to validate Lead Closure By user.'
            );
        }

        $closureUserResult =
            $closureUserStmt->get_result();

        if (
            $closureUserResult->num_rows === 0
        ) {
            $closureUserStmt->close();

            throw new Exception(
                'Selected Lead Closure By user is inactive or does not exist.'
            );
        }

        $closureUserStmt->close();
    } else {
        $closureTechnicianStmt = $conn->prepare(
            'SELECT id FROM technicians WHERE id = ? LIMIT 1'
        );
        if (!$closureTechnicianStmt) {
            throw new Exception(
                'Failed to prepare Lead Closure By technician validation.'
            );
        }
        $closureTechnicianStmt->bind_param(
            'i',
            $leadClosureByTechnicianId
        );
        if (!$closureTechnicianStmt->execute()) {
            $closureTechnicianStmt->close();
            throw new Exception(
                'Failed to validate Lead Closure By technician.'
            );
        }
        $closureTechnicianResult = $closureTechnicianStmt->get_result();
        if ($closureTechnicianResult->num_rows === 0) {
            $closureTechnicianStmt->close();
            throw new Exception(
                'Selected Lead Closure By technician does not exist.'
            );
        }
        $closureTechnicianStmt->close();
    }


    /*
    |--------------------------------------------------------------------------
    | 5. UPDATE existing installation
    |--------------------------------------------------------------------------
    */

    if ($existingInstallation) {

        $installationId =
            (int) $existingInstallation['id'];

        writeChangedFields($conn, $installationId, 'Customer Installation', $existingInstallation, [
            'installation_person_type' => $persistedInstallationPersonType,
            'installation_person_id' => $installationPersonId ?: null,
            'lead_closure_by_type' => $leadClosureByType,
            'lead_closure_by_user_id' => $leadClosureByType === 'ET Office' ? $leadClosureByUserId : null,
            'lead_closure_by_technician_id' => $leadClosureByType === 'Technician' ? $leadClosureByTechnicianId : null,
            'installation_date' => $installationDate
        ], $currentUser);

        $updateStmt = $conn->prepare(
            'UPDATE customer_installations
             SET installation_person_type = ?,
                 installation_person_id = NULLIF(?, 0),
                 lead_closure_by_type = ?,
                 lead_closure_by_user_id = NULLIF(?, 0),
                 lead_closure_by_technician_id = NULLIF(?, 0),
                 installation_date = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );

        if (!$updateStmt) {
            throw new Exception(
                'Failed to prepare installation update.'
            );
        }

        $updateStmt->bind_param(
            'sisiisi',
            $persistedInstallationPersonType,
            $installationPersonId,
            $leadClosureByType,
            $leadClosureByUserId,
            $leadClosureByTechnicianId,
            $installationDate,
            $installationId
        );

        if (!$updateStmt->execute()) {
            $updateStmt->close();

            throw new Exception(
                'Failed to update installation details.'
            );
        }

        $affectedRows =
            $updateStmt->affected_rows;

        $updateStmt->close();


        /*
        |--------------------------------------------------------------------------
        | 5b. Sync renewal record after installation update
        |--------------------------------------------------------------------------
        |
        | When installation_date changes, recalculate next_renewal_date
        | in customer_renewals based on validity_months.
        |
        | - If last_renewed_date is NULL (never renewed):
        |     next_renewal_date = new installation_date + validity_months
        |
        | - If last_renewed_date is set (already renewed):
        |     next_renewal_date stays based on last_renewed_date (no change)
        |
        | - If no renewal record exists, create one.
        |--------------------------------------------------------------------------
        */

        $renewalCheck = $vehicleId > 0 ? $conn->prepare(
            'SELECT id, last_renewed_date, validity_months
             FROM customer_renewals
             WHERE vehicle_id = ?
             LIMIT 1'
        ) : null;

        if ($renewalCheck) {
            $renewalCheck->bind_param('i', $vehicleId);
            $renewalCheck->execute();

            $renewalResult = $renewalCheck->get_result();
            $renewalRow = $renewalResult->fetch_assoc();

            $renewalCheck->close();

            if ($renewalRow) {

                /*
                 * Renewal record exists.
                 * Only recalculate if never renewed (last_renewed_date IS NULL).
                 */
                if (
                    $renewalRow['last_renewed_date'] === null ||
                    $renewalRow['last_renewed_date'] === ''
                ) {
                    $newRenewalDate = date(
                        'Y-m-d',
                        strtotime(
                            $installationDate .
                            ' +' . (int) $renewalRow['validity_months'] . ' months'
                        )
                    );

                    $renewalUpdate = $conn->prepare(
                        'UPDATE customer_renewals
                         SET installation_date = ?,
                             next_renewal_date = ?
                         WHERE id = ?'
                    );

                    if ($renewalUpdate) {
                        $renewalUpdate->bind_param(
                            'ssi',
                            $installationDate,
                            $newRenewalDate,
                            $renewalRow['id']
                        );

                        $renewalUpdate->execute();
                        $renewalUpdate->close();
                    }
                } else {

                    /*
                     * Already renewed — only update the stored installation_date
                     * but keep next_renewal_date based on last_renewed_date.
                     */
                    $renewalUpdate = $conn->prepare(
                        'UPDATE customer_renewals
                         SET installation_date = ?
                         WHERE id = ?'
                    );

                    if ($renewalUpdate) {
                        $renewalUpdate->bind_param(
                            'si',
                            $installationDate,
                            $renewalRow['id']
                        );

                        $renewalUpdate->execute();
                        $renewalUpdate->close();
                    }
                }

            } else {

                /*
                 * No renewal record exists.
                 * Create one using validity_months from customer_vehicle_details.
                 */
                $vehicleStmt = $conn->prepare(
                    'SELECT validity_months
                     FROM customer_vehicle_details
                     WHERE id = ?
                       AND customer_id = ?
                       AND validity_months > 0
                     LIMIT 1'
                );

                if ($vehicleStmt) {
                    $vehicleStmt->bind_param('ii', $vehicleId, $customerId);
                    $vehicleStmt->execute();

                    $vehicleResult = $vehicleStmt->get_result();
                    $vehicleRow = $vehicleResult->fetch_assoc();

                    $vehicleStmt->close();

                    if ($vehicleRow) {
                        $validityMonths = (int) $vehicleRow['validity_months'];

                        $nextRenewalDate = date(
                            'Y-m-d',
                            strtotime(
                                $installationDate .
                                ' +' . $validityMonths . ' months'
                            )
                        );

                        /*
                         * Get default lifecycle settings.
                         */
                        $settingsResult = $conn->query(
                            'SELECT expired_to_safe_days, safe_to_deactive_days
                             FROM renewal_settings
                             ORDER BY id DESC
                             LIMIT 1'
                        );

                        $settings = $settingsResult
                            ? $settingsResult->fetch_assoc()
                            : null;

                        $expiredToSafe = (int) ($settings['expired_to_safe_days'] ?? 0);
                        $safeToDeactive = (int) ($settings['safe_to_deactive_days'] ?? 0);

                        $renewalInsert = $conn->prepare(
                            'INSERT INTO customer_renewals (
                                customer_id,
                                vehicle_id,
                                installation_date,
                                next_renewal_date,
                                validity_months,
                                sim_status,
                                expired_to_safe_days,
                                safe_to_deactive_days
                             ) VALUES (?, ?, ?, ?, ?, \'Active\', ?, ?)'
                        );

                        if ($renewalInsert) {
                            $renewalInsert->bind_param(
                                'iissiii',
                                $customerId,
                                $vehicleId,
                                $installationDate,
                                $nextRenewalDate,
                                $validityMonths,
                                $expiredToSafe,
                                $safeToDeactive
                            );

                            $renewalInsert->execute();
                            $renewalInsert->close();
                        }
                    }
                }
            }
        }

        $conn->commit();
        $conn->close();

        sendResponse(
            true,
            $affectedRows > 0
                ? 'Installation details updated successfully.'
                : 'Installation details already up to date.',
            [
                'customer_id' =>
                    $customerId,
                'installation_id' =>
                    $installationId,
                'installation_person_type' =>
                    $persistedInstallationPersonType,
                'installation_person_id' =>
                    $installationPersonId,
                'action' =>
                    'update'
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | 6. INSERT new installation
    |--------------------------------------------------------------------------
    */

    $insertStmt = $conn->prepare(
            'INSERT INTO customer_installations (
            customer_id,
            vehicle_id,
            installation_person_type,
            installation_person_id,
            lead_closure_by_type,
            lead_closure_by_user_id,
            lead_closure_by_technician_id,
            installation_date
         ) VALUES (?, ?, ?, NULLIF(?, 0), ?, NULLIF(?, 0), NULLIF(?, 0), ?)'
    );

    if (!$insertStmt) {
        throw new Exception(
            'Failed to prepare installation insert.'
        );
    }

    $insertStmt->bind_param(
        'iisisiis',
        $customerId,
        $vehicleId,
        $persistedInstallationPersonType,
        $installationPersonId,
        $leadClosureByType,
        $leadClosureByUserId,
        $leadClosureByTechnicianId,
        $installationDate
    );

    if (!$insertStmt->execute()) {
        $insertStmt->close();

        throw new Exception(
            'Failed to create installation details.'
        );
    }

    $installationId =
        $insertStmt->insert_id;

    $insertStmt->close();

    writeCreatedFields($conn, $installationId, 'Customer Installation', [
        'customer_id' => $customerId,
        'vehicle_id' => $vehicleId ?: null,
        'installation_person_type' => $persistedInstallationPersonType,
        'installation_person_id' => $installationPersonId ?: null,
        'lead_closure_by_type' => $leadClosureByType,
        'lead_closure_by_user_id' => $leadClosureByType === 'ET Office' ? $leadClosureByUserId : null,
        'lead_closure_by_technician_id' => $leadClosureByType === 'Technician' ? $leadClosureByTechnicianId : null,
        'installation_date' => $installationDate
    ], $currentUser);


    /*
    |--------------------------------------------------------------------------
    | 6b. Auto-create renewal record for new installation
    |--------------------------------------------------------------------------
    |
    | When a new vehicle installation is created, automatically create a
    | renewal record if one does not already exist and the vehicle has
    | validity_months > 0.
    |
    | next_renewal_date = installation_date + validity_months
    |--------------------------------------------------------------------------
    */

    $renewalExists = $vehicleId > 0 ? $conn->prepare(
        'SELECT id
         FROM customer_renewals
         WHERE vehicle_id = ?
         LIMIT 1'
    ) : null;

    if ($renewalExists) {
        $renewalExists->bind_param('i', $vehicleId);
        $renewalExists->execute();

        $renewalExistsResult = $renewalExists->get_result();
        $hasRenewal = $renewalExistsResult->num_rows > 0;

        $renewalExists->close();

        if (!$hasRenewal) {

            $vehicleStmt = $conn->prepare(
                'SELECT validity_months
                 FROM customer_vehicle_details
                 WHERE id = ?
                   AND customer_id = ?
                   AND validity_months > 0
                 LIMIT 1'
            );

            if ($vehicleStmt) {
                $vehicleStmt->bind_param('ii', $vehicleId, $customerId);
                $vehicleStmt->execute();

                $vehicleResult = $vehicleStmt->get_result();
                $vehicleRow = $vehicleResult->fetch_assoc();

                $vehicleStmt->close();

                if ($vehicleRow) {
                    $validityMonths = (int) $vehicleRow['validity_months'];

                    $nextRenewalDate = date(
                        'Y-m-d',
                        strtotime(
                            $installationDate .
                            ' +' . $validityMonths . ' months'
                        )
                    );

                    $settingsResult = $conn->query(
                        'SELECT expired_to_safe_days, safe_to_deactive_days
                         FROM renewal_settings
                         ORDER BY id DESC
                         LIMIT 1'
                    );

                    $settings = $settingsResult
                        ? $settingsResult->fetch_assoc()
                        : null;

                    $expiredToSafe = (int) ($settings['expired_to_safe_days'] ?? 0);
                    $safeToDeactive = (int) ($settings['safe_to_deactive_days'] ?? 0);

                    $renewalInsert = $conn->prepare(
                        'INSERT INTO customer_renewals (
                            customer_id,
                            vehicle_id,
                            installation_date,
                            next_renewal_date,
                            validity_months,
                            sim_status,
                            expired_to_safe_days,
                            safe_to_deactive_days
                         ) VALUES (?, ?, ?, ?, ?, \'Active\', ?, ?)'
                    );

                    if ($renewalInsert) {
                        $renewalInsert->bind_param(
                            'iissiii',
                            $customerId,
                            $vehicleId,
                            $installationDate,
                            $nextRenewalDate,
                            $validityMonths,
                            $expiredToSafe,
                            $safeToDeactive
                        );

                        $renewalInsert->execute();
                        $renewalInsert->close();
                    }
                }
            }
        }
    }

    $conn->commit();
    $conn->close();

    sendResponse(
        true,
        'Installation details saved successfully.',
        [
            'customer_id' =>
                $customerId,
            'installation_id' =>
                $installationId,
            'installation_person_type' =>
                $installationPersonType,
            'installation_person_id' =>
                $installationPersonId ?: null,
            'action' =>
                'insert'
        ]
    );

} catch (Throwable $e) {

    if ($conn) {
        $conn->rollback();
        $conn->close();
    }

    error_log(
        'Customer Installation Error: ' .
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