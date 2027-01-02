<?php

require_once __DIR__ . '/common.php';

handlePreflight();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

authenticate();
requirePermission('crm_rejected_vehicles.view');

sendResponse(
    false,
    'Direct conversion is no longer available. Edit the rejected vehicle in Lead Converter and resubmit it to Form Approval.',
    [],
    [],
    409
);
?>
