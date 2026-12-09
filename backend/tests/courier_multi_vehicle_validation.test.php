<?php

require_once __DIR__ . '/../utils/courier_payment_validation.php';

function courierWorkflowTestVehicle(int $index, string $date): array
{
    $firstTransactionId = str_pad((string)(100000 + ($index * 2)), 6, '0', STR_PAD_LEFT);
    $secondTransactionId = str_pad((string)(100001 + ($index * 2)), 6, '0', STR_PAD_LEFT);

    return [
        'vehicle_no' => 'TEST-' . $index,
        'vehicle_type_id' => 1,
        'device_model_id' => 1,
        'imei_no' => str_pad((string)(100000000000000 + $index), 15, '0', STR_PAD_LEFT),
        'sim_no_1' => str_pad((string)(9000000000 + $index), 10, '0', STR_PAD_LEFT),
        'validity_id' => 1,
        'installation' => [
            'installation_person_type' => 'Direct',
            'installation_date' => $date
        ],
        'payment_part1' => [
            'total_sale_amount' => 2000,
            'transaction_id' => $firstTransactionId
        ],
        'payment_part2' => [
            'device_charge' => 2000,
            'amount_paid' => 2000,
            'transaction_entries' => [
                [
                    'transaction_type' => 'new',
                    'transaction_id' => $firstTransactionId,
                    'original_transaction_amount' => 1000,
                    'allocation_amount' => 1000,
                    'payment_mode' => 'ET Gpay',
                    'payment_date' => $date
                ],
                [
                    'transaction_type' => 'new',
                    'transaction_id' => $secondTransactionId,
                    'original_transaction_amount' => 1000,
                    'allocation_amount' => 1000,
                    'payment_mode' => 'ET Gpay',
                    'payment_date' => $date
                ]
            ]
        ]
    ];
}

function assertCourierWorkflowRejected(array $workflow, string $message): void
{
    try {
        validateCourierPaymentWorkflow($workflow, 'Customer');
    } catch (InvalidArgumentException $error) {
        return;
    }
    throw new RuntimeException($message);
}

$today = date('Y-m-d');
$assertAis140 = static function (string $model, bool $expected): void {
    if (isCourierAis140DeviceModel($model) !== $expected) {
        throw new RuntimeException('Unexpected Bharat AIS140 SIM requirement classification for ' . $model . '.');
    }
};
$assertAis140('Bharat AIS140', true);
$assertAis140('Bharat AIS 140', true);
$assertAis140('AIS140 Device', false);
$assertAis140('Bharat Tracker', false);

$oneVehicle = [
    'vehicle_count' => 1,
    'vehicles' => [courierWorkflowTestVehicle(0, $today)]
];
validateCourierPaymentWorkflow($oneVehicle, 'Customer');

$missingSim = $oneVehicle;
$missingSim['vehicles'][0]['sim_no_1'] = '';
assertCourierWorkflowRejected(
    $missingSim,
    'A missing SIM number without a verified Bharat AIS140 model should be rejected.'
);

$fiveVehicles = [
    'vehicle_count' => 5,
    'vehicles' => array_map(
        static function (int $index) use ($today): array {
            return courierWorkflowTestVehicle($index, $today);
        },
        range(0, 4)
    )
];
validateCourierPaymentWorkflow($fiveVehicles, 'Customer');

$mixedTransactions = $oneVehicle;
$mixedTransactions['vehicles'][0]['payment_part2']['transaction_entries'][0]['transaction_type'] = 'existing';
validateCourierPaymentWorkflow($mixedTransactions, 'Customer');

$partialOriginalAmount = $oneVehicle;
$partialOriginalAmount['vehicles'][0]['payment_part2']['transaction_entries'][0]['original_transaction_amount'] = 1500;
validateCourierPaymentWorkflow($partialOriginalAmount, 'Customer');

$crossVehicleReuse = [
    'vehicle_count' => 2,
    'vehicles' => [
        courierWorkflowTestVehicle(0, $today),
        courierWorkflowTestVehicle(1, $today)
    ]
];
$crossVehicleReuse['vehicles'][0]['payment_part2']['transaction_entries'][0]['original_transaction_amount'] = 2000;
$crossVehicleReuse['vehicles'][1]['payment_part2']['transaction_entries'][0]['transaction_id'] =
    $crossVehicleReuse['vehicles'][0]['payment_part2']['transaction_entries'][0]['transaction_id'];
$crossVehicleReuse['vehicles'][1]['payment_part2']['transaction_entries'][0]['transaction_type'] = 'existing';
$crossVehicleReuse['vehicles'][1]['payment_part1']['transaction_id'] =
    $crossVehicleReuse['vehicles'][0]['payment_part2']['transaction_entries'][0]['transaction_id'];
validateCourierPaymentWorkflow($crossVehicleReuse, 'Customer');

$incorrectCount = $oneVehicle;
$incorrectCount['vehicle_count'] = 2;
assertCourierWorkflowRejected($incorrectCount, 'A mismatched vehicle count should be rejected.');

$originalAmountBelowAllocation = $oneVehicle;
$originalAmountBelowAllocation['vehicles'][0]['payment_part2']['transaction_entries'][0]['original_transaction_amount'] = 999;
assertCourierWorkflowRejected($originalAmountBelowAllocation, 'A transaction allocation exceeding its original amount should be rejected.');

$overAllocated = $oneVehicle;
$overAllocated['vehicles'][0]['payment_part2']['transaction_entries'][1]['allocation_amount'] = 1500;
assertCourierWorkflowRejected($overAllocated, 'Allocations exceeding a vehicle sale amount should be rejected.');

$amountPaidMismatch = $oneVehicle;
$amountPaidMismatch['vehicles'][0]['payment_part2']['amount_paid'] = 1500;
assertCourierWorkflowRejected($amountPaidMismatch, 'Amount Paid differing from transaction allocations should be rejected.');

$duplicateTransaction = $oneVehicle;
$duplicateTransaction['vehicles'][0]['payment_part2']['transaction_entries'][1]['transaction_id'] =
    $duplicateTransaction['vehicles'][0]['payment_part2']['transaction_entries'][0]['transaction_id'];
assertCourierWorkflowRejected($duplicateTransaction, 'Duplicate transaction IDs for one vehicle should be rejected.');

echo "PASS: One- and five-vehicle Courier payment payloads validate with independent split transactions.\n";
echo "PASS: Partial initial allocations and transaction reuse across vehicles validate with one original transaction amount.\n";
echo "PASS: Mismatched vehicle counts, over-allocation, mismatched Amount Paid, and duplicate transaction IDs are rejected.\n";
