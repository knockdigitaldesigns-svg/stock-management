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
$unassign = filter_var($data->unassign ?? false, FILTER_VALIDATE_BOOLEAN);
$personType = trim((string) ($data->installation_person_type ?? ''));
$personId = filter_var($data->installation_person_id ?? null, FILTER_VALIDATE_INT);
$personUserId = filter_var($data->installation_person_user_id ?? null, FILTER_VALIDATE_INT);
$installationNotesInput = property_exists($data, 'installation_assignment_notes')
    ? trim((string) ($data->installation_assignment_notes ?? ''))
    : null;
if ($installationNotesInput !== null && mb_strlen($installationNotesInput) > 2000) {
    sendResponse(false, 'Installation notes cannot exceed 2,000 characters.', [], [], 400);
}
if ($closureId === false || $closureId <= 0) {
    sendResponse(false, 'Select a valid installation assignment.', [], [], 400);
}
if (!$unassign && ($personId === false || $personUserId === false || $personType === '')) {
    sendResponse(false, 'Select a valid installation and installer account.', [], [], 400);
}

$conn = (new Database())->getConnection();
if (!$conn) {
    sendResponse(false, 'Database connection failed.', [], [], 500);
}
crmClosureRequireWorkflowSchema($conn);
crmClosureRequireInstallationAssignmentSchema($conn);
crmClosureRequireMultiDeviceSchema($conn);
if (!$conn->begin_transaction()) {
    $error = $conn->error;
    $conn->close();
    sendResponse(false, 'Unable to begin installation assignment update: ' . $error, [], [], 500);
}

try {
    $stmt = $conn->prepare(
        'SELECT cf.*, l.lead_name, l.mobile_no, l.assigned_user_id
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
    $installationNotes = $installationNotesInput ??
        ($closure['installation_assignment_notes'] ?? null);
    $assigneeChanged = $unassign ||
        $closure['installation_person_type'] !== $personType ||
        (int) $closure['installation_person_id'] !== (int) $personId ||
        (int) $closure['installation_person_user_id'] !== (int) $personUserId;

    if ($assigneeChanged && !$unassign) {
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
    $notesChanged = !$unassign &&
        trim((string) $installationNotes) !== trim((string) ($closure['installation_assignment_notes'] ?? ''));
    if (!$assigneeChanged && !$scheduleChanged && !$notesChanged) {
        if (!$conn->commit()) {
            throw new RuntimeException('Unable to commit installation assignment update: ' . $conn->error);
        }
        $conn->close();
        sendResponse(true, 'Installation assignment settings are unchanged.');
        return;
    }

    $oldSnapshot = crmClosureSnapshot($closure);
    $update = $unassign
        ? $conn->prepare(
            "UPDATE crm_lead_closure_forms
             SET submission_status = 'Pending Approval',
                 installation_person_type = NULL,
                 installation_person_id = NULL,
                 installation_person_user_id = NULL,
                 installation_assigned_by_user_id = NULL,
                 installation_assigned_at = NULL,
                 approved_by_user_id = NULL,
                 approved_at = NULL,
                 reviewed_by_user_id = NULL,
                 reviewed_at = NULL,
                 rejection_reason = NULL
             WHERE id = ? AND submission_status IN ('Approved', 'Installation In Progress')"
        )
        : ($assigneeChanged
            ? $conn->prepare(
            "UPDATE crm_lead_closure_forms
             SET installation_person_type = ?, installation_person_id = ?,
                 installation_person_user_id = ?, installation_assigned_by_user_id = ?,
                 installation_assigned_at = CURRENT_TIMESTAMP,
                 installation_priority = ?, installation_due_at = ?,
                 installation_assignment_notes = ?
             WHERE id = ? AND submission_status IN ('Approved', 'Installation In Progress')"
        )
            : $conn->prepare(
            "UPDATE crm_lead_closure_forms
             SET installation_priority = ?, installation_due_at = ?,
                 installation_assignment_notes = ?
             WHERE id = ? AND (
                 submission_status = 'Installation In Progress'
                 OR (submission_status = 'Approved' AND customer_id IS NULL)
             )"
        ));
    if (!$update) {
        throw new RuntimeException('Unable to prepare installation assignment update: ' . $conn->error);
    }
    if ($unassign) {
        $update->bind_param('i', $closureId);
    } elseif ($assigneeChanged) {
        $priority = $schedule['priority'];
        $dueAt = $schedule['due_at'];
        $notes = $installationNotes;
        $update->bind_param(
            'siiisssi',
            $personType,
            $personId,
            $personUserId,
            $userId,
            $priority,
            $dueAt,
            $notes,
            $closureId
        );
    } else {
        $priority = $schedule['priority'];
        $dueAt = $schedule['due_at'];
        $notes = $installationNotes;
        $update->bind_param('sssi', $priority, $dueAt, $notes, $closureId);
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
    $newSnapshot['installation_assignment_notes'] = $installationNotes;
    if ($unassign) {
        $newSnapshot['installation_person_type'] = null;
        $newSnapshot['installation_person_id'] = null;
        $newSnapshot['installation_person_user_id'] = null;
        $newSnapshot['installation_assigned_by_user_id'] = null;
        $newSnapshot['installation_assigned_at'] = null;
        $newSnapshot['submission_status'] = 'Pending Approval';
    } elseif ($assigneeChanged) {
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
        $unassign
            ? 'Installation Unassigned'
            : ($assigneeChanged
                ? 'Installation Reassigned'
                : ($notesChanged && !$scheduleChanged
                    ? 'Installation Assignment Notes Updated'
                        : 'Installation Schedule Updated')),
        $oldSnapshot,
        ['closure_id' => $closureId] + $newSnapshot,
        $currentUser
    );

    $newUserId = (int) $personUserId;
    $deadlineText = $schedule['due_at']
        ? (new DateTimeImmutable($schedule['due_at'], new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A')
        : 'No completion deadline set';
    if (!$unassign) {
        if ($assigneeChanged || $scheduleChanged) {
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
        }
        if ($notesChanged) {
            $leadFollowupUserId = (int) ($closure['assigned_user_id'] ?? 0);
            if ($leadFollowupUserId > 0) {
                $notificationMessage = 'Installation assignment notes for ' . $closure['lead_name'] . ' were updated.' .
                    "\nCustomer: " . ($closure['username'] ?: $closure['lead_name'] ?: 'Not provided') .
                    "\nCustomer No: " . ($closure['customer_number'] ?: $closure['mobile_no'] ?: 'Not provided') .
                    "\nVehicle No: " . ($closure['vehicle_number'] ?: 'Not provided') .
                    "\nNotes: " . ($installationNotes !== '' ? $installationNotes : 'Notes cleared');
                crmCreateNotification(
                    $conn,
                    $leadFollowupUserId,
                    'lead_assignment_note',
                    'Lead Assignment Notes Updated',
                    $notificationMessage,
                    'Normal',
                    'lead',
                    (int) $closure['lead_id'],
                    null,
                    (int) $closure['lead_id'],
                    !empty($closure['customer_id']) ? (int) $closure['customer_id'] : null,
                    $closureId
                );
            }
        }
    }
    if ($unassign) {
        $leadFollowupUserId = (int) ($closure['assigned_user_id'] ?? 0);
        if ($leadFollowupUserId > 0) {
            crmClosureNotify(
                $conn,
                $leadFollowupUserId,
                'Installation unassigned',
                'Installation work for ' . $closure['lead_name'] .
                    ' has been unassigned and the conversion submission is back in Pending Approval.',
                'crm_installation',
                $closureId,
                'High'
            );
        }
    }
    $oldUserId = (int) ($closure['installation_person_user_id'] ?? 0);
    if (!$unassign && $assigneeChanged && $oldUserId > 0 && $oldUserId !== $newUserId) {
        crmClosureNotify(
            $conn,
            $oldUserId,
            $unassign ? 'Installation unassigned' : 'Installation reassigned',
            'Installation work for ' . $closure['lead_name'] .
                ($unassign ? ' has been unassigned.' : ' has been reassigned.'),
            'crm_installation',
            $closureId
        );
    }

    if (!$conn->commit()) {
        throw new RuntimeException('Unable to commit installation assignment update: ' . $conn->error);
    }
    $conn->close();
    sendResponse(true, $unassign
        ? 'Installation unassigned successfully.'
        : ($assigneeChanged
            ? 'Installation reassigned successfully.'
            : 'Installation priority and deadline updated successfully.'));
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
