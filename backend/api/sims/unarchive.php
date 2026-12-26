<?php
require_once '../../config/database.php';
require_once '../../utils/response.php';
require_once '../../utils/audit.php';
require_once '../../middleware/auth.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', [], [], 405);
}

$currentUser = authenticate();
requirePermission('sims.delete');

$data = json_decode(file_get_contents('php://input'));
$id = (int) ($data->id ?? 0);
if ($id <= 0) {
    sendResponse(false, 'SIM ID is required', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed', [], [], 500);
}

$conn->begin_transaction();
try {
    $stmt = $conn->prepare('SELECT * FROM sims WHERE id = ? AND deleted_at IS NOT NULL LIMIT 1 FOR UPDATE');
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare archived SIM lookup.');
    }
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) {
        throw new RuntimeException('Unable to load archived SIM.');
    }
    $sim = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$sim) {
        throw new RuntimeException('Archived SIM not found.');
    }

    $activeStmt = $conn->prepare(
        'SELECT id FROM sims
         WHERE sim_no = ? AND deleted_at IS NULL AND id <> ?
         LIMIT 1'
    );
    if (!$activeStmt) {
        throw new RuntimeException('Unable to prepare SIM uniqueness check.');
    }
    $activeStmt->bind_param('si', $sim['sim_no'], $id);
    if (!$activeStmt->execute()) {
        throw new RuntimeException('Unable to check existing active SIM.');
    }
    $hasActiveDuplicate = $activeStmt->get_result()->num_rows > 0;
    $activeStmt->close();
    if ($hasActiveDuplicate) {
        throw new RuntimeException('An active SIM with this SIM number already exists.');
    }

    $newSim = $sim;
    $newSim['deleted_at'] = null;

    writeAuditSnapshot($conn, $id, 'SIM', 'Unarchive', $sim, $newSim, $currentUser);

    $updateStmt = $conn->prepare(
        'UPDATE sims SET deleted_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND deleted_at IS NOT NULL'
    );
    if (!$updateStmt) {
        throw new RuntimeException('Unable to prepare SIM unarchive.');
    }
    $updateStmt->bind_param('i', $id);
    if (!$updateStmt->execute() || $updateStmt->affected_rows !== 1) {
        throw new RuntimeException('Failed to unarchive SIM.');
    }
    $updateStmt->close();

    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit SIM unarchive.');
    }
    $conn->close();
    sendResponse(true, 'SIM unarchived successfully.', ['unarchived' => true]);
} catch (Throwable $error) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $error->getMessage(), [], [], 400);
}
?>
