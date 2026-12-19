<?php

require_once __DIR__ . '/common.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

requirePermission('customer_renewals.view');

$token = authenticate();

$payload = json_decode(
    file_get_contents('php://input'),
    true
) ?: [];

$renewalId = (int)($payload['renewal_id'] ?? 0);

if ($renewalId <= 0) {
    sendResponse(false, 'Renewal ID is required.', [], [], 400);
}


// =====================================================
// DATABASE
// =====================================================

$conn = (new Database())->getConnection();

if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}

$conn->set_charset('utf8mb4');
ensureRenewalTables($conn);
requireRenewalAssignmentAccess($conn, $renewalId, $token);


// =====================================================
// GET RENEWAL DETAILS
// =====================================================

$stmt = $conn->prepare("
    SELECT
        cr.id AS renewal_id,
        cr.customer_id,
        cr.vehicle_id,
        cr.next_renewal_date,
        cr.sim_status,

        c.username AS customer_name,
        c.primary_mobile_no AS mobile,

        cv.vehicle_no

    FROM customer_renewals cr

    INNER JOIN customers c
        ON c.id = cr.customer_id

    LEFT JOIN customer_vehicle_details cv
        ON cv.id = cr.vehicle_id
       AND cv.customer_id = cr.customer_id

    WHERE cr.id = ?

    LIMIT 1
");

if (!$stmt) {
    sendResponse(
        false,
        'Unable to prepare renewal lookup: ' . $conn->error,
        [],
        [],
        500
    );
}

$stmt->bind_param('i', $renewalId);

if (!$stmt->execute()) {
    $error = $stmt->error;
    $stmt->close();

    sendResponse(
        false,
        'Unable to load renewal details: ' . $error,
        [],
        [],
        500
    );
}

$renewal = $stmt->get_result()->fetch_assoc();

$stmt->close();


// =====================================================
// CHECK RENEWAL
// =====================================================

if (!$renewal) {
    sendResponse(
        false,
        'Renewal record not found.',
        [],
        [],
        404
    );
}


// =====================================================
// MOBILE NUMBER
// =====================================================

$mobile = trim((string)$renewal['mobile']);

if ($mobile === '') {
    sendResponse(
        false,
        'Customer WhatsApp/mobile number is empty.',
        [],
        [],
        400
    );
}


// Remove spaces, +, -, brackets, etc.
$phone = preg_replace('/[^0-9]/', '', $mobile);

// Indian 10 digit number
if (strlen($phone) === 10) {
    $phone = '91' . $phone;
}

if (strlen($phone) < 10) {
    sendResponse(
        false,
        'Invalid WhatsApp/mobile number.',
        [],
        [],
        400
    );
}


// =====================================================
// TEMPLATE VARIABLES
// =====================================================

$customerName = trim(
    (string)$renewal['customer_name']
);

$vehicleNo = trim(
    (string)$renewal['vehicle_no']
);

$renewalDate = trim(
    (string)$renewal['next_renewal_date']
);

$formattedRenewalDate = date(
    'd-M-Y',
    strtotime($renewalDate)
);


// =====================================================
// WATI CONFIG
// =====================================================

$watiConfig = require __DIR__ . '/../../config/wati.php';

$watiApiUrl = rtrim(
    $watiConfig['api_url'],
    '/'
);

$watiToken = $watiConfig['token'];


// IMPORTANT:
// Use the EXACT approved template name
// that you already successfully tested.
$watiTemplateName = 'final_renewal_reminder_msg_template';


// =====================================================
// WATI V3 PAYLOAD
// =====================================================

$watiPayload = [
    'template_name' => $watiTemplateName,

    'broadcast_name' =>
        'renewal-manual-' . date('Ymd-His'),

    'recipients' => [
        [
            'target' => $phone,

            'custom_params' => [
                [
                    'name' => '1',
                    'value' => $customerName
                ],
                [
                    'name' => '2',
                    'value' => $vehicleNo
                ],
                [
                    'name' => '3',
                    'value' => $formattedRenewalDate
                ]
            ]
        ]
    ]
];

$jsonPayload = json_encode(
    $watiPayload,
    JSON_UNESCAPED_SLASHES
);


// =====================================================
// SEND TO WATI
// =====================================================

$url =
    $watiApiUrl .
    '/api/ext/v3/messageTemplates/send';

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,

    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $watiToken,
        'Content-Type: application/json',
        'Accept: application/json'
    ],

    CURLOPT_POSTFIELDS => $jsonPayload,

    CURLOPT_TIMEOUT => 30,
    CURLOPT_CONNECTTIMEOUT => 10
]);

$response = curl_exec($ch);

$curlError = curl_error($ch);

$httpCode = curl_getinfo(
    $ch,
    CURLINFO_HTTP_CODE
);

curl_close($ch);


// =====================================================
// CURL ERROR
// =====================================================

if ($curlError) {
    sendResponse(
        false,
        'WATI connection failed.',
        [
            'error' => $curlError
        ],
        [],
        500
    );
}


// =====================================================
// WATI RESPONSE
// =====================================================

$watiResponse = json_decode(
    $response,
    true
);


// =====================================================
// SUCCESS
// =====================================================

if ($httpCode >= 200 && $httpCode < 300) {

    $messageId = null;

    if (
        isset($watiResponse['recipients'][0]['local_message_id'])
    ) {
        $messageId =
            $watiResponse['recipients'][0]['local_message_id'];
    }


    // Save manual-send record
    $notificationType = 'manual';
    $status = 'sent';

    $customerId = (int)$renewal['customer_id'];

    $vehicleId = !empty($renewal['vehicle_id'])
        ? (int)$renewal['vehicle_id']
        : null;

    $logStmt = $conn->prepare("
        INSERT INTO renewal_whatsapp_notifications (
            renewal_id,
            customer_id,
            vehicle_id,
            renewal_date,
            notification_type,
            status,
            wati_message_id,
            response,
            sent_at
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            status = VALUES(status),
            wati_message_id = VALUES(wati_message_id),
            response = VALUES(response),
            sent_at = VALUES(sent_at)
    ");

    if ($logStmt) {

        $logStmt->bind_param(
            'iiisssss',
            $renewalId,
            $customerId,
            $vehicleId,
            $renewalDate,
            $notificationType,
            $status,
            $messageId,
            $response
        );

        $logStmt->execute();
        $logStmt->close();
    }


    sendResponse(
        true,
        'WhatsApp message sent successfully.',
        [
            'renewal_id' => $renewalId,
            'customer_name' => $customerName,
            'mobile' => $phone,
            'vehicle_no' => $vehicleNo,
            'renewal_date' => $formattedRenewalDate,
            'wati_message_id' => $messageId
        ]
    );
}


// =====================================================
// FAILED
// =====================================================

sendResponse(
    false,
    'WATI failed to send WhatsApp message.',
    [
        'http_code' => $httpCode,
        'wati_response' => $watiResponse
    ],
    [],
    500
);