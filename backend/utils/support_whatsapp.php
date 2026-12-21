<?php

function supportWhatsappNormalizePhone(string $mobile): string
{
    $phone = preg_replace('/[^0-9]/', '', $mobile);
    if (strlen($phone) === 10) {
        $phone = '91' . $phone;
    }
    return strlen($phone) >= 10 ? $phone : '';
}

function supportWhatsappPostJson(string $url, string $token, array $payload): array
{
    if (!function_exists('curl_init')) {
        return ['success' => false, 'error' => 'cURL is not available.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10
    ]);
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return [
            'success' => false,
            'error' => $curlError ?: ('WATI HTTP ' . $httpCode),
            'http_code' => $httpCode,
            'response' => $response
        ];
    }
    $decoded = json_decode((string) $response, true);
    return [
        'success' => is_array($decoded) ? true : true,
        'http_code' => $httpCode,
        'response' => $decoded ?: $response
    ];
}

function sendSupportTicketWhatsapp(
    mysqli $conn,
    int $customerId,
    int $vehicleId,
    int $assignedTo,
    string $ticketId,
    string $issue,
    string $priority
): array
{
    $config = require __DIR__ . '/../config/wati.php';
    $apiUrl = rtrim((string) ($config['api_url'] ?? ''), '/');
    $token = (string) ($config['token'] ?? '');
    if ($apiUrl === '' || $token === '') {
        return ['success' => false, 'error' => 'WATI configuration is missing.'];
    }

    $customerStmt = $conn->prepare(
        'SELECT c.username, c.primary_mobile_no, cv.vehicle_no
         FROM customers c
         LEFT JOIN customer_vehicle_details cv ON cv.id = ? AND cv.customer_id = c.id
         WHERE c.id = ?
         LIMIT 1'
    );
    if (!$customerStmt) {
        return ['success' => false, 'error' => 'Unable to prepare customer WhatsApp lookup.'];
    }
    $customerStmt->bind_param('ii', $vehicleId, $customerId);
    $customerStmt->execute();
    $customer = $customerStmt->get_result()->fetch_assoc();
    $customerStmt->close();
    if (!$customer) {
        return ['success' => false, 'error' => 'Customer not found for WhatsApp notification.'];
    }

    $customerPhone = supportWhatsappNormalizePhone((string) ($customer['primary_mobile_no'] ?? ''));
    $assignedPhone = '';
    $assignedName = '';
    if ($assignedTo > 0) {
        $assignedStmt = $conn->prepare(
            'SELECT mobile_no, COALESCE(NULLIF(employee_name, \'\'), username) AS employee_name
             FROM users WHERE id = ? AND LOWER(COALESCE(status, \'active\')) = \'active\' LIMIT 1'
        );
        if ($assignedStmt) {
            $assignedStmt->bind_param('i', $assignedTo);
            $assignedStmt->execute();
            $assigned = $assignedStmt->get_result()->fetch_assoc();
            $assignedStmt->close();
            if ($assigned) {
                $assignedPhone = supportWhatsappNormalizePhone((string) ($assigned['mobile_no'] ?? ''));
                $assignedName = trim((string) ($assigned['employee_name'] ?? ''));
            }
        }
    }

    $customerName = trim((string) ($customer['username'] ?? 'Customer'));
    $vehicleNo = trim((string) ($customer['vehicle_no'] ?? ''));
    $customerText = "Support Ticket Created\nTicket: {$ticketId}\nCustomer: {$customerName}\nVehicle: " . ($vehicleNo !== '' ? $vehicleNo : '-') . "\nPriority: {$priority}\nIssue: {$issue}";
    $assignedText = "Support Ticket Assigned\nTicket: {$ticketId}\nCustomer: {$customerName}\nVehicle: " . ($vehicleNo !== '' ? $vehicleNo : '-') . "\nPriority: {$priority}\nIssue: {$issue}";

    $templateName = trim((string) ($config['support_ticket_template_name'] ?? ''));
    $results = [];

    if ($customerPhone !== '') {
        $sessionUrl = $apiUrl . '/api/v1/sendSessionMessage/' . rawurlencode($customerPhone);
        $sessionResult = supportWhatsappPostJson($sessionUrl, $token, ['body' => $customerText]);
        if (!$sessionResult['success'] && $templateName !== '') {
            $sessionResult = supportWhatsappPostJson(
                $apiUrl . '/api/ext/v3/messageTemplates/send',
                $token,
                [
                    'template_name' => $templateName,
                    'broadcast_name' => 'support-ticket-' . date('Ymd-His'),
                    'recipients' => [[
                        'target' => $customerPhone,
                        'custom_params' => [
                            ['name' => '1', 'value' => $ticketId],
                            ['name' => '2', 'value' => $customerName],
                            ['name' => '3', 'value' => $vehicleNo !== '' ? $vehicleNo : '-'],
                            ['name' => '4', 'value' => $priority]
                        ]
                    ]]
                ]
            );
        }
        $results['customer'] = $sessionResult;
    }

    if ($assignedPhone !== '') {
        $sessionUrl = $apiUrl . '/api/v1/sendSessionMessage/' . rawurlencode($assignedPhone);
        $assignedResult = supportWhatsappPostJson($sessionUrl, $token, [
            'body' => $assignedText . ($assignedName !== '' ? "\nAssigned To: {$assignedName}" : '')
        ]);
        $results['assigned'] = $assignedResult;
    }

    return [
        'success' => !empty($results) && count(array_filter($results, static fn(array $result): bool => $result['success'])) > 0,
        'results' => $results
    ];
}
