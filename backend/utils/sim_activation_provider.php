<?php

function activateDealerSimWithProvider(string $msisdn, string $planType): void
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('SIM activation provider request failed: cURL is unavailable.');
    }

    $msisdn = trim($msisdn);
    if ($msisdn === '') {
        throw new InvalidArgumentException('SIM number is required for provider activation.');
    }
    $planType = trim($planType);
    if ($planType === '') {
        throw new InvalidArgumentException('SIM type is required for provider activation.');
    }

    $token = "Bearer 68cad4e9f7279eafef81ee3c34304b6b7419894121c7e71c2b69c9312dd5a0a4";
    $rawToken = stripos($token, 'Bearer ') === 0
        ? trim(substr($token, 7))
        : $token;
    if ($rawToken === '') {
        throw new RuntimeException('SIM_ACTIVATION_API_AUTHORIZATION is not configured.');
    }

    $requestBody = json_encode(
        ['msisdn' => $msisdn, 'plan_type' => $planType],
        JSON_UNESCAPED_SLASHES
    );
    if ($requestBody === false) {
        throw new RuntimeException('Unable to prepare SIM activation provider request.');
    }

    $curl = curl_init('https://eagletrazer.in/scary-fast/activate-api.php');
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize SIM activation provider request.');
    }
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Bearer ' . $rawToken,
        'X-API-Token: ' . $rawToken
    ];
    if (!curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $requestBody,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10
    ])) {
        $curlError = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException(
            'Unable to configure SIM activation provider request: ' . ($curlError ?: 'Unknown cURL error.')
        );
    }

    $response = curl_exec($curl);
    $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if ($response === false) {
        throw new RuntimeException('SIM activation provider request failed: ' . ($curlError ?: 'No response.'));
    }

    $decoded = json_decode((string) $response, true);
    $message = is_array($decoded) ? trim((string) ($decoded['message'] ?? '')) : '';
    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException(
            $message !== '' ? $message : ('SIM activation provider returned HTTP ' . $httpCode . '.')
        );
    }
    if (!is_array($decoded) || (string) ($decoded['status'] ?? '') !== '1') {
        throw new RuntimeException(
            $message !== '' ? $message : 'SIM activation provider returned an unsuccessful response.'
        );
    }
}
