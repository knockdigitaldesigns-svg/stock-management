<?php

require_once __DIR__ . '/common.php';
require_once __DIR__ . '/../../utils/audit.php';

handlePreflight();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed.', [], [], 405);
}

$currentUser = authenticate();
requireAnyPermission(['crm_installations.assign', 'crm_installations.manage']);
$userId = (int) ($currentUser['user_id'] ?? 0);
crmClosureRequireAdminRole($userId);
$data = json_decode(file_get_contents('php://input'));
if (!is_object($data)) {
    sendResponse(false, 'Invalid request payload.', [], [], 400);
}

$closureId = filter_var($data->closure_id ?? null, FILTER_VALIDATE_INT);
$personType = trim((string) ($data->installation_person_type ?? ''));
$personId = filter_var($data->installation_person_id ?? null, FILTER_VALIDATE_INT);
$personUserId = filter_var($data->installation_person_user_id ?? null, FILTER_VALIDATE_INT);
if ($closureId === false || $closureId <= 0 || $personId === false || $personUserId === false || $personType === '') {
    sendResponse(false, 'Select a valid installation and installer account.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireInstallationAssignmentSchema($conn);
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin installation assignment update: ' . $error, [], [], 500);
}

try {
    $stmt = $conn->prepare(
        'SELECT cf.*, l.lead_name, l.assigned_user_id
         FROM crm_lead_closure_forms cf
         INNER JOIN crm_leads l ON l.id = cf.lead_id
         WHERE cf.id = ?
           AND cf.submission_status IN (\'Approved\', \'Installation In Progress\')
           AND (cf.submission_status = \'Installation In Progress\' OR cf.customer_id IS NULL)
         LIMIT 1 FOR UPDATE'
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare assigned installation lookup: ' . $conn->error);
    }
    $stmt->bind_param('i', $closureId);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Unable to load assigned installation: ' . $error);
    }
    $closure = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$closure) {
        throw new DomainException('Active installation assignment was not found.');
    }
    $assigneeChanged = $closure['installation_person_type'] !== $personType ||
        (int) $closure['installation_person_id'] !== (int) $personId ||
        (int) $closure['installation_person_user_id'] !== (int) $personUserId;
    if ($assigneeChanged && $closure['submission_status'] !== 'Approved') {
        throw new DomainException('An installation cannot be reassigned after it has started. You can still update its priority and deadline.');
    }

    if ($assigneeChanged) {
        crmClosureValidateInstaller(
            $conn,
            $personType,
            (int) $personId,
            (int) $personUserId
        );
    }

    $schedule = crmClosureNormalizeInstallationSchedule($data, $closure);
    $scheduleChanged = $schedule['priority'] !== ($closure['installation_priority'] ?? 'Medium') ||
        (string) ($schedule['due_at'] ?? '') !== (string) ($closure['installation_due_at'] ?? '');
    if (!$assigneeChanged && !$scheduleChanged) {
        if (!$conn->commit()) {
            throw new RuntimeException('Unable to commit installation assignment update: ' . $conn->error);
        }
        $conn->close();
        sendResponse(true, 'Installation assignment settings are unchanged.');
        return;
    }

    $oldSnapshot = crmClosureSnapshot($closure);
    $update = $assigneeChanged
        ? $conn->prepare(
            "UPDATE crm_lead_closure_forms
             SET installation_person_type = ?, installation_person_id = ?,
                 installation_person_user_id = ?, installation_assigned_by_user_id = ?,
                 installation_assigned_at = CURRENT_TIMESTAMP,
                 installation_priority = ?, installation_due_at = ?
             WHERE id = ? AND submission_status = 'Approved' AND customer_id IS NULL"
        )
        : $conn->prepare(
            "UPDATE crm_lead_closure_forms
             SET installation_priority = ?, installation_due_at = ?
             WHERE id = ? AND (
                 submission_status = 'Installation In Progress'
                 OR (submission_status = 'Approved' AND customer_id IS NULL)
             )"
        );
    if (!$update) {
        throw new RuntimeException('Unable to prepare installation assignment update: ' . $conn->error);
    }
    if ($assigneeChanged) {
        $priority = $schedule['priority'];
        $dueAt = $schedule['due_at'];
        $update->bind_param(
            'siiissi',
            $personType,
            $personId,
            $personUserId,
            $userId,
            $priority,
            $dueAt,
            $closureId
        );
    } else {
        $priority = $schedule['priority'];
        $dueAt = $schedule['due_at'];
        $update->bind_param('ssi', $priority, $dueAt, $closureId);
    }
    if (!$update->execute()) {
        $error = $update->error;
        $update->close();
        throw new RuntimeException('Unable to save installation assignment settings: ' . $error);
    }
    if ($update->affected_rows !== 1) {
        $update->close();
        throw new DomainException('The installation assignment changed. Refresh and try again.');
    }
    $update->close();

    $newSnapshot = $oldSnapshot;
    $newSnapshot['installation_priority'] = $schedule['priority'];
    $newSnapshot['installation_due_at'] = $schedule['due_at'];
    if ($assigneeChanged) {
        $newSnapshot['installation_person_type'] = $personType;
        $newSnapshot['installation_person_id'] = (int) $personId;
        $newSnapshot['installation_person_user_id'] = (int) $personUserId;
        $newSnapshot['installation_assigned_by_user_id'] = $userId;
        $assignedAtStmt = $conn->prepare('SELECT installation_assigned_at FROM crm_lead_closure_forms WHERE id = ?');
        if (!$assignedAtStmt) {
            throw new RuntimeException('Unable to prepare installation assignment timestamp lookup: ' . $conn->error);
        }
        $assignedAtStmt->bind_param('i', $closureId);
        if (!$assignedAtStmt->execute()) {
            $error = $assignedAtStmt->error;
            $assignedAtStmt->close();
            throw new RuntimeException('Unable to load installation assignment timestamp: ' . $error);
        }
        $newSnapshot['installation_assigned_at'] =
            $assignedAtStmt->get_result()->fetch_assoc()['installation_assigned_at'] ?? null;
        $assignedAtStmt->close();
    }
    crmClosureWriteHistory(
        $conn,
        (int) $closure['lead_id'],
        $assigneeChanged ? 'Installation Reassigned' : 'Installation Schedule Updated',
        $oldSnapshot,
        ['closure_id' => $closureId] + $newSnapshot,
        $currentUser
    );

    $newUserId = (int) $personUserId;
    $deadlineText = $schedule['due_at']
        ? (new DateTimeImmutable($schedule['due_at'], new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A')
        : 'No completion deadline set';
    crmClosureNotify(
        $conn,
        $newUserId,
        $assigneeChanged ? 'Installation assigned' : 'Installation priority/deadline updated',
        'Installation work for ' . $closure['lead_name'] .
            ($assigneeChanged ? ' has been assigned to you.' : ' priority/deadline has been updated.') .
            ' Priority: ' . $schedule['priority'] . '. Complete by: ' . $deadlineText . '.',
        'crm_installation',
        $closureId,
        $schedule['priority']
    );
    $oldUserId = (int) ($closure['installation_person_user_id'] ?? 0);
    if ($assigneeChanged && $oldUserId > 0 && $oldUserId !== $newUserId) {
        crmClosureNotify(
            $conn,
            $oldUserId,
            'Installation reassigned',
            'Installation work for ' . $closure['lead_name'] . ' has been reassigned.',
            'crm_installation',
            $closureId
        );
    }

    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit installation assignment update: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, $assigneeChanged
        ? 'Installation reassigned successfully.'
        : 'Installation priority and deadline updated successfully.');
} catch (DomainException $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 409);
} catch (Throwable $e) {
    $conn->rollback();
    $conn->close();
    sendResponse(false, $e->getMessage(), [], [], 500);
}
?>
