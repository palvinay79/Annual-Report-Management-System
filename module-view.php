<?php
/**
 * Dynamic Module Form View & Submission Handler
 * Renders active fields configured by Admin, validates inputs server-side,
 * supports Save as Draft, Final Submit, File Uploads, and Read-Only Submitted View.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_login();
$user    = get_current_user_data();
$isAdmin = is_admin();
$db      = getDb();

$moduleId  = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
$isPreview = !empty($_GET['preview']) && $isAdmin;

if (!$moduleId) {
    redirect('dashboard.php?error=No+module+selected');
}

$isJdrDeptUser = is_jdr_department(
    !empty($user['department_id']) ? (int)$user['department_id'] : null,
    $user['department_code'] ?? null,
    $user['department'] ?? null,
    $user['department_reports_to'] ?? null
);

// Standard HOD / Incharge and JDR Incharge review submissions rather than filling forms directly.
// Exception: HOD / Incharge of a department reporting directly to JDR fills & submits directly to JDR.
if ((is_jdr() || is_director() || (is_hod() && !$isJdrDeptUser)) && !$isPreview) {
    redirect('hod-reviews.php?module_id=' . $moduleId);
}

// Fetch Module (with optional parent module name for sub-modules)
$stmtMod = $db->prepare("
    SELECT m.*, pm.name AS parent_module_name, pm.icon AS parent_module_icon
    FROM modules m
    LEFT JOIN modules pm ON pm.id = m.parent_id
    WHERE m.id = :id
    LIMIT 1
");
$stmtMod->execute([':id' => $moduleId]);
$module = $stmtMod->fetch();
if (!$module) {
    redirect('dashboard.php?error=Module+not+found');
}

// Verify User Access: Admin can view any module; standard user must belong to a department assigned to this module
if (!$isAdmin) {
    if (!user_can_access_module($db, (int)$user['id'], $moduleId)) {
        redirect('dashboard.php?error=' . urlencode('You do not have access to this module. Modules are accessible only if assigned to your registered Department.'));
    }
}

// Annual Reporting Years
$currentYear = get_current_annual_year();
$allYears    = get_all_annual_years(true);

$selectedYearId = !empty($_GET['year_id']) ? (int)$_GET['year_id'] : ($currentYear ? (int)$currentYear['id'] : 0);
$selectedYear   = $selectedYearId > 0 ? get_annual_year_by_id($selectedYearId) : $currentYear;
if (!$selectedYear) {
    $selectedYear = $currentYear;
}
$selectedYearId        = $selectedYear ? (int)$selectedYear['id'] : 0;
$isCurrentYearSelected = ($selectedYear && (int)$selectedYear['is_current'] === 1);

// Map of this user's submissions across all annual years for this module (for switcher badges)
$userYearSubMap = [];
$stmtUserYears = $db->prepare("SELECT annual_year_id, status FROM form_submissions WHERE module_id = :mid AND user_id = :uid");
$stmtUserYears->execute([':mid' => $moduleId, ':uid' => $user['id']]);
foreach ($stmtUserYears->fetchAll() as $uyRow) {
    $userYearSubMap[(int)$uyRow['annual_year_id']] = $uyRow['status'];
}

// Fetch Form for this module
$stmtForm = $db->prepare("SELECT * FROM forms WHERE module_id = :mid LIMIT 1");
$stmtForm->execute([':mid' => $moduleId]);
$form = $stmtForm->fetch();

if (!$form && $isAdmin) {
    $form = get_or_create_module_form($db, $moduleId, (int)$user['id']);
}

$fields = $form ? get_form_fields($db, (int)$form['id'], true) : [];
$formIsPublished = ($form && $form['status'] === 'published');

// Fetch existing user submission for the selected Annual Year (if any)
$userSubmission = null;
$savedValues    = [];
$savedFiles     = [];

if ($form && $selectedYearId > 0) {
    $stmtSub = $db->prepare("
        SELECT fs.*,
               hod.full_name AS hod_reviewer_name,
               jdr.full_name AS jdr_reviewer_name
        FROM form_submissions fs
        LEFT JOIN users hod ON hod.id = fs.hod_reviewed_by
        LEFT JOIN users jdr ON jdr.id = fs.jdr_reviewed_by
        WHERE fs.module_id = :mid AND fs.user_id = :uid AND fs.annual_year_id = :yid
        LIMIT 1
    ");
    $stmtSub->execute([':mid' => $moduleId, ':uid' => $user['id'], ':yid' => $selectedYearId]);
    $userSubmission = $stmtSub->fetch();

    if ($userSubmission) {
        $stmtVals = $db->prepare("SELECT field_id, field_value FROM form_submission_values WHERE submission_id = :sid");
        $stmtVals->execute([':sid' => $userSubmission['id']]);
        foreach ($stmtVals->fetchAll() as $row) {
            $savedValues[(int)$row['field_id']] = $row['field_value'];
        }

        $stmtFiles = $db->prepare("SELECT * FROM form_submission_files WHERE submission_id = :sid ORDER BY id DESC");
        $stmtFiles->execute([':sid' => $userSubmission['id']]);
        foreach ($stmtFiles->fetchAll() as $frow) {
            $fid = (int)$frow['field_id'];
            if (!isset($savedFiles[$fid])) {
                $savedFiles[$fid] = $frow;
            }
        }
    }
}

$validationErrors = [];
$postedValues     = [];

// Handle Form Submission (Draft or Final Submit) — Current Annual Year ONLY
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_dynamic_form') {
    if ($isPreview) {
        redirect("module-view.php?module_id={$moduleId}&preview=1&msg=" . urlencode('Preview mode: submissions are disabled while previewing.'));
    }

    $postYearId = (int)($_POST['annual_year_id'] ?? 0);

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $validationErrors[] = 'Security session expired. Please refresh and submit again.';
    } elseif (!$currentYear) {
        $validationErrors[] = 'No active Annual Reporting Year is configured. Please contact the Administrator.';
    } elseif ($postYearId !== (int)$currentYear['id']) {
        $validationErrors[] = 'Only the current Annual Reporting Year (' . $currentYear['year_label'] . ') can be filled or edited. Previous annual reports are strictly read-only.';
    } elseif (!$form || !$formIsPublished) {
        $validationErrors[] = 'This form is not currently published for submissions.';
    } else {
        $submitMode = ($_POST['submit_mode'] ?? 'submit') === 'draft' ? 'draft' : 'submit';
        $postData   = $_POST['data'] ?? [];
        $result     = process_user_form_submission($db, $module, $form, $fields, (int)$user['id'], $submitMode, $postData, $_FILES, $postYearId);

        if ($result['ok']) {
            if ($result['status'] === 'draft' || in_array($result['status'], ['returned_by_hod', 'returned_by_jdr'], true)) {
                $successMsg = 'Your progress for Report Year ' . $currentYear['year_label'] . ' has been saved as a Draft.';
            } elseif (($result['routed_to'] ?? 'hod') === 'jdr') {
                $successMsg = 'Your report for Calendar Year ' . $currentYear['year_label'] . ' has been submitted directly to the JDR Incharge for approval!';
            } else {
                $successMsg = 'Your report for Calendar Year ' . $currentYear['year_label'] . ' has been submitted to your HOD / Incharge for review!';
            }
            redirect("module-view.php?module_id={$moduleId}&year_id={$postYearId}&msg=" . urlencode($successMsg));
        } else {
            $validationErrors = $result['errors'];
            // Preserve user's entered values so they don't lose work on validation errors
            foreach ($fields as $f) {
                $fid = (int)$f['id'];
                if (isset($postData[$fid])) {
                    $postedValues[$fid] = is_array($postData[$fid])
                        ? json_encode($postData[$fid], JSON_UNESCAPED_UNICODE)
                        : (string)$postData[$fid];
                } elseif ($f['field_type'] === 'checkbox') {
                    $postedValues[$fid] = '[]';
                }
            }
        }
    }
}

// Handle Request to Director Approval for Late Submission (Current Annual Year, Past Deadline)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_director_approval') {
    if ($isPreview) {
        redirect("module-view.php?module_id={$moduleId}&preview=1");
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $validationErrors[] = 'Security session expired. Please refresh and try again.';
    } elseif (!$currentYear || !$isCurrentYearSelected) {
        $validationErrors[] = 'Late submission requests can only be submitted for the active Annual Reporting Year.';
    } else {
        $dlCheck = is_module_locked_by_deadline($db, (int)$user['id'], $moduleId, $selectedYearId, $userSubmission ?: null);
        $reason = trim((string)($_POST['reason'] ?? ''));
        if (!$dlCheck['locked']) {
            redirect("module-view.php?module_id={$moduleId}&year_id={$selectedYearId}&msg=" . urlencode('This module is already unlocked for submission.'));
        } elseif ($dlCheck['request'] && ($dlCheck['request']['status'] ?? '') === 'pending') {
            $validationErrors[] = 'You already have a pending request awaiting Director review for this module.';
        } elseif ($reason === '') {
            $validationErrors[] = 'Please explain the reason why you missed the deadline before submitting your request to the Director.';
        } elseif (strlen($reason) > 2000) {
            $validationErrors[] = 'Reason must be under 2,000 characters.';
        } else {
            $stmtInsReq = $db->prepare("
                INSERT INTO late_submission_requests (user_id, department_id, module_id, annual_year_id, reason, status, created_at)
                VALUES (:uid, :did, :mid, :yid, :reason, 'pending', :created_at)
            ");
            $stmtInsReq->execute([
                ':uid'        => (int)$user['id'],
                ':did'        => !empty($user['department_id']) ? (int)$user['department_id'] : null,
                ':mid'        => $moduleId,
                ':yid'        => $selectedYearId,
                ':reason'     => $reason,
                ':created_at' => date('Y-m-d H:i:s'),
            ]);
            redirect("module-view.php?module_id={$moduleId}&year_id={$selectedYearId}&msg=" . urlencode('Your request has been sent to the Director for approval. You will be able to edit and submit once approved.'));
        }
    }
}

// Evaluate global submission deadline lock
$deadlineLock = (!$isPreview && $isCurrentYearSelected)
    ? is_module_locked_by_deadline($db, (int)$user['id'], $moduleId, $selectedYearId, $userSubmission ?: null)
    : ['locked' => false, 'deadline' => null, 'approved' => false, 'request' => null, 'extension_expired' => false];

// Determine whether form is read-only for this user
// Previous annual years and deadline-locked modules are strictly read-only.
$isLockedReadOnly = false;
if (!$isPreview) {
    if (!$isCurrentYearSelected) {
        $isLockedReadOnly = true;
    } elseif ($userSubmission && in_array($userSubmission['status'], ['pending_hod', 'forwarded_to_jdr', 'jdr_approved', 'submitted'], true) && (int)$userSubmission['is_editable'] === 0) {
        $isLockedReadOnly = true;
    } elseif ($deadlineLock['locked']) {
        $isLockedReadOnly = true;
    }
}

$csrfToken = get_csrf_token();
include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Bar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <a href="<?= base_url('dashboard.php') ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Back to Dashboard
                </a>
                <?php if (!empty($module['parent_module_name'])): ?>
                    <span class="text-muted fs-8">/</span>
                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                        <i class="bi bi-layers me-1"></i><?= htmlspecialchars($module['parent_module_name']) ?>
                    </span>
                <?php endif; ?>
                <?php if ($isPreview): ?>
                    <span class="badge bg-warning text-dark"><i class="bi bi-eye me-1"></i>Admin Preview Mode</span>
                <?php endif; ?>
            </div>
            <?php if (!empty($module['parent_module_name'])): ?>
                <div class="text-primary fw-semibold small mb-1">
                    <i class="bi bi-folder2-open me-1"></i><?= htmlspecialchars($module['parent_module_name']) ?>
                </div>
            <?php endif; ?>
            <h2 class="fw-bold text-dark mb-1 d-flex align-items-center">
                <i class="bi <?= htmlspecialchars($module['icon'] ?: 'bi-box-seam') ?> text-primary me-2"></i>
                <?= htmlspecialchars($module['name']) ?>
            </h2>
            <p class="text-muted mb-0"><?= htmlspecialchars($module['description'] ?? 'Fill in the requested module information below.') ?></p>
        </div>

        <?php if ($isAdmin): ?>
            <div class="d-flex gap-2 mt-3 mt-md-0">
                <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-pencil-square me-1"></i> Manage Form
                </a>
                <a href="<?= base_url('module-submissions.php?module_id=' . $moduleId) ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-inbox me-1"></i> View Submissions
                </a>
            </div>
        <?php endif; ?>
    </div>

    <!-- Annual Reporting Year Selector Banner -->
    <?php if ($selectedYear && !$isPreview): ?>
        <div class="card border-0 shadow-sm mb-4 <?= $isCurrentYearSelected ? 'border-start border-4 border-primary' : 'border-start border-4 border-secondary bg-light' ?>">
            <div class="card-body p-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="rounded-3 p-2 px-3 <?= $isCurrentYearSelected ? 'bg-primary bg-opacity-10 text-primary' : 'bg-secondary bg-opacity-10 text-secondary' ?>">
                        <i class="bi <?= $isCurrentYearSelected ? 'bi-calendar2-check-fill' : 'bi-archive-fill' ?> fs-4"></i>
                    </div>
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-bold text-dark">
                                Annual Reporting Year: <span class="text-primary"><?= htmlspecialchars($selectedYear['year_label']) ?></span>
                            </span>
                            <?php if ($isCurrentYearSelected): ?>
                                <span class="badge bg-success-subtle text-success border border-success border-opacity-25">
                                    <i class="bi bi-pencil-fill me-1"></i>Current Active Year (Editable)
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary text-white">
                                    <i class="bi bi-lock-fill me-1"></i>Previous Report &mdash; Read-Only (Uneditable)
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="text-muted small mt-1">
                            <?php if ($isCurrentYearSelected): ?>
                                You are working on the active reporting cycle (<strong><?= htmlspecialchars($selectedYear['year_label']) ?></strong>). Switch year to view previous reports.
                            <?php else: ?>
                                Previous annual reports are archived for reference only and cannot be modified.
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2">
                    <?php if (!$isCurrentYearSelected && $currentYear): ?>
                        <a href="<?= base_url('module-view.php?module_id=' . $moduleId . '&year_id=' . (int)$currentYear['id']) ?>" class="btn btn-primary btn-sm fw-semibold">
                            <i class="bi bi-arrow-return-left me-1"></i> Fill Current Year (<?= htmlspecialchars($currentYear['year_label']) ?>)
                        </a>
                    <?php endif; ?>

                    <?php if (!empty($allYears)): ?>
                        <form method="GET" action="<?= base_url('module-view.php') ?>" class="d-flex align-items-center gap-2 mb-0">
                            <input type="hidden" name="module_id" value="<?= $moduleId ?>">
                            <label for="annual-year-select" class="small fw-semibold text-muted mb-0 text-nowrap">Annual Year:</label>
                            <select name="year_id" id="annual-year-select" class="form-select form-select-sm" style="min-width: 230px;" onchange="this.form.submit()">
                                <?php foreach ($allYears as $yr): ?>
                                    <?php
                                        $yrId = (int)$yr['id'];
                                        $yrIsCur = ((int)$yr['is_current'] === 1);
                                        $yrStatus = $userYearSubMap[$yrId] ?? null;
                                        $suffix = $yrIsCur ? 'Current Year' : 'Read-Only';
                                        if ($yrStatus) {
                                            $suffix .= ' • ' . ucfirst($yrStatus);
                                        } elseif (!$yrIsCur) {
                                            $suffix .= ' • No Report';
                                        }
                                    ?>
                                    <option value="<?= $yrId ?>" <?= $yrId === $selectedYearId ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($yr['year_label']) ?> (<?= htmlspecialchars($suffix) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($validationErrors)): ?>
        <div class="alert alert-danger shadow-sm mb-4" role="alert">
            <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-2"></i>Please correct the following errors:</div>
            <ul class="mb-0 ps-3 small">
                <?php foreach ($validationErrors as $err): ?>
                    <li><?= htmlspecialchars($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($userSubmission && !$isPreview): ?>
        <?php
            $stMeta = get_submission_status_meta($userSubmission['status']);
            $subCode = format_submission_code((int)$userSubmission['id']);
        ?>
        <div class="card border-0 shadow-sm mb-4 <?= $isLockedReadOnly ? 'border-start border-4 border-success' : (in_array($userSubmission['status'], ['reopened', 'returned_by_hod', 'returned_by_jdr'], true) ? 'border-start border-4 border-warning' : 'border-start border-4 border-secondary') ?>">
            <div class="card-body p-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="badge <?= $stMeta['badge'] ?> fs-7 px-3 py-2">
                        <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                    </span>
                    <div>
                        <div class="fw-bold text-dark">
                            Submission ID: <span class="font-monospace text-primary"><?= $subCode ?></span>
                            <?php if ($selectedYear): ?>
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 ms-2">
                                    <i class="bi bi-calendar-event me-1"></i><?= htmlspecialchars($selectedYear['year_label']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="text-muted small">
                            <?php if (!empty($userSubmission['submitted_at'])): ?>
                                Submitted on <strong><?= format_datetime($userSubmission['submitted_at']) ?></strong> &bull;
                            <?php endif; ?>
                            Last updated: <strong><?= format_datetime($userSubmission['updated_at']) ?></strong>
                        </div>
                    </div>
                </div>

                <div>
                    <?php if (!$isCurrentYearSelected): ?>
                        <span class="badge bg-secondary text-white p-2">
                            <i class="bi bi-archive-fill me-1"></i>Previous Year Report &mdash; Strictly Read-Only
                        </span>
                    <?php elseif ($userSubmission['status'] === 'jdr_approved'): ?>
                        <span class="badge bg-success-subtle text-success border border-success p-2">
                            <i class="bi bi-patch-check-fill me-1"></i>Approved by JDR Incharge (Final)
                        </span>
                    <?php elseif ($userSubmission['status'] === 'returned_by_jdr'): ?>
                        <span class="badge bg-danger-subtle text-danger border border-danger p-2">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>Returned by JDR Incharge &mdash; Revise &amp; Resubmit
                        </span>
                    <?php elseif ($userSubmission['status'] === 'pending_hod' || $userSubmission['status'] === 'submitted'): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning p-2">
                            <i class="bi bi-hourglass-split me-1"></i>Submitted to HOD / Incharge &mdash; Locked Under Review
                        </span>
                    <?php elseif ($userSubmission['status'] === 'forwarded_to_jdr'): ?>
                        <span class="badge bg-primary-subtle text-primary border border-primary p-2">
                            <i class="bi bi-send-check-fill me-1"></i>With JDR Incharge for Final Approval
                        </span>
                    <?php elseif ($userSubmission['status'] === 'returned_by_hod'): ?>
                        <span class="badge bg-danger-subtle text-danger border border-danger p-2">
                            <i class="bi bi-arrow-counterclockwise me-1"></i>Returned by HOD / Incharge &mdash; Edit &amp; Resubmit
                        </span>
                    <?php elseif ($isLockedReadOnly): ?>
                        <span class="badge bg-light text-secondary border p-2">
                            <i class="bi bi-lock-fill me-1"></i>Locked (Contact Admin to reopen editing)
                        </span>
                    <?php elseif ($userSubmission['status'] === 'reopened'): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning p-2">
                            <i class="bi bi-unlock-fill me-1"></i>Reopened by Admin for Editing
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if ($userSubmission['status'] === 'returned_by_jdr' && !empty($userSubmission['jdr_remarks'])): ?>
            <div class="alert alert-danger border-danger shadow-sm mb-4">
                <div class="fw-bold mb-1">
                    <i class="bi bi-arrow-counterclockwise me-2"></i>Returned by JDR Incharge for Revision
                    <?php if (!empty($userSubmission['jdr_reviewer_name'])): ?>
                        <span class="fw-normal small">&mdash; <?= htmlspecialchars($userSubmission['jdr_reviewer_name']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($userSubmission['jdr_reviewed_at'])): ?>
                        <span class="fw-normal small text-muted">(<?= format_datetime($userSubmission['jdr_reviewed_at']) ?>)</span>
                    <?php endif; ?>
                </div>
                <div class="small text-dark bg-white rounded border p-2 px-3 mt-2">
                    <?= nl2br(htmlspecialchars($userSubmission['jdr_remarks'])) ?>
                </div>
            </div>
        <?php elseif ($userSubmission['status'] === 'jdr_approved' && !empty($userSubmission['jdr_remarks'])): ?>
            <div class="alert alert-success border-success shadow-sm mb-4">
                <div class="fw-bold mb-1">
                    <i class="bi bi-patch-check-fill me-2"></i>JDR Incharge Approval Remarks
                    <?php if (!empty($userSubmission['jdr_reviewer_name'])): ?>
                        <span class="fw-normal small">&mdash; <?= htmlspecialchars($userSubmission['jdr_reviewer_name']) ?></span>
                    <?php endif; ?>
                </div>
                <div class="small text-dark"><?= nl2br(htmlspecialchars($userSubmission['jdr_remarks'])) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($userSubmission['status'] === 'returned_by_hod' && !empty($userSubmission['hod_remarks'])): ?>
            <div class="alert alert-danger border-danger shadow-sm mb-4">
                <div class="fw-bold mb-1">
                    <i class="bi bi-arrow-counterclockwise me-2"></i>Returned by HOD / Incharge for Revision
                    <?php if (!empty($userSubmission['hod_reviewer_name'])): ?>
                        <span class="fw-normal small">&mdash; <?= htmlspecialchars($userSubmission['hod_reviewer_name']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($userSubmission['hod_reviewed_at'])): ?>
                        <span class="fw-normal small text-muted">(<?= format_datetime($userSubmission['hod_reviewed_at']) ?>)</span>
                    <?php endif; ?>
                </div>
                <div class="small text-dark bg-white rounded border p-2 px-3 mt-2">
                    <?= nl2br(htmlspecialchars($userSubmission['hod_remarks'])) ?>
                </div>
            </div>
        <?php elseif (in_array($userSubmission['status'], ['forwarded_to_jdr', 'jdr_approved'], true) && !empty($userSubmission['hod_remarks'])): ?>
            <div class="alert alert-info border-info shadow-sm mb-4">
                <div class="fw-bold mb-1">
                    <i class="bi bi-check2-all me-2"></i>HOD / Incharge Forwarding Remarks
                    <?php if (!empty($userSubmission['hod_reviewer_name'])): ?>
                        <span class="fw-normal small">&mdash; <?= htmlspecialchars($userSubmission['hod_reviewer_name']) ?></span>
                    <?php endif; ?>
                </div>
                <div class="small text-dark"><?= nl2br(htmlspecialchars($userSubmission['hod_remarks'])) ?></div>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="row justify-content-center">
        <div class="col-lg-10 col-xl-9">
            <?php if (!$isPreview && $deadlineLock['locked']): ?>
                <?php $lateReq = $deadlineLock['request'] ?? null; ?>
                <div class="card border-0 shadow-sm rounded-3 mb-4 border-start border-4 border-danger">
                    <div class="card-header bg-danger-subtle text-danger-emphasis py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="fw-bold d-flex align-items-center gap-2">
                            <i class="bi bi-lock-fill fs-5"></i>
                            <span>Module Locked &mdash; Submission Deadline Passed (<?= htmlspecialchars(format_date($deadlineLock['deadline'])) ?>)</span>
                        </div>
                        <span class="badge bg-danger text-white">Director Approval Required</span>
                    </div>
                    <div class="card-body p-4">
                        <p class="text-dark mb-3">
                            <?php if (!empty($deadlineLock['extension_expired'])): ?>
                                Your previous Director-approved extension deadline (<strong><?= htmlspecialchars(format_date($lateReq['extended_until'] ?? '')) ?></strong>) has expired. To edit or submit this module, please submit a new request to the Director with your reason.
                            <?php else: ?>
                                The report submission deadline has passed and this module form is locked for editing and submission. Please submit a <strong>Request to Director</strong> explaining why you failed to submit on time so the Director can review and enable editing.
                            <?php endif; ?>
                        </p>

                        <?php if ($lateReq && ($lateReq['status'] ?? '') === 'pending'): ?>
                            <div class="alert alert-warning border-warning mb-0">
                                <div class="fw-bold text-dark mb-1">
                                    <i class="bi bi-hourglass-split me-1"></i>Request Pending Director Review
                                </div>
                                <div class="small text-secondary mb-2">
                                    Submitted on <strong><?= htmlspecialchars(format_datetime($lateReq['created_at'] ?? '')) ?></strong>. Editing will unlock automatically once the Director approves your request.
                                </div>
                                <div class="p-2 px-3 bg-white rounded border small text-dark">
                                    <span class="text-muted fw-semibold">Your Reason:</span> <?= nl2br(htmlspecialchars($lateReq['reason'] ?? '')) ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <?php if ($lateReq && ($lateReq['status'] ?? '') === 'rejected'): ?>
                                <div class="alert alert-danger border-danger mb-3">
                                    <div class="fw-bold mb-1">
                                        <i class="bi bi-x-circle-fill me-1"></i>Previous Request Rejected by Director
                                        <?php if (!empty($lateReq['reviewed_at'])): ?>
                                            <span class="fw-normal small text-muted">(<?= htmlspecialchars(format_datetime($lateReq['reviewed_at'])) ?>)</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (!empty($lateReq['director_remarks'])): ?>
                                        <div class="small text-dark bg-white rounded border p-2 px-3 mt-1">
                                            <strong>Director Remarks:</strong> <?= nl2br(htmlspecialchars($lateReq['director_remarks'])) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <form action="<?= base_url('module-view.php?module_id=' . $moduleId . ($selectedYearId ? '&year_id=' . $selectedYearId : '')) ?>" method="POST">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="request_director_approval">
                                <div class="mb-3">
                                    <label for="director-request-reason" class="form-label fw-semibold text-dark">
                                        Reason for Late Submission <span class="text-danger">*</span>
                                    </label>
                                    <textarea class="form-control" id="director-request-reason" name="reason" rows="3" maxlength="2000" required placeholder="Explain why you could not complete or submit this module report before the deadline..."></textarea>
                                    <div class="form-text">Your request and reason will be sent directly to the Director for approval to enable editing.</div>
                                </div>
                                <button type="submit" class="btn btn-danger fw-semibold px-4">
                                    <i class="bi bi-send-fill me-1"></i> Request Director Approval to Enable Edit
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php elseif (!$isPreview && !empty($deadlineLock['approved'])): ?>
                <?php $appReq = $deadlineLock['request'] ?? null; ?>
                <div class="alert alert-success border-success shadow-sm mb-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="fw-bold">
                            <i class="bi bi-unlock-fill me-2"></i>Director Approved Late Submission &mdash; Editing Enabled
                        </div>
                        <?php if (!empty($appReq['extended_until'])): ?>
                            <span class="badge bg-success text-white">Extended Until: <?= htmlspecialchars(format_date($appReq['extended_until'])) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="small text-dark mt-1">
                        The Director has approved your request to submit past the deadline (<?= htmlspecialchars(format_date($deadlineLock['deadline'])) ?>).
                        <?php if (!empty($appReq['director_remarks'])): ?>
                            <div class="mt-1 p-2 bg-white rounded border"><strong>Director Remarks:</strong> <?= nl2br(htmlspecialchars($appReq['director_remarks'])) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!$isPreview && !$isCurrentYearSelected && !$userSubmission): ?>
                <!-- ================= PREVIOUS YEAR WITH NO SUBMISSION (READ-ONLY EMPTY STATE) ================= -->
                <div class="card border-0 shadow-sm rounded-3 text-center py-5">
                    <div class="card-body p-4">
                        <i class="bi bi-archive fs-1 text-secondary opacity-50 d-block mb-3"></i>
                        <h5 class="fw-bold text-dark">No Report Submitted for <?= htmlspecialchars($selectedYear['year_label'] ?? 'Selected Year') ?></h5>
                        <p class="text-muted mb-3">
                            You did not submit a report for <strong><?= htmlspecialchars($module['name']) ?></strong> during Annual Year <strong><?= htmlspecialchars($selectedYear['year_label'] ?? '') ?></strong>.
                            <br>Previous annual reporting cycles are closed and cannot be filled or edited.
                        </p>
                        <?php if ($currentYear): ?>
                            <a href="<?= base_url('module-view.php?module_id=' . $moduleId . '&year_id=' . (int)$currentYear['id']) ?>" class="btn btn-primary btn-sm fw-semibold">
                                <i class="bi bi-pencil-square me-1"></i> Switch to Current Year (<?= htmlspecialchars($currentYear['year_label']) ?>)
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif (!$form || (!$formIsPublished && !$isPreview && !$userSubmission) || empty($fields)): ?>
                <div class="card border-0 shadow-sm rounded-3 text-center py-5">
                    <div class="card-body p-4">
                        <i class="bi bi-ui-checks fs-1 text-secondary opacity-50 d-block mb-3"></i>
                        <?php if (!$form || empty($fields)): ?>
                            <h5 class="fw-bold text-dark">No Form Configured Yet</h5>
                            <p class="text-muted mb-3">The Administrator has not added fields to this module's form yet.</p>
                        <?php else: ?>
                            <h5 class="fw-bold text-dark">Form Not Yet Published</h5>
                            <p class="text-muted mb-3">The form for this module is currently in Draft status and has not been published for submissions yet.</p>
                        <?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-primary btn-sm">
                                <i class="bi bi-pencil-square me-1"></i> Open Manage Form (Builder)
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($isLockedReadOnly): ?>
                <!-- ================= READ-ONLY SUBMITTED / PREVIOUS YEAR / DEADLINE-LOCKED RESPONSE VIEW ================= -->
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <div class="d-flex align-items-center gap-2">
                                <h5 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($form['title']) ?></h5>
                                <?php if ($selectedYear): ?>
                                    <span class="badge <?= $isCurrentYearSelected ? 'bg-primary-subtle text-primary' : 'bg-secondary text-white' ?>">
                                        <?= htmlspecialchars($selectedYear['year_label']) ?><?= !$isCurrentYearSelected ? ' (Read-Only)' : '' ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($form['description'])): ?>
                                <small class="text-muted"><?= htmlspecialchars($form['description']) ?></small>
                            <?php endif; ?>
                        </div>
                        <?php if ($userSubmission): ?>
                            <a href="<?= base_url('export-docx.php?submission_id=' . $userSubmission['id']) ?>" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-file-earmark-word-fill me-1"></i> Download My Copy (DOCX)
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-4 p-md-5">
                        <?php foreach ($fields as $f): ?>
                            <?php
                                $fid = (int)$f['id'];
                                $ftype = $f['field_type'];
                                $val = $savedValues[$fid] ?? null;
                                $fileRow = $savedFiles[$fid] ?? null;
                            ?>
                            <?php if ($ftype === 'heading'): ?>
                                <h3 class="rendered-heading"><?= htmlspecialchars($f['field_label']) ?></h3>
                            <?php elseif ($ftype === 'instructions'): ?>
                                <div class="rendered-subheading">
                                    <i class="bi bi-info-circle me-1 text-primary"></i>
                                    <?= nl2br(htmlspecialchars($f['field_label'])) ?>
                                </div>
                            <?php else: ?>
                                <div class="mb-4 p-3 bg-light rounded-3 border">
                                    <div class="fw-bold text-dark mb-1"><?= htmlspecialchars($f['field_label']) ?></div>
                                    <?php if (!empty($f['help_text'])): ?>
                                        <div class="text-muted fs-8 mb-2"><?= htmlspecialchars($f['help_text']) ?></div>
                                    <?php endif; ?>

                                    <div class="mt-2">
                                        <?php if ($ftype === 'richtext'): ?>
                                            <div class="p-3 bg-white rounded border rich-content-display">
                                                <?= trim((string)$val) !== '' ? sanitize_rich_html($val) : '<span class="text-muted fst-italic">No response provided</span>' ?>
                                            </div>
                                        <?php elseif ($ftype === 'file' || $ftype === 'image'): ?>
                                            <?php if ($fileRow): ?>
                                                <?php $isImgRow = is_image_file_row($fileRow); ?>
                                                <?php if ($isImgRow): ?>
                                                    <div class="mb-2">
                                                        <a href="<?= base_url('download-file.php?id=' . $fileRow['id'] . '&inline=1') ?>" target="_blank">
                                                            <img src="<?= base_url('download-file.php?id=' . $fileRow['id'] . '&inline=1') ?>"
                                                                 alt="<?= htmlspecialchars($fileRow['original_name']) ?>"
                                                                 class="img-fluid rounded border"
                                                                 style="max-height: 260px; object-fit: contain; background: #fff;">
                                                        </a>
                                                    </div>
                                                <?php endif; ?>
                                                <a href="<?= base_url('download-file.php?id=' . $fileRow['id']) ?>" class="btn btn-sm btn-outline-primary bg-white">
                                                    <i class="bi bi-download me-1"></i>
                                                    <?= htmlspecialchars($fileRow['original_name']) ?>
                                                    <span class="text-muted ms-1">(<?= format_file_size((int)$fileRow['file_size']) ?>)</span>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted fst-italic"><?= $ftype === 'image' ? 'No image uploaded' : 'No file uploaded' ?></span>
                                            <?php endif; ?>
                                        <?php elseif ($ftype === 'checkbox'): ?>
                                            <?php
                                                $arr = json_decode((string)$val, true);
                                                if (is_array($arr) && !empty($arr)):
                                            ?>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <?php foreach ($arr as $item): ?>
                                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                                            <i class="bi bi-check2 me-1"></i><?= htmlspecialchars($item) ?>
                                                        </span>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted fst-italic">None selected</span>
                                            <?php endif; ?>
                                        <?php elseif ($ftype === 'table'): ?>
                                            <?= render_table_submission_html($f, $val) ?>
                                        <?php else: ?>
                                            <div class="text-dark fw-medium bg-white p-2 px-3 rounded border">
                                                <?= trim((string)$val) !== '' ? nl2br(htmlspecialchars((string)$val)) : '<span class="text-muted fst-italic">—</span>' ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>

            <?php else: ?>
                <!-- ================= INTERACTIVE DYNAMIC FORM ================= -->
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h5 class="fw-bold mb-0 text-dark">
                                    <i class="bi bi-ui-checks text-primary me-2"></i><?= htmlspecialchars($form['title']) ?>
                                </h5>
                                <?php if ($selectedYear): ?>
                                    <span class="badge bg-primary text-white">
                                        <i class="bi bi-calendar2-check me-1"></i>Annual Year <?= htmlspecialchars($selectedYear['year_label']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($form['description'])): ?>
                                <small class="text-muted"><?= htmlspecialchars($form['description']) ?></small>
                            <?php endif; ?>
                        </div>
                        <span class="badge bg-light text-secondary border">
                            <span class="text-danger">*</span> Indicates required field
                        </span>
                    </div>

                    <div class="card-body p-4 p-md-5">
                        <form action="<?= base_url('module-view.php?module_id=' . $moduleId . ($selectedYearId ? '&year_id=' . $selectedYearId : '') . ($isPreview ? '&preview=1' : '')) ?>"
                              method="POST"
                              enctype="multipart/form-data"
                              id="dynamic-submission-form">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="submit_dynamic_form">
                            <input type="hidden" name="annual_year_id" value="<?= (int)$selectedYearId ?>">
                            <input type="hidden" name="submit_mode" id="submit-mode-input" value="submit">

                            <?php foreach ($fields as $f): ?>
                                <?php
                                    $fid        = (int)$f['id'];
                                    $ftype      = $f['field_type'];
                                    $isRequired = ((int)$f['is_required'] === 1);
                                    $opts       = parse_field_options($f['options'] ?? '');

                                    // Determine field value priority: posted on validation failure -> saved DB value -> field default_value
                                    if (array_key_exists($fid, $postedValues)) {
                                        $val = $postedValues[$fid];
                                    } elseif (array_key_exists($fid, $savedValues)) {
                                        $val = $savedValues[$fid];
                                    } else {
                                        $val = $f['default_value'] ?? '';
                                    }
                                    $fileRow = $savedFiles[$fid] ?? null;
                                ?>

                                <?php if ($ftype === 'heading'): ?>
                                    <h3 class="rendered-heading"><?= htmlspecialchars($f['field_label']) ?></h3>

                                <?php elseif ($ftype === 'instructions'): ?>
                                    <div class="rendered-subheading">
                                        <i class="bi bi-info-circle me-1 text-primary"></i>
                                        <?= nl2br(htmlspecialchars($f['field_label'])) ?>
                                    </div>

                                <?php elseif ($ftype === 'richtext'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <textarea class="form-control tinymce-editor <?= $isRequired ? 'rich-required' : '' ?>"
                                                  name="data[<?= $fid ?>]"
                                                  rows="8"><?= htmlspecialchars((string)$val) ?></textarea>
                                        <div class="form-text text-muted">
                                            <i class="bi bi-image me-1 text-primary"></i>Click the <strong>Image</strong> icon in the toolbar (or drag &amp; drop) to attach photos (JPG, PNG, GIF, WEBP up to 5 MB).
                                            <?php if (!empty($f['help_text'])): ?>
                                                &bull; <?= htmlspecialchars($f['help_text']) ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                <?php elseif ($ftype === 'table'): ?>
                                    <?php
                                        $tblCfg = parse_table_config($f['options'] ?? '');
                                        $tblCols = $tblCfg['columns'];
                                        $tblRows = parse_table_rows_value($val, $tblCols);
                                        $starterCount = max(1, (int)($tblCfg['default_rows'] ?? 3));
                                        while (count($tblRows) < $starterCount) {
                                            $emptyRow = [];
                                            foreach ($tblCols as $c) {
                                                $emptyRow[$c['key']] = '';
                                            }
                                            $tblRows[] = $emptyRow;
                                        }
                                        $showSerial = !empty($tblCfg['show_serial']);
                                        $allowAddRows = !empty($tblCfg['allow_add_rows']);
                                        $renderTableCellInput = static function (int $fid, string $rowIdx, array $col, string $cellVal, bool $disabled): string {
                                            $ck = $col['key'];
                                            $nameAttr = 'data[' . $fid . '][' . $rowIdx . '][' . $ck . ']';
                                            $disAttr = $disabled ? ' disabled' : '';
                                            $reqAttr = !empty($col['required']) ? ' data-col-required="1" data-col-label="' . htmlspecialchars($col['label'], ENT_QUOTES) . '"' : '';
                                            $ctype = $col['type'];
                                            $ph = htmlspecialchars($col['label'], ENT_QUOTES);
                                            if ($ctype === 'textarea') {
                                                return '<textarea class="form-control form-control-sm" rows="2" name="' . htmlspecialchars($nameAttr) . '" placeholder="' . $ph . '"' . $reqAttr . $disAttr . '>' . htmlspecialchars($cellVal) . '</textarea>';
                                            }
                                            if ($ctype === 'select') {
                                                $s = '<select class="form-select form-select-sm" name="' . htmlspecialchars($nameAttr) . '"' . $reqAttr . $disAttr . '>';
                                                $s .= '<option value="">-- Select --</option>';
                                                foreach ($col['options'] as $opt) {
                                                    $sel = ($cellVal === $opt) ? ' selected' : '';
                                                    $s .= '<option value="' . htmlspecialchars($opt, ENT_QUOTES) . '"' . $sel . '>' . htmlspecialchars($opt) . '</option>';
                                                }
                                                $s .= '</select>';
                                                return $s;
                                            }
                                            $inputType = in_array($ctype, ['number', 'date', 'email'], true) ? $ctype : 'text';
                                            $stepAttr = ($inputType === 'number') ? ' step="any"' : '';
                                            return '<input type="' . $inputType . '"' . $stepAttr . ' class="form-control form-control-sm" name="' . htmlspecialchars($nameAttr) . '" value="' . htmlspecialchars($cellVal, ENT_QUOTES) . '" placeholder="' . $ph . '"' . $reqAttr . $disAttr . '>';
                                        };
                                    ?>
                                    <div class="mb-4 js-data-table-field <?= $isRequired ? 'data-table-required' : '' ?>"
                                         data-field-id="<?= $fid ?>"
                                         data-field-label="<?= htmlspecialchars($f['field_label'], ENT_QUOTES) ?>"
                                         data-next-index="<?= count($tblRows) ?>"
                                         data-show-serial="<?= $showSerial ? '1' : '0' ?>">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                            <label class="form-label fw-semibold text-dark mb-0">
                                                <?= htmlspecialchars($f['field_label']) ?>
                                                <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                            </label>
                                            <span class="badge bg-light text-secondary border fs-9">
                                                <i class="bi bi-table me-1"></i><?= count($tblCols) ?> Column<?= count($tblCols) === 1 ? '' : 's' ?>
                                            </span>
                                        </div>

                                        <?php if (empty($tblCols)): ?>
                                            <div class="alert alert-warning small mb-0">No columns have been configured for this table yet.</div>
                                        <?php else: ?>
                                            <div class="arms-data-table-wrap">
                                                <div class="table-responsive">
                                                    <table class="table table-bordered table-sm arms-data-table arms-data-table-input align-middle">
                                                        <thead>
                                                            <tr>
                                                                <?php if ($showSerial): ?>
                                                                    <th class="text-center col-serial">#</th>
                                                                <?php endif; ?>
                                                                <?php foreach ($tblCols as $col): ?>
                                                                    <th>
                                                                        <?= htmlspecialchars($col['label']) ?>
                                                                        <?php if (!empty($col['required'])): ?><span class="text-danger ms-1">*</span><?php endif; ?>
                                                                    </th>
                                                                <?php endforeach; ?>
                                                                <?php if ($allowAddRows): ?>
                                                                    <th class="text-center col-action" aria-label="Actions"></th>
                                                                <?php endif; ?>
                                                            </tr>
                                                        </thead>
                                                        <tbody class="js-data-table-body">
                                                            <?php foreach ($tblRows as $rIdx => $rowMap): ?>
                                                                <tr class="js-data-table-row">
                                                                    <?php if ($showSerial): ?>
                                                                        <td class="text-center text-muted fw-semibold small js-row-serial col-serial"><?= $rIdx + 1 ?></td>
                                                                    <?php endif; ?>
                                                                    <?php foreach ($tblCols as $col): ?>
                                                                        <td><?= $renderTableCellInput($fid, (string)$rIdx, $col, (string)($rowMap[$col['key']] ?? ''), false) ?></td>
                                                                    <?php endforeach; ?>
                                                                    <?php if ($allowAddRows): ?>
                                                                        <td class="text-center col-action">
                                                                            <button type="button" class="btn btn-sm btn-outline-danger border-0 py-1 px-2 js-remove-table-row" title="Remove row">
                                                                                <i class="bi bi-trash"></i>
                                                                            </button>
                                                                        </td>
                                                                    <?php endif; ?>
                                                                </tr>
                                                            <?php endforeach; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                                <?php if ($allowAddRows): ?>
                                                    <div class="bg-light px-3 py-2 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold js-add-table-row">
                                                            <i class="bi bi-plus-circle me-1"></i>Add Row
                                                        </button>
                                                        <small class="text-muted fs-9">Empty rows are ignored automatically when saving or submitting.</small>
                                                    </div>
                                                    <template class="js-data-table-row-template">
                                                        <tr class="js-data-table-row">
                                                            <?php if ($showSerial): ?>
                                                                <td class="text-center text-muted fw-semibold small js-row-serial col-serial">1</td>
                                                            <?php endif; ?>
                                                            <?php foreach ($tblCols as $col): ?>
                                                                <td><?= $renderTableCellInput($fid, '__IDX__', $col, '', false) ?></td>
                                                            <?php endforeach; ?>
                                                            <td class="text-center col-action">
                                                                <button type="button" class="btn btn-sm btn-outline-danger border-0 py-1 px-2 js-remove-table-row" title="Remove row">
                                                                    <i class="bi bi-trash"></i>
                                                                </button>
                                                            </td>
                                                        </tr>
                                                    </template>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted mt-1"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'textarea'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="field_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <textarea class="form-control"
                                                  id="field_<?= $fid ?>"
                                                  name="data[<?= $fid ?>]"
                                                  rows="5"
                                                  placeholder="<?= htmlspecialchars($f['placeholder'] ?? '') ?>"
                                                  <?= $isRequired ? 'data-required="1" required' : '' ?>><?= htmlspecialchars((string)$val) ?></textarea>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif (in_array($ftype, ['text', 'number', 'email', 'date'], true)): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="field_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <input type="<?= htmlspecialchars($ftype) ?>"
                                               <?= $ftype === 'number' ? 'step="any"' : '' ?>
                                               class="form-control"
                                               id="field_<?= $fid ?>"
                                               name="data[<?= $fid ?>]"
                                               value="<?= htmlspecialchars((string)$val) ?>"
                                               placeholder="<?= htmlspecialchars($f['placeholder'] ?? '') ?>"
                                               <?= $isRequired ? 'data-required="1" required' : '' ?>>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'select'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="field_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <select class="form-select"
                                                id="field_<?= $fid ?>"
                                                name="data[<?= $fid ?>]"
                                                <?= $isRequired ? 'data-required="1" required' : '' ?>>
                                            <option value=""><?= htmlspecialchars($f['placeholder'] ?: '-- Select an option --') ?></option>
                                            <?php foreach ($opts as $opt): ?>
                                                <option value="<?= htmlspecialchars($opt) ?>" <?= ((string)$val === $opt) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($opt) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'radio'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark d-block">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <div class="p-3 bg-light rounded border">
                                            <?php foreach ($opts as $oIdx => $opt): ?>
                                                <div class="form-check <?= $oIdx < count($opts) - 1 ? 'mb-2' : '' ?>">
                                                    <input class="form-check-input"
                                                           type="radio"
                                                           name="data[<?= $fid ?>]"
                                                           id="radio_<?= $fid ?>_<?= $oIdx ?>"
                                                           value="<?= htmlspecialchars($opt) ?>"
                                                           <?= ((string)$val === $opt) ? 'checked' : '' ?>
                                                           <?= ($isRequired && $oIdx === 0) ? 'data-required="1" required' : '' ?>>
                                                    <label class="form-check-label" for="radio_<?= $fid ?>_<?= $oIdx ?>">
                                                        <?= htmlspecialchars($opt) ?>
                                                    </label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'checkbox'): ?>
                                    <?php
                                        $checkedArr = json_decode((string)$val, true);
                                        if (!is_array($checkedArr)) {
                                            $checkedArr = trim((string)$val) !== '' ? array_map('trim', explode(',', (string)$val)) : [];
                                        }
                                    ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark d-block">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <div class="p-3 bg-light rounded border <?= $isRequired ? 'checkbox-group-required' : '' ?>">
                                            <?php foreach ($opts as $oIdx => $opt): ?>
                                                <div class="form-check <?= $oIdx < count($opts) - 1 ? 'mb-2' : '' ?>">
                                                    <input class="form-check-input"
                                                           type="checkbox"
                                                           name="data[<?= $fid ?>][]"
                                                           id="chk_<?= $fid ?>_<?= $oIdx ?>"
                                                           value="<?= htmlspecialchars($opt) ?>"
                                                           <?= in_array($opt, $checkedArr, true) ? 'checked' : '' ?>>
                                                    <label class="form-check-label" for="chk_<?= $fid ?>_<?= $oIdx ?>">
                                                        <?= htmlspecialchars($opt) ?>
                                                    </label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'yes_no'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark d-block">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <div class="d-flex gap-3">
                                            <div class="form-check border rounded px-4 py-2 bg-light">
                                                <input class="form-check-input" type="radio" name="data[<?= $fid ?>]" id="yn_yes_<?= $fid ?>" value="Yes"
                                                       <?= ((string)$val === 'Yes') ? 'checked' : '' ?>
                                                       <?= $isRequired ? 'data-required="1" required' : '' ?>>
                                                <label class="form-check-label fw-semibold" for="yn_yes_<?= $fid ?>">Yes</label>
                                            </div>
                                            <div class="form-check border rounded px-4 py-2 bg-light">
                                                <input class="form-check-input" type="radio" name="data[<?= $fid ?>]" id="yn_no_<?= $fid ?>" value="No"
                                                       <?= ((string)$val === 'No') ? 'checked' : '' ?>>
                                                <label class="form-check-label fw-semibold" for="yn_no_<?= $fid ?>">No</label>
                                            </div>
                                        </div>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'file' || $ftype === 'image'): ?>
                                    <?php
                                        $isImageField = ($ftype === 'image');
                                        $allowedList  = $isImageField ? ALLOWED_IMAGE_EXTENSIONS : ALLOWED_UPLOAD_EXTENSIONS;
                                        $isImgRow     = $fileRow ? is_image_file_row($fileRow) : false;
                                    ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="file_<?= $fid ?>">
                                            <?php if ($isImageField): ?><i class="bi bi-image text-primary me-1"></i><?php endif; ?>
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired && !$fileRow): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <input type="file"
                                               class="form-control js-file-preview-input"
                                               id="file_<?= $fid ?>"
                                               name="file_<?= $fid ?>"
                                               data-preview-target="preview_img_<?= $fid ?>"
                                               <?= $isImageField ? 'accept="image/jpeg,image/png,image/gif,image/webp"' : '' ?>
                                               <?= ($isRequired && !$fileRow) ? 'data-required="1" required' : '' ?>>
                                        <div class="form-text text-muted">
                                            Allowed: <?= implode(', ', $allowedList) ?> (Max 10 MB)
                                            <?php if (!empty($f['help_text'])): ?>
                                                &bull; <?= htmlspecialchars($f['help_text']) ?>
                                            <?php endif; ?>
                                        </div>

                                        <div class="mt-2 d-none" id="preview_img_wrap_<?= $fid ?>">
                                            <div class="small text-primary fw-semibold mb-1"><i class="bi bi-eye me-1"></i>New Image Preview:</div>
                                            <img id="preview_img_<?= $fid ?>" src="" alt="Selected image preview" class="img-fluid rounded border" style="max-height: 220px; object-fit: contain; background: #f8fafc;">
                                        </div>

                                        <?php if ($fileRow): ?>
                                            <div class="mt-2 p-2 px-3 bg-light border rounded">
                                                <?php if ($isImgRow): ?>
                                                    <div class="mb-2">
                                                        <a href="<?= base_url('download-file.php?id=' . $fileRow['id'] . '&inline=1') ?>" target="_blank">
                                                            <img src="<?= base_url('download-file.php?id=' . $fileRow['id'] . '&inline=1') ?>"
                                                                 alt="<?= htmlspecialchars($fileRow['original_name']) ?>"
                                                                 class="img-fluid rounded border"
                                                                 style="max-height: 220px; object-fit: contain; background: #fff;">
                                                        </a>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                    <div class="small">
                                                        <i class="bi <?= $isImgRow ? 'bi-image text-info' : 'bi-file-earmark-check-fill text-success' ?> me-1"></i>
                                                        Uploaded:
                                                        <a href="<?= base_url('download-file.php?id=' . $fileRow['id']) ?>" class="fw-semibold text-decoration-none">
                                                            <?= htmlspecialchars($fileRow['original_name']) ?>
                                                        </a>
                                                        <span class="text-muted">(<?= format_file_size((int)$fileRow['file_size']) ?>)</span>
                                                    </div>
                                                    <div class="form-check form-check-inline mb-0">
                                                        <input class="form-check-input" type="checkbox" name="remove_file[<?= $fid ?>]" value="1" id="rem_file_<?= $fid ?>">
                                                        <label class="form-check-label small text-danger" for="rem_file_<?= $fid ?>">Remove <?= $isImgRow ? 'image' : 'file' ?></label>
                                                    </div>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                            <?php endforeach; ?>

                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-4 border-top mt-4">
                                <a href="<?= base_url('dashboard.php') ?>" class="btn btn-outline-secondary">
                                    Cancel
                                </a>

                                <?php if ($isPreview): ?>
                                    <span class="badge bg-warning text-dark p-2 px-3">
                                        <i class="bi bi-eye me-1"></i>Preview Mode (Buttons disabled)
                                    </span>
                                <?php else: ?>
                                    <div class="d-flex gap-2">
                                        <button type="submit" id="btn-save-draft" class="btn btn-outline-primary px-3 py-2 fw-semibold">
                                            <i class="bi bi-save me-1"></i> Save as Draft
                                        </button>
                                        <button type="submit" id="btn-final-submit" class="btn btn-primary px-4 py-2 fw-semibold shadow-sm">
                                            <i class="bi bi-send-check-fill me-1"></i> Submit Response
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('dynamic-submission-form');
    const modeInput = document.getElementById('submit-mode-input');
    const btnDraft = document.getElementById('btn-save-draft');
    const btnSubmit = document.getElementById('btn-final-submit');

    if (btnDraft && form && modeInput) {
        btnDraft.addEventListener('click', function () {
            modeInput.value = 'draft';
            form.setAttribute('novalidate', 'novalidate');
        });
    }

    if (btnSubmit && form && modeInput) {
        btnSubmit.addEventListener('click', function (e) {
            modeInput.value = 'submit';
            form.removeAttribute('novalidate');

            if (typeof tinymce !== 'undefined') {
                tinymce.triggerSave();
            }

            // Validate required checkbox groups
            const chkGroups = form.querySelectorAll('.checkbox-group-required');
            for (const grp of chkGroups) {
                const checked = grp.querySelectorAll('input[type="checkbox"]:checked');
                if (checked.length === 0) {
                    e.preventDefault();
                    grp.classList.add('border-danger');
                    grp.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (window.showToast) window.showToast('Please select at least one option for required checkbox fields.', 'danger');
                    return;
                } else {
                    grp.classList.remove('border-danger');
                }
            }

            // Validate required rich text areas (allow image-only rich text submissions)
            const richFields = form.querySelectorAll('textarea.rich-required');
            for (const rf of richFields) {
                const tmp = document.createElement('div');
                tmp.innerHTML = rf.value || '';
                const text = (tmp.textContent || tmp.innerText || '').trim();
                const hasImg = !!tmp.querySelector('img');
                if (!text && !hasImg) {
                    e.preventDefault();
                    rf.closest('.mb-4')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (window.showToast) window.showToast('Please complete all required Rich Text fields before submitting.', 'danger');
                    return;
                }
            }

            // Validate Data Table fields (required table + required columns on non-empty rows)
            const tableFields = form.querySelectorAll('.js-data-table-field');
            for (const tf of tableFields) {
                const fieldLabel = tf.dataset.fieldLabel || 'Table';
                const isTableReq = tf.classList.contains('data-table-required');
                const rows = Array.from(tf.querySelectorAll('tbody.js-data-table-body tr.js-data-table-row'));
                let filledRowCount = 0;
                tf.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));

                for (let r = 0; r < rows.length; r++) {
                    const inputs = Array.from(rows[r].querySelectorAll('input, textarea, select'));
                    const hasAny = inputs.some(el => (el.value || '').trim() !== '');
                    if (!hasAny) continue;
                    filledRowCount++;
                    for (const inp of inputs) {
                        if (inp.dataset.colRequired === '1' && (inp.value || '').trim() === '') {
                            e.preventDefault();
                            inp.classList.add('is-invalid');
                            inp.focus();
                            inp.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            if (window.showToast) window.showToast(fieldLabel + ' — Row ' + filledRowCount + ': ' + (inp.dataset.colLabel || 'Column') + ' is required.', 'danger');
                            return;
                        }
                    }
                }
                if (isTableReq && filledRowCount === 0) {
                    e.preventDefault();
                    const firstInp = tf.querySelector('tbody.js-data-table-body input, tbody.js-data-table-body textarea, tbody.js-data-table-body select');
                    if (firstInp) firstInp.focus();
                    tf.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (window.showToast) window.showToast(fieldLabel + ' requires at least one completed row.', 'danger');
                    return;
                }
            }

            if (form.checkValidity() && !confirm(<?= $isJdrDeptUser ? "'Submit this report directly to the JDR Incharge for approval? Editing will be locked while under review.'" : "'Submit this report to your HOD / Incharge for review? Editing will be locked while it is under review.'" ?>)) {
                e.preventDefault();
            }
        });
    }

    // Live instant preview when selecting an image in any Image or File upload field
    document.querySelectorAll('.js-file-preview-input').forEach(function (inp) {
        inp.addEventListener('change', function () {
            const targetId = inp.dataset.previewTarget;
            const imgEl = document.getElementById(targetId);
            const wrapEl = document.getElementById(targetId ? targetId.replace('preview_img_', 'preview_img_wrap_') : '');
            if (!imgEl || !wrapEl) return;
            const file = inp.files && inp.files[0];
            if (file && file.type && file.type.startsWith('image/')) {
                const reader = new FileReader();
                reader.onload = function (ev) {
                    imgEl.src = ev.target.result;
                    wrapEl.classList.remove('d-none');
                };
                reader.readAsDataURL(file);
            } else {
                imgEl.src = '';
                wrapEl.classList.add('d-none');
            }
        });
    });

    // Interactive Data Table rows (Add / Remove / Renumber)
    document.querySelectorAll('.js-data-table-field').forEach(function (wrap) {
        const tbody = wrap.querySelector('.js-data-table-body');
        const addBtn = wrap.querySelector('.js-add-table-row');
        const tpl = wrap.querySelector('template.js-data-table-row-template');
        if (!tbody) return;

        function renumberRows() {
            const rows = Array.from(tbody.querySelectorAll('tr.js-data-table-row'));
            rows.forEach(function (tr, i) {
                const sn = tr.querySelector('.js-row-serial');
                if (sn) sn.textContent = String(i + 1);
                const remBtn = tr.querySelector('.js-remove-table-row');
                if (remBtn) remBtn.disabled = rows.length <= 1;
            });
        }

        if (addBtn && tpl) {
            addBtn.addEventListener('click', function () {
                const nextIdx = Number(wrap.dataset.nextIndex || '0');
                wrap.dataset.nextIndex = String(nextIdx + 1);
                const html = tpl.innerHTML.replace(/__IDX__/g, String(nextIdx));
                const temp = document.createElement('tbody');
                temp.innerHTML = html.trim();
                const newRow = temp.querySelector('tr');
                if (newRow) {
                    tbody.appendChild(newRow);
                    renumberRows();
                    const firstInput = newRow.querySelector('input, textarea, select');
                    if (firstInput) firstInput.focus();
                }
            });
        }

        tbody.addEventListener('click', function (ev) {
            const remBtn = ev.target.closest('.js-remove-table-row');
            if (!remBtn) return;
            const rows = tbody.querySelectorAll('tr.js-data-table-row');
            if (rows.length <= 1) return;
            remBtn.closest('tr')?.remove();
            renumberRows();
        });

        renumberRows();
    });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
