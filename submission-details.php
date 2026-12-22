<?php
/**
 * Submission Detail & HOD Review View (JDR Admin & Department HOD)
 * - HOD can review submissions from Nodal Officers in their own department:
 *   Approve & Forward to JDR, or Return for Revision (mandatory remarks).
 * - JDR Admin can view all submissions, inspect HOD review trail, reopen/lock current-year reports, and export DOCX.
 * - Previous calendar year reports are strictly read-only for everyone.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_hod_or_admin();
$currentUser = get_current_user_data();
$isAdmin     = is_admin();
$isHod       = is_hod();
$db          = getDb();
$csrfToken   = get_csrf_token();

$submissionId = !empty($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$submissionId) {
    redirect(($isAdmin ? 'module-submissions.php' : 'hod-reviews.php') . '?error=Invalid+submission+ID');
}

$bundle = get_submission_bundle($db, $submissionId);
if (!$bundle) {
    redirect(($isAdmin ? 'module-submissions.php' : 'hod-reviews.php') . '?error=Submission+not+found');
}

$sub    = $bundle['submission'];
$fields = $bundle['fields'];
$values = $bundle['values'];
$files  = $bundle['files'];

// Enforce strict department isolation for HODs
if (!$isAdmin) {
    $hodDeptId = (int)($currentUser['department_id'] ?? 0);
    $subDeptId = (int)($sub['user_department_id'] ?? 0);
    if ($hodDeptId <= 0 || $subDeptId !== $hodDeptId) {
        http_response_code(403);
        include __DIR__ . '/includes/header.php';
        echo '<div class="container-fluid py-5"><div class="alert alert-danger shadow-sm">'
            . '<h5 class="fw-bold mb-1"><i class="bi bi-shield-lock-fill me-2"></i>Access Denied</h5>'
            . '<p class="mb-3">As Head of Department (HOD), you can only view and review submissions from Nodal Officers in your own department.</p>'
            . '<a href="' . htmlspecialchars(base_url('hod-reviews.php')) . '" class="btn btn-outline-danger btn-sm">Back to Review Queue</a>'
            . '</div></div>';
        include __DIR__ . '/includes/footer.php';
        exit;
    }
}

$subCode      = format_submission_code((int)$sub['id']);
$subYearLabel = $sub['annual_year_label'] ?? null;
$subIsCurYear = !isset($sub['annual_year_is_current']) || $sub['annual_year_is_current'] === null || ((int)$sub['annual_year_is_current'] === 1);

// Handle POST Actions (CSRF-Protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Security token expired. Please refresh and try again.'));
    }

    $action  = trim($_POST['action']);
    $remarks = trim($_POST['hod_remarks'] ?? '');
    $now     = date('Y-m-d H:i:s');

    if ($action === 'hod_approve_forward' || $action === 'hod_return_revision') {
        if (!$isHod && !$isAdmin) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Unauthorized review action.'));
        }
        if (!$subIsCurYear) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Previous calendar year reports (' . ($subYearLabel ?? '') . ') are permanently read-only and cannot be reviewed or modified.'));
        }
        if (!in_array($sub['status'], ['pending_hod', 'submitted'], true)) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('This submission is not currently awaiting HOD review.'));
        }

        if ($action === 'hod_approve_forward') {
            $db->prepare("
                UPDATE form_submissions
                SET status = 'forwarded_to_jdr',
                    is_editable = 0,
                    hod_reviewed_by = :hod_id,
                    hod_reviewed_at = :reviewed_at,
                    hod_remarks = :remarks,
                    updated_at = :uat
                WHERE id = :id
            ")->execute([
                ':hod_id'      => (int)$currentUser['id'],
                ':reviewed_at' => $now,
                ':remarks'     => $remarks !== '' ? $remarks : null,
                ':uat'         => $now,
                ':id'          => $submissionId,
            ]);
            redirect("submission-details.php?id={$submissionId}&msg=" . urlencode('Submission approved and forwarded to JDR Admin successfully.'));
        } else {
            if ($remarks === '') {
                redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Please provide comments or remarks explaining what needs revision before returning to the Nodal Officer.'));
            }
            $db->prepare("
                UPDATE form_submissions
                SET status = 'returned_by_hod',
                    is_editable = 1,
                    hod_reviewed_by = :hod_id,
                    hod_reviewed_at = :reviewed_at,
                    hod_remarks = :remarks,
                    updated_at = :uat
                WHERE id = :id
            ")->execute([
                ':hod_id'      => (int)$currentUser['id'],
                ':reviewed_at' => $now,
                ':remarks'     => $remarks,
                ':uat'         => $now,
                ':id'          => $submissionId,
            ]);
            redirect("submission-details.php?id={$submissionId}&msg=" . urlencode('Submission returned to the Nodal Officer for revision with your remarks.'));
        }
    } elseif ($action === 'reopen_submission') {
        if (!$isAdmin) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Only the JDR Administrator can reopen submissions directly.'));
        }
        if (!$subIsCurYear) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Previous calendar year reports (' . ($subYearLabel ?? '') . ') are permanently read-only and cannot be reopened.'));
        }
        $db->prepare("UPDATE form_submissions SET status = 'reopened', is_editable = 1, updated_at = :uat WHERE id = :id")
           ->execute([':uat' => $now, ':id' => $submissionId]);
        redirect("submission-details.php?id={$submissionId}&msg=" . urlencode('Submission reopened. The Nodal Officer can now edit and resubmit their response.'));
    } elseif ($action === 'lock_submission') {
        if (!$isAdmin) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Only the JDR Administrator can lock submissions directly.'));
        }
        if (!$subIsCurYear) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Previous calendar year reports are already permanently locked.'));
        }
        $db->prepare("UPDATE form_submissions SET status = 'forwarded_to_jdr', is_editable = 0, updated_at = :uat WHERE id = :id")
           ->execute([':uat' => $now, ':id' => $submissionId]);
        redirect("submission-details.php?id={$submissionId}&msg=" . urlencode('Submission locked against further edits.'));
    }
}

$stMeta = get_submission_status_meta($sub['status']);
$canHodReview = ($isHod && $subIsCurYear && in_array($sub['status'], ['pending_hod', 'submitted'], true));
$backUrl = $isAdmin
    ? base_url('module-submissions.php?module_id=' . (int)$sub['module_id'])
    : base_url('hod-reviews.php');
$backLabel = $isAdmin
    ? 'Back to ' . $sub['module_name'] . ' Submissions'
    : 'Back to HOD Review Queue';

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <a href="<?= $backUrl ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; <?= htmlspecialchars($backLabel) ?>
                </a>
                <span class="text-muted fs-8">/</span>
                <span class="badge bg-light text-primary border font-monospace"><?= $subCode ?></span>
                <?php if ($subYearLabel): ?>
                    <span class="badge <?= $subIsCurYear ? 'bg-primary text-white' : 'bg-secondary text-white' ?>">
                        <i class="bi bi-calendar-event me-1"></i><?= htmlspecialchars($subYearLabel) ?><?= $subIsCurYear ? ' (Current)' : ' (Archived)' ?>
                    </span>
                <?php endif; ?>
                <span class="badge <?= $stMeta['badge'] ?>">
                    <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                </span>
            </div>
            <h2 class="fw-bold text-dark mb-1">
                Submission <?= $subCode ?> &ndash; <?= htmlspecialchars($sub['user_name']) ?>
            </h2>
            <p class="text-muted mb-0">
                <?= htmlspecialchars($sub['module_name']) ?> (<code><?= htmlspecialchars($sub['module_code']) ?></code>)
                <?php if (!empty($sub['user_department_name'])): ?>
                    &bull; <span class="text-dark fw-semibold"><?= htmlspecialchars($sub['user_department_name']) ?></span>
                <?php endif; ?>
            </p>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if (!$subIsCurYear): ?>
                <span class="badge bg-secondary-subtle text-secondary border p-2">
                    <i class="bi bi-archive-fill me-1"></i>Previous Year &mdash; Read-Only
                </span>
            <?php elseif ($isAdmin): ?>
                <form action="<?= base_url('submission-details.php?id=' . $submissionId) ?>" method="POST" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <?php if ((int)$sub['is_editable'] === 0): ?>
                        <input type="hidden" name="action" value="reopen_submission">
                        <button type="submit" class="btn btn-warning btn-sm fw-semibold" onclick="return confirm('Reopen this submission so the Nodal Officer can edit and resubmit?');">
                            <i class="bi bi-unlock-fill me-1"></i> Reopen for Editing
                        </button>
                    <?php else: ?>
                        <input type="hidden" name="action" value="lock_submission">
                        <button type="submit" class="btn btn-outline-secondary btn-sm fw-semibold" onclick="return confirm('Lock this submission against further edits?');">
                            <i class="bi bi-lock-fill me-1"></i> Lock Submission
                        </button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

            <a href="<?= base_url('export-docx.php?submission_id=' . $submissionId) ?>" class="btn btn-success btn-sm fw-semibold shadow-sm">
                <i class="bi bi-file-earmark-word-fill me-1"></i> Export DOCX
            </a>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Metadata Summary Card -->
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body p-4">
            <div class="row g-3">
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Nodal Officer</div>
                    <div class="fw-bold text-dark mt-1"><?= htmlspecialchars($sub['user_name']) ?></div>
                    <div class="text-muted small"><?= htmlspecialchars($sub['user_department_name'] ?? ($sub['user_designation'] ?? 'Nodal Officer')) ?></div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Report Calendar Year</div>
                    <div class="fw-bold text-primary mt-1">
                        <?= $subYearLabel ? htmlspecialchars($subYearLabel) : '&mdash;' ?>
                    </div>
                    <div class="text-muted fs-9">
                        <?= $subIsCurYear ? '<span class="text-success fw-semibold">Current Active Year</span>' : '<span class="text-secondary">Previous Year (Read-Only)</span>' ?>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Email &amp; Submitted Date</div>
                    <div class="mt-1"><code><?= htmlspecialchars($sub['user_email']) ?></code></div>
                    <div class="text-muted fs-9 mt-1">
                        <?= !empty($sub['submitted_at']) ? format_datetime($sub['submitted_at']) : '<span class="fst-italic">Not finalized yet</span>' ?>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Workflow &amp; Editing</div>
                    <div class="fw-semibold text-dark mt-1"><?= $stMeta['label'] ?></div>
                    <div class="text-muted fs-9">
                        Nodal Officer Editing:
                        <?php if (!$subIsCurYear): ?>
                            <span class="text-secondary fw-semibold">Locked (Previous Year)</span>
                        <?php elseif ((int)$sub['is_editable'] === 1): ?>
                            <span class="text-success fw-semibold">Enabled</span>
                        <?php else: ?>
                            <span class="text-secondary">Locked</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- HOD Review Decision Panel (Shown to HOD when submission is awaiting review in current year) -->
    <?php if ($canHodReview): ?>
        <div class="card border-0 shadow-sm rounded-3 mb-4 border-start border-4 border-warning">
            <div class="card-header bg-white py-3">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-clipboard2-check-fill text-warning-emphasis me-2"></i>HOD Review Decision
                </h6>
            </div>
            <div class="card-body p-4">
                <p class="text-muted small mb-3">
                    Review the submitted responses below. You may <strong>Approve &amp; Forward to JDR</strong> (optional remarks) or <strong>Return for Revision</strong> (remarks are required so the Nodal Officer knows what to update).
                </p>
                <form action="<?= base_url('submission-details.php?id=' . $submissionId) ?>" method="POST" id="hod-review-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <div class="mb-3">
                        <label for="hod-remarks-input" class="form-label fw-semibold small text-secondary text-uppercase">Comments / Remarks</label>
                        <textarea class="form-control" name="hod_remarks" id="hod-remarks-input" rows="3" placeholder="Enter approval note or specific revision feedback for the Nodal Officer..."></textarea>
                        <div class="form-text">Optional when approving &amp; forwarding to JDR. <strong>Required</strong> when returning for revision.</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" name="action" value="hod_approve_forward" class="btn btn-success fw-semibold px-4" onclick="return confirm('Approve this submission and forward it to JDR Admin? It will be locked against further edits.');">
                            <i class="bi bi-check2-all me-1"></i> Approve &amp; Forward to JDR
                        </button>
                        <button type="submit" name="action" value="hod_return_revision" class="btn btn-danger fw-semibold px-4" onclick="const r = document.getElementById('hod-remarks-input').value.trim(); if (!r) { alert('Please enter remarks explaining the required revisions before returning.'); document.getElementById('hod-remarks-input').focus(); return false; } return confirm('Return this submission to the Nodal Officer for revision?');">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Return for Revision
                        </button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- HOD Review & Approval Trail Card -->
    <?php if (!empty($sub['hod_reviewed_at']) || !empty($sub['hod_remarks']) || $sub['status'] === 'forwarded_to_jdr' || $sub['status'] === 'returned_by_hod'): ?>
        <?php
            $trailBorder = $sub['status'] === 'forwarded_to_jdr' ? 'border-success' : ($sub['status'] === 'returned_by_hod' ? 'border-danger' : 'border-info');
        ?>
        <div class="card border-0 shadow-sm rounded-3 mb-4 border-start border-4 <?= $trailBorder ?>">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-chat-square-quote-fill text-primary me-2"></i>HOD Review &amp; Approval Trail
                </h6>
                <span class="badge <?= $stMeta['badge'] ?>">
                    <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                </span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3 align-items-start">
                    <div class="col-md-4">
                        <div class="text-muted fs-8 text-uppercase fw-semibold">Reviewed By (HOD)</div>
                        <div class="fw-bold text-dark mt-1"><?= htmlspecialchars($sub['hod_reviewer_name'] ?? 'Department HOD') ?></div>
                        <?php if (!empty($sub['hod_reviewer_email'])): ?>
                            <div class="text-muted fs-9"><code><?= htmlspecialchars($sub['hod_reviewer_email']) ?></code></div>
                        <?php endif; ?>
                        <?php if (!empty($sub['hod_reviewed_at'])): ?>
                            <div class="text-muted fs-9 mt-1"><i class="bi bi-clock me-1"></i><?= format_datetime($sub['hod_reviewed_at']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-8">
                        <div class="text-muted fs-8 text-uppercase fw-semibold">Remarks / Comments</div>
                        <div class="mt-1 p-3 bg-light rounded border text-dark">
                            <?= !empty($sub['hod_remarks']) ? nl2br(htmlspecialchars($sub['hod_remarks'])) : '<span class="text-muted fst-italic">No remarks provided.</span>' ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Submitted Field Responses -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h5 class="fw-bold mb-0 text-dark">
                <i class="bi bi-card-checklist text-primary me-2"></i>Submitted Form Responses
            </h5>
            <span class="text-muted small"><?= htmlspecialchars($sub['form_title']) ?></span>
        </div>
        <div class="card-body p-4 p-md-5">
            <?php if (empty($fields)): ?>
                <p class="text-muted text-center py-4 mb-0">No form fields found.</p>
            <?php else: ?>
                <?php foreach ($fields as $f): ?>
                    <?php
                        $fid     = (int)$f['id'];
                        $ftype   = $f['field_type'];
                        $val     = $values[$fid] ?? null;
                        $fileRow = $files[$fid] ?? null;
                    ?>
                    <?php if ($ftype === 'heading'): ?>
                        <h3 class="rendered-heading"><?= htmlspecialchars($f['field_label']) ?></h3>
                    <?php elseif ($ftype === 'instructions'): ?>
                        <div class="rendered-subheading">
                            <i class="bi bi-info-circle me-1 text-primary"></i><?= nl2br(htmlspecialchars($f['field_label'])) ?>
                        </div>
                    <?php else: ?>
                        <div class="mb-4 p-3 bg-light rounded-3 border">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                <div class="fw-bold text-dark"><?= htmlspecialchars($f['field_label']) ?></div>
                                <span class="badge bg-white text-secondary border font-monospace fs-9"><?= htmlspecialchars($ftype) ?></span>
                            </div>
                            <?php if (!empty($f['help_text'])): ?>
                                <div class="text-muted fs-8 mb-2"><?= htmlspecialchars($f['help_text']) ?></div>
                            <?php endif; ?>

                            <div class="mt-2">
                                <?php if ($ftype === 'richtext'): ?>
                                    <div class="p-3 bg-white rounded border">
                                        <?= trim((string)$val) !== '' ? sanitize_rich_html($val) : '<span class="text-muted fst-italic">No response provided</span>' ?>
                                    </div>
                                <?php elseif ($ftype === 'file'): ?>
                                    <?php if ($fileRow): ?>
                                        <div class="d-flex flex-wrap align-items-center gap-3 p-2 px-3 bg-white rounded border">
                                            <div>
                                                <i class="bi bi-file-earmark-arrow-down-fill text-primary me-1"></i>
                                                <strong><?= htmlspecialchars($fileRow['original_name']) ?></strong>
                                                <span class="text-muted small ms-2">(<?= format_file_size((int)$fileRow['file_size']) ?> &bull; Uploaded <?= format_datetime($fileRow['uploaded_at']) ?>)</span>
                                            </div>
                                            <a href="<?= base_url('download-file.php?id=' . $fileRow['id']) ?>" class="btn btn-sm btn-primary ms-auto">
                                                <i class="bi bi-download me-1"></i> Download File
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted fst-italic">No file uploaded</span>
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
                                <?php else: ?>
                                    <div class="bg-white p-2 px-3 rounded border text-dark">
                                        <?= trim((string)$val) !== '' ? nl2br(htmlspecialchars((string)$val)) : '<span class="text-muted fst-italic">—</span>' ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
