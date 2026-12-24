<?php
/**
 * Annual Reporting Years Management (JDR Admin Only)
 * Admin can add single calendar years (e.g., 2025, 2026, 2027), set the active Current Year,
 * edit year dates/labels, or delete unused years.
 * Only the Current Calendar Year can be filled/edited; all previous years remain strictly read-only.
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
        redirect('annual-years.php?error=' . urlencode('Director account has view-only access and cannot modify annual years.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('annual-years.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    $now = date('Y-m-d H:i:s');

    try {
        if ($action === 'add_year') {
            $label     = trim($_POST['year_label'] ?? '');
            $startDate = trim($_POST['start_date'] ?? '') ?: null;
            $endDate   = trim($_POST['end_date'] ?? '') ?: null;
            $makeCur   = !empty($_POST['is_current']) ? 1 : 0;

            if ($label === '') {
                redirect('annual-years.php?error=' . urlencode('Calendar Year is required (e.g. 2026).'));
            }
            if (!preg_match('/^\d{4}$/', $label)) {
                redirect('annual-years.php?error=' . urlencode('Please enter a single 4-digit calendar year (e.g. 2025, 2026, 2027).'));
            }
            if ($startDate === null) {
                $startDate = $label . '-01-01';
            }
            if ($endDate === null) {
                $endDate = $label . '-12-31';
            }

            $chk = $db->prepare("SELECT id FROM annual_years WHERE LOWER(year_label) = LOWER(:lbl) LIMIT 1");
            $chk->execute([':lbl' => $label]);
            if ($chk->fetch()) {
                redirect('annual-years.php?error=' . urlencode('Annual Year "' . $label . '" already exists.'));
            }

            // If no current year exists yet, make this one current automatically
            $hasCur = (int)$db->query("SELECT COUNT(*) FROM annual_years WHERE is_current = 1")->fetchColumn();
            if ($hasCur === 0) {
                $makeCur = 1;
            }

            $db->beginTransaction();
            if ($makeCur === 1) {
                $db->exec("UPDATE annual_years SET is_current = 0");
            }
            $stmt = $db->prepare("
                INSERT INTO annual_years (year_label, start_date, end_date, is_current, is_active, created_at, updated_at)
                VALUES (:lbl, :sd, :ed, :cur, 1, :cat, :uat)
            ");
            $stmt->execute([
                ':lbl' => $label,
                ':sd'  => $startDate,
                ':ed'  => $endDate,
                ':cur' => $makeCur,
                ':cat' => $now,
                ':uat' => $now,
            ]);
            $db->commit();

            $msg = 'Annual Year "' . $label . '" created successfully' . ($makeCur === 1 ? ' and set as the Current Reporting Year.' : '.');
            redirect('annual-years.php?msg=' . urlencode($msg));
        }

        if ($action === 'set_current') {
            $id = (int)($_POST['year_id'] ?? 0);
            $yr = get_annual_year_by_id($id);
            if (!$yr) {
                redirect('annual-years.php?error=' . urlencode('Annual Year not found.'));
            }

            $db->beginTransaction();
            $db->exec("UPDATE annual_years SET is_current = 0");
            $db->prepare("UPDATE annual_years SET is_current = 1, is_active = 1, updated_at = :uat WHERE id = :id")
               ->execute([':uat' => $now, ':id' => $id]);
            $db->commit();

            redirect('annual-years.php?msg=' . urlencode('Annual Year "' . $yr['year_label'] . '" is now the active Current Reporting Year. All other years are now read-only.'));
        }

        if ($action === 'edit_year') {
            $id        = (int)($_POST['year_id'] ?? 0);
            $label     = trim($_POST['year_label'] ?? '');
            $startDate = trim($_POST['start_date'] ?? '') ?: null;
            $endDate   = trim($_POST['end_date'] ?? '') ?: null;

            if ($id <= 0 || $label === '') {
                redirect('annual-years.php?error=' . urlencode('Valid calendar year is required.'));
            }
            if (!preg_match('/^\d{4}$/', $label)) {
                redirect('annual-years.php?error=' . urlencode('Please enter a single 4-digit calendar year (e.g. 2025, 2026, 2027).'));
            }
            if ($startDate === null) {
                $startDate = $label . '-01-01';
            }
            if ($endDate === null) {
                $endDate = $label . '-12-31';
            }

            $chk = $db->prepare("SELECT id FROM annual_years WHERE LOWER(year_label) = LOWER(:lbl) AND id != :id LIMIT 1");
            $chk->execute([':lbl' => $label, ':id' => $id]);
            if ($chk->fetch()) {
                redirect('annual-years.php?error=' . urlencode('Another Annual Year already uses that label.'));
            }

            $db->prepare("
                UPDATE annual_years
                SET year_label = :lbl, start_date = :sd, end_date = :ed, updated_at = :uat
                WHERE id = :id
            ")->execute([
                ':lbl' => $label,
                ':sd'  => $startDate,
                ':ed'  => $endDate,
                ':uat' => $now,
                ':id'  => $id,
            ]);

            redirect('annual-years.php?msg=' . urlencode('Annual Year updated successfully.'));
        }

        if ($action === 'delete_year') {
            $id = (int)($_POST['year_id'] ?? 0);
            $yr = get_annual_year_by_id($id);
            if (!$yr) {
                redirect('annual-years.php?error=' . urlencode('Annual Year not found.'));
            }
            if ((int)$yr['is_current'] === 1) {
                redirect('annual-years.php?error=' . urlencode('Cannot delete the active Current Annual Year. Please set another year as Current first.'));
            }

            $stmtCnt = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE annual_year_id = :yid");
            $stmtCnt->execute([':yid' => $id]);
            $subCnt = (int)$stmtCnt->fetchColumn();
            if ($subCnt > 0) {
                redirect('annual-years.php?error=' . urlencode('Cannot delete "' . $yr['year_label'] . '" because it already has ' . $subCnt . ' saved report submission(s).'));
            }

            $db->prepare("DELETE FROM annual_years WHERE id = :id")->execute([':id' => $id]);
            redirect('annual-years.php?msg=' . urlencode('Annual Year "' . $yr['year_label'] . '" deleted successfully.'));
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        redirect('annual-years.php?error=' . urlencode('Operation failed: ' . $e->getMessage()));
    }
}

$years = $db->query("
    SELECT ay.*,
           (SELECT COUNT(*) FROM form_submissions fs WHERE fs.annual_year_id = ay.id) AS submission_count,
           (SELECT COUNT(*) FROM form_submissions fs WHERE fs.annual_year_id = ay.id AND fs.status IN ('forwarded_to_jdr', 'submitted')) AS finalized_count,
           (SELECT COUNT(*) FROM form_submissions fs WHERE fs.annual_year_id = ay.id AND fs.status = 'pending_hod') AS pending_hod_count
    FROM annual_years ay
    ORDER BY ay.is_current DESC, ay.year_label DESC
")->fetchAll();

$currentYear = get_current_annual_year();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Annual Reporting Years</h2>
            <p class="text-muted mb-0">Set the active calendar year (one report per calendar year, e.g., 2025, 2026, 2027). Only the Current Year is open for entry, editing, and HOD review.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= base_url('module-submissions.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-inbox-fill me-1"></i> View Submissions
            </a>
            <?php if ($isAdmin): ?>
                <button type="button" class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#addYearModal">
                    <i class="bi bi-calendar-plus-fill me-1"></i> Add Calendar Year
                </button>
            <?php else: ?>
                <span class="badge bg-info-subtle text-info-emphasis border border-info border-opacity-25 px-3 py-2 align-self-center">
                    <i class="bi bi-eye me-1"></i>View-Only Mode
                </span>
            <?php endif; ?>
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

    <!-- Active Current Annual Year Banner -->
    <div class="card border-0 shadow-sm rounded-3 mb-4 border-start border-4 border-primary">
        <div class="card-body p-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="d-flex align-items-center gap-3">
                <div class="rounded-3 bg-primary bg-opacity-10 text-primary p-3 fs-3">
                    <i class="bi bi-calendar2-check-fill"></i>
                </div>
                <div>
                    <div class="text-muted fs-8 fw-semibold text-uppercase">Currently Active Reporting Year</div>
                    <h4 class="fw-bold text-dark mb-0">
                        <?= $currentYear ? htmlspecialchars($currentYear['year_label']) : 'None Set' ?>
                    </h4>
                    <div class="text-muted small mt-1">
                        Users can fill and edit module forms <strong>only</strong> for this year. All other years are archived as read-only previous reports.
                    </div>
                </div>
            </div>
            <?php if ($currentYear): ?>
                <a href="<?= base_url('module-submissions.php?year_id=' . (int)$currentYear['id']) ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                    <i class="bi bi-inbox me-1"></i> View <?= htmlspecialchars($currentYear['year_label']) ?> Submissions
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Annual Years Table -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="bi bi-calendar-range-fill text-primary me-2"></i>All Annual Years (<?= count($years) ?>)
            </h6>
        </div>
        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>Annual Year</th>
                        <th>Period Dates</th>
                        <th>Access Mode</th>
                        <th>Submissions</th>
                        <?php if ($isAdmin): ?>
                            <th class="text-end">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($years)): ?>
                        <tr>
                            <td colspan="<?= $isAdmin ? 5 : 4 ?>" class="text-center py-5 text-muted">
                                <i class="bi bi-calendar-x fs-1 d-block mb-2 opacity-50"></i>
                                <div class="fw-semibold text-dark mb-1">No Annual Years Configured</div>
                                <p class="small mb-3">Click "Add Calendar Year" to create a reporting year such as 2026.</p>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($years as $yr): ?>
                            <?php $isCur = ((int)$yr['is_current'] === 1); ?>
                            <tr class="<?= $isCur ? 'table-primary bg-opacity-25' : '' ?>">
                                <td>
                                    <div class="fw-bold text-dark fs-6 d-flex align-items-center gap-2">
                                        <span><?= htmlspecialchars($yr['year_label']) ?></span>
                                        <?php if ($isCur): ?>
                                            <span class="badge bg-primary"><i class="bi bi-star-fill me-1"></i>Current Year</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td class="text-muted small">
                                    <?php if (!empty($yr['start_date']) || !empty($yr['end_date'])): ?>
                                        <?= $yr['start_date'] ? format_date($yr['start_date']) : '—' ?>
                                        &rarr;
                                        <?= $yr['end_date'] ? format_date($yr['end_date']) : '—' ?>
                                    <?php else: ?>
                                        <span class="fst-italic">Not specified</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isCur): ?>
                                        <span class="badge bg-success-subtle text-success border border-success border-opacity-25">
                                            <i class="bi bi-pencil-square me-1"></i>Open for Entry &amp; Editing
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary-subtle text-secondary border border-secondary border-opacity-25">
                                            <i class="bi bi-lock-fill me-1"></i>Previous / Read-Only
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= base_url('module-submissions.php?year_id=' . (int)$yr['id']) ?>" class="badge bg-light text-dark border text-decoration-none">
                                        <i class="bi bi-inbox me-1 text-primary"></i><?= (int)$yr['submission_count'] ?> Total
                                        (<?= (int)$yr['finalized_count'] ?> Forwarded<?= (int)$yr['pending_hod_count'] > 0 ? ', ' . (int)$yr['pending_hod_count'] . ' Pending HOD' : '' ?>)
                                    </a>
                                </td>
                                <?php if ($isAdmin): ?>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <?php if (!$isCur): ?>
                                            <form action="<?= base_url('annual-years.php') ?>" method="POST" class="d-inline" onsubmit="return confirm('Set <?= htmlspecialchars($yr['year_label'], ENT_QUOTES) ?> as the active Current Reporting Year? All other years will become read-only.');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="set_current">
                                                <input type="hidden" name="year_id" value="<?= (int)$yr['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-primary fw-semibold">
                                                    <i class="bi bi-check2-circle me-1"></i>Set as Current
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <button type="button"
                                                class="btn btn-sm btn-outline-secondary btn-edit-year"
                                                title="Edit Annual Year"
                                                data-id="<?= (int)$yr['id'] ?>"
                                                data-label="<?= htmlspecialchars($yr['year_label'], ENT_QUOTES) ?>"
                                                data-start="<?= htmlspecialchars($yr['start_date'] ?? '', ENT_QUOTES) ?>"
                                                data-end="<?= htmlspecialchars($yr['end_date'] ?? '', ENT_QUOTES) ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>

                                        <?php if (!$isCur && (int)$yr['submission_count'] === 0): ?>
                                            <form action="<?= base_url('annual-years.php') ?>" method="POST" class="d-inline" onsubmit="return confirm('Delete Annual Year <?= htmlspecialchars($yr['year_label'], ENT_QUOTES) ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_year">
                                                <input type="hidden" name="year_id" value="<?= (int)$yr['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Year">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Modal: Add Annual Year -->
<div class="modal fade" id="addYearModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('annual-years.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="add_year">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-calendar-plus-fill me-2"></i>Add Annual Reporting Year</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Calendar Year <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="year_label" placeholder="e.g. 2027" pattern="\d{4}" maxlength="4" required>
                    <div class="form-text">Single calendar year format: 2025, 2026, 2027. Dates default to Jan 1 – Dec 31 if left blank.</div>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold">Start Date (Optional)</label>
                        <input type="date" class="form-control" name="start_date">
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold">End Date (Optional)</label>
                        <input type="date" class="form-control" name="end_date">
                    </div>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="is_current" value="1" id="add-year-current">
                    <label class="form-check-label fw-semibold" for="add-year-current">Set as Current Reporting Year immediately</label>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Create Annual Year</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Edit Annual Year -->
<div class="modal fade" id="editYearModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('annual-years.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_year">
            <input type="hidden" name="year_id" id="edit-yr-id">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit Annual Year</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Calendar Year <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="year_label" id="edit-yr-label" pattern="\d{4}" maxlength="4" required>
                    <div class="form-text">Single 4-digit calendar year (e.g. 2025, 2026, 2027).</div>
                </div>
                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold">Start Date</label>
                        <input type="date" class="form-control" name="start_date" id="edit-yr-start">
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold">End Date</label>
                        <input type="date" class="form-control" name="end_date" id="edit-yr-end">
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-edit-year').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('edit-yr-id').value = this.dataset.id;
            document.getElementById('edit-yr-label').value = this.dataset.label;
            document.getElementById('edit-yr-start').value = this.dataset.start || '';
            document.getElementById('edit-yr-end').value = this.dataset.end || '';
            new bootstrap.Modal(document.getElementById('editYearModal')).show();
        });
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
