<?php
/**
 * Workflow Status and Approval API Handler
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();

$user = get_current_user_data();
$db = getDb();

$submissionId = !empty($_POST['submission_id']) ? (int)$_POST['submission_id'] : 0;
$action = trim($_POST['action'] ?? '');
$remarks = trim($_POST['remarks'] ?? '');

if (!$submissionId || empty($action)) {
    redirect('approvals.php?error=Missing+parameters');
}

// Fetch current submission details
$stmt = $db->prepare("SELECT s.*, d.name AS dept_name FROM department_submissions s JOIN departments d ON s.department_id = d.id WHERE s.id = :id");
$stmt->execute([':id' => $submissionId]);
$sub = $stmt->fetch();

if (!$sub) {
    redirect('approvals.php?error=Submission+not+found');
}

$newStatus = $sub['status'];

// State Machine Transitions based on Action & Role
if ($action === 'hod_endorse') {
    require_role([ROLE_HOD, ROLE_JDR, ROLE_HOA]);
    $newStatus = STATUS_HOD_APPROVED;
    $logAction = 'hod_endorsed';
} elseif ($action === 'cro_verify') {
    require_role([ROLE_CRO, ROLE_JDR, ROLE_HOA]);
    $newStatus = STATUS_CRO_VERIFIED;
    $logAction = 'cro_verified';
} elseif ($action === 'jdr_approve') {
    require_role([ROLE_JDR, ROLE_HOA]);
    $newStatus = STATUS_JDR_APPROVED;
    $logAction = 'jdr_approved';
} elseif ($action === 'request_revision') {
    require_role([ROLE_HOD, ROLE_CRO, ROLE_JDR, ROLE_HOA]);
    $newStatus = STATUS_REVISION_REQUESTED;
    $logAction = 'revision_requested';
} elseif ($action === 'hoa_publish') {
    require_role([ROLE_HOA]);
    $newStatus = STATUS_PUBLISHED;
    $logAction = 'hoa_published';
} else {
    redirect('approvals.php?error=Invalid+action');
}

// Update submission record
$stmtUp = $db->prepare("
    UPDATE department_submissions 
    SET status = :status, last_updated_at = datetime('now')
    WHERE id = :id
");
$stmtUp->execute([
    ':status' => $newStatus,
    ':id' => $submissionId
]);

// Write audit trail log
log_approval_action(
    (int)$sub['report_id'],
    (int)$sub['department_id'],
    $submissionId,
    (int)$user['id'],
    $user['role'],
    $logAction,
    $remarks ?: 'Action executed via portal'
);

redirect('approvals.php?msg=Status+updated+to+' . urlencode($newStatus));
