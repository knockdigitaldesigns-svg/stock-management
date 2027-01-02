<?php

require_once __DIR__ . '/../utils/courier_customer_verification.php';
require_once __DIR__ . '/../utils/courier_payment_validation.php';

$vehicle = [
    'vehicle_record_id' => 42,
    'imei_no' => '123456789012345',
    'sim_no_1' => '9876543210'
];

$workflowWithStep2 = ['step2' => $vehicle];
if (courierReplacementWorkflowVehicleForRecord($workflowWithStep2, 42) !== $vehicle) {
    throw new RuntimeException('The replacement vehicle link should resolve from step2.');
}

$workflowAfterEdit = ['vehicles' => [$vehicle]];
if (courierReplacementWorkflowVehicleForRecord($workflowAfterEdit, 42) !== $vehicle) {
    throw new RuntimeException('The replacement vehicle link should resolve from vehicle details after an edit.');
}

if (courierReplacementWorkflowVehicleForRecord($workflowAfterEdit, 99) !== null) {
    throw new RuntimeException('A replacement vehicle link should not resolve to a different vehicle.');
}

$cashEntries = courierReplacementPaymentTransactionEntries([
    'request_key' => 'replacement-test-1',
    'replacement_amount_paid' => 100,
    'payment_mode' => 'Cash',
    'payment_date' => date('Y-m-d')
]);
if (count($cashEntries) !== 1
    || $cashEntries[0]['transaction_type'] !== 'none'
    || $cashEntries[0]['allocation_amount'] !== 100.0) {
    throw new RuntimeException('Cash replacement payments should produce a matching no-ID allocation.');
}

$nonCashEntries = courierReplacementPaymentTransactionEntries([
    'request_key' => 'replacement-test-2',
    'replacement_amount_paid' => 250,
    'payment_mode' => 'ET Gpay',
    'transaction_id' => '123456',
    'payment_date' => date('Y-m-d')
]);
if (count($nonCashEntries) !== 1
    || $nonCashEntries[0]['transaction_type'] !== 'new'
    || $nonCashEntries[0]['transaction_id'] !== '123456'
    || $nonCashEntries[0]['allocation_amount'] !== 250.0) {
    throw new RuntimeException('Non-cash replacement payments should allocate the saved transaction amount.');
}

if (courierReplacementPaymentTransactionEntries(['replacement_amount_paid' => 0]) !== []) {
    throw new RuntimeException('Unpaid replacements should not create transaction allocations.');
}

$validateReplacementPayment = static function (array $paymentEntries, float $amountPaid, string $paymentMode, string $transactionId): void {
    validateCourierPaymentWorkflow([
        'vehicle_count' => 1,
        'vehicles' => [[
            'vehicle_no' => 'TN01AB1234',
            'vehicle_type_id' => 1,
            'device_model_id' => 1,
            'validity_id' => 1,
            'sim_no_1' => '9876543210',
            'installation' => [
                'installation_person_type' => 'Direct',
                'installation_date' => date('Y-m-d')
            ],
            'payment_part1' => [
                'total_sale_amount' => 250,
                'payment_mode' => $paymentMode,
                'transaction_id' => $transactionId
            ],
            'payment_part2' => [
                'device_charge' => 250,
                'total_amount' => 250,
                'amount_paid' => $amountPaid,
                'transaction_entries' => $paymentEntries
            ]
        ]]
    ], 'Customer', null, true);
};
$validateReplacementPayment($cashEntries, 100, 'Cash', '');
$validateReplacementPayment($nonCashEntries, 250, 'ET Gpay', '123456');

$legacyReplacementWorkflow = static function (float $amountPaid, string $paymentMode, string $transactionId): array {
    return [
        'source' => 'customer_vehicle_replacement',
        'vehicles' => [[
            'vehicle_record_id' => 42,
            'vehicle_no' => 'TN01AB1234',
            'vehicle_type_id' => 1,
            'device_model_id' => 1,
            'validity_id' => 1,
            'sim_no_1' => '9876543210',
            'installation' => [
                'installation_person_type' => 'Direct',
                'installation_date' => date('Y-m-d')
            ],
            'payment_part1' => [
                'total_sale_amount' => 250,
                'payment_mode' => $paymentMode,
                'transaction_id' => $transactionId
            ],
            'payment_part2' => [
                'device_charge' => 250,
                'total_amount' => 250,
                'amount_paid' => $amountPaid,
                'payment_mode' => $paymentMode,
                'transaction_id' => $transactionId
            ]
        ]]
    ];
};
$legacyCashWorkflow = normalizeCourierReplacementWorkflowPaymentEntries(
    $legacyReplacementWorkflow(100, 'Cash', '')
);
$legacyNonCashWorkflow = normalizeCourierReplacementWorkflowPaymentEntries(
    $legacyReplacementWorkflow(250, 'ET Gpay', '123456')
);
validateCourierPaymentWorkflow($legacyCashWorkflow, 'Customer', null, true);
validateCourierPaymentWorkflow($legacyNonCashWorkflow, 'Customer', null, true);
if (count($legacyCashWorkflow['vehicles'][0]['payment_part2']['transaction_entries']) !== 1
    || count($legacyNonCashWorkflow['vehicles'][0]['payment_part2']['transaction_entries']) !== 1) {
    throw new RuntimeException('Legacy replacement workflows should be normalized before courier approval validation.');
}

echo "PASS: Replacement courier links resolve from step2 and edited vehicle details.\n";
echo "PASS: Replacement payment allocations match Cash, non-cash, and unpaid totals.\n";
echo "PASS: Legacy replacement courier workflows normalize missing allocations before approval.\n";
