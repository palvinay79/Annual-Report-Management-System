<?php
/**
 * Admin Individual Submission Detail View (JDR Admin Only)
 * Displays complete submitted fields, downloadable attachments, editing lock/reopen controls, and DOCX export.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin();
$db = getDb();
$csrfToken = get_csrf_token();

$submissionId = !empty($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$submissionId) {
    redirect('module-submissions.php?error=Invalid+submission+ID');
}

// Handle Reopen / Lock Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Security token expired.'));
    }

    $action = trim($_POST['action']);
    $now = date('Y-m-d H:i:s');
    if ($action === 'reopen_submission') {
        $stmtChkYr = $db->prepare("
            SELECT ay.is_current, ay.year_label
            FROM form_submissions s
            LEFT JOIN annual_years ay ON ay.id = s.annual_year_id
            WHERE s.id = :id LIMIT 1
        ");
        $stmtChkYr->execute([':id' => $submissionId]);
        $yrRow = $stmtChkYr->fetch();
        if ($yrRow && $yrRow['is_current'] !== null && (int)$yrRow['is_current'] !== 1) {
            redirect("submission-details.php?id={$submissionId}&error=" . urlencode('Previous annual year reports (' . $yrRow['year_label'] . ') are permanently read-only and cannot be reopened.'));
        }
        $db->prepare("UPDATE form_submissions SET status = 'reopened', is_editable = 1, updated_at = :uat WHERE id = :id")
           ->execute([':uat' => $now, ':id' => $submissionId]);
        redirect("submission-details.php?id={$submissionId}&msg=" . urlencode('Submission reopened. The user can now edit and re-submit their response.'));
    } elseif ($action === 'lock_submission') {
        $db->prepare("UPDATE form_submissions SET status = 'submitted', is_editable = 0, updated_at = :uat WHERE id = :id")
           ->execute([':uat' => $now, ':id' => $submissionId]);
        redirect("submission-details.php?id={$submissionId}&msg=" . urlencode('Submission locked against further user edits.'));
    }
}

$bundle = get_submission_bundle($db, $submissionId);
if (!$bundle) {
    redirect('module-submissions.php?error=Submission+not+found');
}

$sub    = $bundle['submission'];
$fields = $bundle['fields'];
$values = $bundle['values'];
$files  = $bundle['files'];

$subCode        = format_submission_code((int)$sub['id']);
$stMeta         = get_submission_status_meta($sub['status']);
$subYearLabel   = $sub['annual_year_label'] ?? null;
$subIsCurYear   = !isset($sub['annual_year_is_current']) || $sub['annual_year_is_current'] === null || ((int)$sub['annual_year_is_current'] === 1);

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <a href="<?= base_url('module-submissions.php?module_id=' . $sub['module_id']) ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Back to <?= htmlspecialchars($sub['module_name']) ?> Submissions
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
            </p>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <!-- Reopen / Lock Toggle (Current Annual Year only) -->
            <?php if (!$subIsCurYear): ?>
                <span class="badge bg-secondary-subtle text-secondary border p-2">
                    <i class="bi bi-archive-fill me-1"></i>Previous Year &mdash; Read-Only
                </span>
            <?php else: ?>
                <form action="<?= base_url('submission-details.php?id=' . $submissionId) ?>" method="POST" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <?php if ((int)$sub['is_editable'] === 0): ?>
                        <input type="hidden" name="action" value="reopen_submission">
                        <button type="submit" class="btn btn-warning btn-sm fw-semibold" onclick="return confirm('Reopen this submission so the user can edit their responses?');">
                            <i class="bi bi-unlock-fill me-1"></i> Reopen for Editing
                        </button>
                    <?php else: ?>
                        <input type="hidden" name="action" value="lock_submission">
                        <button type="submit" class="btn btn-outline-secondary btn-sm fw-semibold" onclick="return confirm('Lock this submission as final?');">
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
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Submitted By</div>
                    <div class="fw-bold text-dark mt-1"><?= htmlspecialchars($sub['user_name']) ?></div>
                    <div class="text-muted small"><?= htmlspecialchars($sub['user_designation'] ?? 'Staff Member') ?></div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Annual Reporting Year</div>
                    <div class="fw-bold text-primary mt-1">
                        <?= $subYearLabel ? htmlspecialchars($subYearLabel) : '&mdash;' ?>
                    </div>
                    <div class="text-muted fs-9">
                        <?= $subIsCurYear ? '<span class="text-success fw-semibold">Current Active Year</span>' : '<span class="text-secondary">Previous Year (Read-Only)</span>' ?>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">User Email &amp; Submitted</div>
                    <div class="mt-1"><code><?= htmlspecialchars($sub['user_email']) ?></code></div>
                    <div class="text-muted fs-9 mt-1">
                        <?= !empty($sub['submitted_at']) ? format_datetime($sub['submitted_at']) : '<span class="fst-italic">Not finalized yet</span>' ?>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted fs-8 text-uppercase fw-semibold">Last Updated</div>
                    <div class="fw-semibold text-dark mt-1"><?= format_datetime($sub['updated_at']) ?></div>
                    <div class="text-muted fs-9">
                        User Editing:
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
