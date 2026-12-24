<?php
/**
 * System Settings (Report Submission Deadline)
 * - System Admin: Set, update, or clear the global report submission deadline date and notice.
 * - Director: View-only access.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin_or_director();
$db = getDb();
$isAdmin = is_admin();
$isDirector = is_director();
$csrfToken = get_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isAdmin) {
        redirect('settings.php?error=' . urlencode('Director account has view-only access and cannot modify system settings.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('settings.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    if ($action === 'save_deadline') {
        $deadline = trim($_POST['submission_deadline'] ?? '');
        $note     = trim($_POST['submission_deadline_note'] ?? '');

        if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) {
            redirect('settings.php?error=' . urlencode('Please enter a valid deadline date (YYYY-MM-DD).'));
        }
        if ($deadline !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $deadline);
            if (!$dt || $dt->format('Y-m-d') !== $deadline) {
                redirect('settings.php?error=' . urlencode('The selected deadline date is invalid.'));
            }
        }

        set_app_setting($db, 'submission_deadline', $deadline);
        set_app_setting($db, 'submission_deadline_note', $note);

        if ($deadline !== '') {
            $fmt = format_date($deadline);
            redirect('settings.php?msg=' . urlencode('Report submission deadline updated to ' . $fmt . '. After this date, unsubmitted modules will require Director approval.'));
        }
        redirect('settings.php?msg=' . urlencode('Report submission deadline cleared. Module forms are currently open without a deadline lock.'));
    }

    if ($action === 'clear_deadline') {
        set_app_setting($db, 'submission_deadline', '');
        set_app_setting($db, 'submission_deadline_note', '');
        redirect('settings.php?msg=' . urlencode('Report submission deadline removed successfully.'));
    }
}

$deadline     = get_submission_deadline();
$deadlineNote = get_submission_deadline_note();
$isPassed     = $deadline ? is_submission_deadline_passed($deadline) : false;
$daysLeft     = $deadline ? get_days_until_deadline($deadline) : null;
$directorUser = get_director_user();
$pendingReqs  = get_pending_late_requests_count();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Portal Settings &amp; Submission Deadline</h2>
            <p class="text-muted mb-0">Configure the report submission deadline date. After this date, Nodal Officers and HOD / Incharge users must request Director approval to edit or submit.</p>
        </div>
        <?php if ($isDirector): ?>
            <span class="badge bg-info-subtle text-info-emphasis border border-info border-opacity-25 px-3 py-2">
                <i class="bi bi-eye me-1"></i>View-Only Mode
            </span>
        <?php endif; ?>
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

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-calendar-event-fill text-primary me-2"></i>Report Submission Deadline
                    </h6>
                    <?php if ($deadline): ?>
                        <?php if ($isPassed): ?>
                            <span class="badge bg-danger"><i class="bi bi-lock-fill me-1"></i>Deadline Passed</span>
                        <?php elseif ($daysLeft === 0): ?>
                            <span class="badge bg-warning text-dark"><i class="bi bi-alarm-fill me-1"></i>Due Today</span>
                        <?php else: ?>
                            <span class="badge bg-success"><i class="bi bi-clock-fill me-1"></i><?= $daysLeft ?> Day<?= $daysLeft === 1 ? '' : 's' ?> Left</span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="badge bg-secondary-subtle text-secondary border">Not Set</span>
                    <?php endif; ?>
                </div>
                <div class="card-body p-4">
                    <?php if ($isAdmin): ?>
                        <form action="<?= base_url('settings.php') ?>" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="save_deadline">

                            <div class="mb-3">
                                <label for="submission_deadline" class="form-label fw-semibold">Submission Deadline Date</label>
                                <input type="date"
                                       class="form-control"
                                       id="submission_deadline"
                                       name="submission_deadline"
                                       value="<?= htmlspecialchars($deadline ?? '') ?>">
                                <div class="form-text">
                                    Officers can edit and submit forms through <strong>11:59 PM</strong> on this date. After it passes, unsubmitted, draft, and returned module forms are automatically locked unless approved by the <strong>Director</strong>.
                                </div>
                            </div>

                            <div class="mb-4">
                                <label for="submission_deadline_note" class="form-label fw-semibold">Optional Message / Instructions</label>
                                <textarea class="form-control"
                                          id="submission_deadline_note"
                                          name="submission_deadline_note"
                                          rows="3"
                                          placeholder="e.g. Please finalize all department figures and supporting files before the cutoff date."><?= htmlspecialchars($deadlineNote ?? '') ?></textarea>
                                <div class="form-text">Displayed alongside the deadline notice at the top of Nodal Officer and HOD / Incharge dashboards.</div>
                            </div>

                            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center">
                                <button type="submit" class="btn btn-primary fw-semibold px-4">
                                    <i class="bi bi-save2 me-1"></i>Save Deadline Settings
                                </button>
                                <?php if ($deadline): ?>
                                    <button type="submit"
                                            class="btn btn-outline-danger"
                                            name="action"
                                            value="clear_deadline">
                                        <i class="bi bi-x-circle me-1"></i>Clear Deadline
                                    </button>
                                <?php endif; ?>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="p-3 rounded-3 bg-light border mb-3">
                            <div class="text-muted fs-8 fw-semibold text-uppercase mb-1">Current Deadline Date</div>
                            <div class="fs-4 fw-bold text-dark">
                                <?= $deadline ? htmlspecialchars(format_date($deadline)) : 'No deadline configured' ?>
                            </div>
                            <?php if ($deadlineNote): ?>
                                <div class="text-secondary small mt-2"><?= nl2br(htmlspecialchars($deadlineNote)) ?></div>
                            <?php endif; ?>
                        </div>
                        <p class="small text-muted mb-0">
                            Only the System Administrator can update the deadline date. As Director, you can review and approve late submission requests once the deadline passes.
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card border-0 shadow-sm rounded-3 mb-3">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-person-badge-fill text-info me-2"></i>Director Account Status
                    </h6>
                </div>
                <div class="card-body p-4">
                    <?php if ($directorUser): ?>
                        <div class="d-flex align-items-center justify-content-between gap-2">
                            <div>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($directorUser['full_name']) ?></div>
                                <div class="text-muted small"><code><?= htmlspecialchars($directorUser['email']) ?></code></div>
                            </div>
                            <span class="badge <?= ((int)$directorUser['is_active'] === 1) ? 'bg-success-subtle text-success border border-success border-opacity-25' : 'bg-secondary-subtle text-secondary border' ?>">
                                <?= ((int)$directorUser['is_active'] === 1) ? 'Active' : 'Inactive' ?>
                            </span>
                        </div>
                        <div class="small text-muted mt-2">
                            Only one Director account is allowed in the portal.
                        </div>
                        <?php if ($isAdmin): ?>
                            <a href="<?= base_url('user-edit.php?id=' . (int)$directorUser['id']) ?>" class="btn btn-sm btn-outline-dark mt-3">
                                <i class="bi bi-pencil-square me-1"></i>Manage Director Account
                            </a>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="alert alert-warning py-2 px-3 small mb-3">
                            <i class="bi bi-exclamation-circle me-1"></i>No Director account has been created yet. Create one in Users Management so late submission requests can be reviewed and approved.
                        </div>
                        <?php if ($isAdmin): ?>
                            <a href="<?= base_url('users.php') ?>" class="btn btn-sm btn-primary">
                                <i class="bi bi-person-plus-fill me-1"></i>Create Director Account
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-hourglass-split text-warning me-2"></i>Late Submission Requests
                    </h6>
                </div>
                <div class="card-body p-4 d-flex justify-content-between align-items-center">
                    <div>
                        <div class="fs-3 fw-bold text-dark"><?= $pendingReqs ?></div>
                        <div class="small text-muted">Pending Director approval</div>
                    </div>
                    <a href="<?= base_url('director-requests.php') ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                        View Requests &rarr;
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
