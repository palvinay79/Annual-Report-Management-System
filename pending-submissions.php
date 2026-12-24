<?php
/**
 * Pending Submissions Tracker (Admin & Director Read-Only Oversight)
 * Shows every Department × Assigned Module pair so Admin & Director immediately see
 * where submissions are Not Started, Draft, Returned, Pending HOD, Pending JDR, or Approved.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin_or_director();
$db = getDb();

$allYears = get_all_annual_years(false);
$currentYear = get_current_annual_year();
$selectedYearId = !empty($_GET['year_id']) ? (int)$_GET['year_id'] : ($currentYear ? (int)$currentYear['id'] : 0);
$selectedYear = $selectedYearId > 0 ? get_annual_year_by_id($selectedYearId) : $currentYear;
if (!$selectedYear) {
    $selectedYear = $currentYear;
}
$selectedYearId = $selectedYear ? (int)$selectedYear['id'] : 0;

$deptFilter   = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$statusFilter = trim($_GET['status'] ?? 'pending_only');
if (!in_array($statusFilter, ['all', 'pending_only', 'not_started', 'draft', 'returned', 'pending_hod', 'pending_jdr', 'jdr_approved'], true)) {
    $statusFilter = 'pending_only';
}

$data = get_pending_submission_gaps($db, $selectedYearId);
$summary = $data['summary'];
$departments = get_all_departments(true);

$filteredRows = array_filter($data['rows'], static function (array $r) use ($deptFilter, $statusFilter): bool {
    if ($deptFilter > 0 && (int)$r['dept_id'] !== $deptFilter) {
        return false;
    }
    if ($statusFilter === 'pending_only') {
        return $r['status_key'] !== 'jdr_approved';
    }
    if ($statusFilter !== 'all') {
        return $r['status_key'] === $statusFilter;
    }
    return true;
});

$deadline = get_submission_deadline();
$isDeadlinePassed = $deadline ? is_submission_deadline_passed($deadline) : false;

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Pending Submissions Tracker</h2>
            <p class="text-muted mb-0">
                Complete view of where annual report submissions are missing, in draft, returned, or awaiting approval.
                <?php if ($deadline): ?>
                    Deadline: <strong class="<?= $isDeadlinePassed ? 'text-danger' : 'text-primary' ?>"><?= htmlspecialchars(format_date($deadline)) ?></strong>.
                <?php endif; ?>
            </p>
        </div>
        <a href="<?= base_url('director-requests.php') ?>" class="btn btn-outline-primary btn-sm fw-semibold">
            <i class="bi bi-envelope-paper me-1"></i>Late Submission Requests (<?= get_pending_late_requests_count() ?>)
        </a>
    </div>

    <!-- Summary Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stat-card h-100">
                <div class="text-muted fs-9 fw-semibold text-uppercase">Total Assigned</div>
                <div class="fs-4 fw-bold text-dark mt-1"><?= (int)$summary['total_expected'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stat-card h-100 border-danger border-opacity-25">
                <div class="text-danger fs-9 fw-semibold text-uppercase">Not Started</div>
                <div class="fs-4 fw-bold text-danger mt-1"><?= (int)$summary['not_started'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stat-card h-100">
                <div class="text-secondary fs-9 fw-semibold text-uppercase">Draft</div>
                <div class="fs-4 fw-bold text-secondary mt-1"><?= (int)$summary['draft'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stat-card h-100">
                <div class="text-danger fs-9 fw-semibold text-uppercase">Returned</div>
                <div class="fs-4 fw-bold text-danger mt-1"><?= (int)$summary['returned'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stat-card h-100">
                <div class="text-warning-emphasis fs-9 fw-semibold text-uppercase">Pending HOD / JDR</div>
                <div class="fs-4 fw-bold text-warning-emphasis mt-1"><?= (int)$summary['pending_hod'] + (int)$summary['pending_jdr'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stat-card h-100">
                <div class="text-success fs-9 fw-semibold text-uppercase">JDR Approved</div>
                <div class="fs-4 fw-bold text-success mt-1"><?= (int)$summary['jdr_approved'] ?></div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3">
            <form action="<?= base_url('pending-submissions.php') ?>" method="GET" class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label small fw-semibold text-muted mb-1">Report Year</label>
                    <select class="form-select form-select-sm" name="year_id" onchange="this.form.submit()">
                        <?php foreach ($allYears as $yr): ?>
                            <option value="<?= (int)$yr['id'] ?>" <?= ((int)$yr['id'] === $selectedYearId) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($yr['year_label']) ?><?= ((int)$yr['is_current'] === 1) ? ' (Current)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted mb-1">Department</label>
                    <select class="form-select form-select-sm" name="department_id" onchange="this.form.submit()">
                        <option value="0">All Departments</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= (int)$d['id'] ?>" <?= ((int)$d['id'] === $deptFilter) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold text-muted mb-1">Status Filter</label>
                    <select class="form-select form-select-sm" name="status" onchange="this.form.submit()">
                        <option value="pending_only" <?= $statusFilter === 'pending_only' ? 'selected' : '' ?>>All Pending / Incomplete</option>
                        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Assigned Modules</option>
                        <option value="not_started" <?= $statusFilter === 'not_started' ? 'selected' : '' ?>>Not Started Only</option>
                        <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Draft Only</option>
                        <option value="returned" <?= $statusFilter === 'returned' ? 'selected' : '' ?>>Returned for Revision</option>
                        <option value="pending_hod" <?= $statusFilter === 'pending_hod' ? 'selected' : '' ?>>Pending HOD Review</option>
                        <option value="pending_jdr" <?= $statusFilter === 'pending_jdr' ? 'selected' : '' ?>>Pending JDR Approval</option>
                        <option value="jdr_approved" <?= $statusFilter === 'jdr_approved' ? 'selected' : '' ?>>JDR Approved</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <a href="<?= base_url('pending-submissions.php') ?>" class="btn btn-sm btn-outline-secondary w-100" title="Reset"><i class="bi bi-arrow-counterclockwise"></i></a>
                </div>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>Department</th>
                        <th>Assigned Module</th>
                        <th>Responsible Officer(s)</th>
                        <th>Submission Status</th>
                        <th class="text-end">View</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filteredRows)): ?>
                        <tr>
                            <td colspan="5" class="text-center py-5 text-muted">
                                <i class="bi bi-check2-circle fs-1 text-success d-block mb-2 opacity-75"></i>
                                No pending items match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($filteredRows as $row): ?>
                            <?php
                                $sub = $row['submission'];
                                $sk  = $row['status_key'];
                            ?>
                            <tr class="<?= $sk === 'not_started' ? 'table-danger bg-opacity-10' : ($sk === 'returned' ? 'table-warning bg-opacity-10' : '') ?>">
                                <td>
                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($row['dept_name']) ?></div>
                                    <?php if ($row['is_jdr_dept']): ?>
                                        <span class="badge arms-badge-jdr fs-9 mt-1">Reports to JDR</span>
                                    <?php else: ?>
                                        <span class="badge bg-light text-secondary border fs-9 mt-1">Via HOD / Incharge</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['parent_name'] !== ''): ?>
                                        <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($row['parent_name']) ?></div>
                                    <?php endif; ?>
                                    <div class="fw-semibold text-dark small"><?= htmlspecialchars($row['module_name']) ?></div>
                                    <?php if (!$row['form_published']): ?>
                                        <span class="badge bg-secondary-subtle text-secondary border fs-9 mt-1">Form Not Published</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <?php if ($sub): ?>
                                        <div class="fw-semibold text-dark"><?= htmlspecialchars($sub['user_name']) ?></div>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($sub['user_email']) ?></div>
                                    <?php elseif (!empty($row['officer_names'])): ?>
                                        <div class="text-dark"><?= htmlspecialchars(implode(', ', $row['officer_names'])) ?></div>
                                    <?php else: ?>
                                        <span class="text-muted fst-italic">No active officer registered</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($sk === 'not_started'): ?>
                                        <span class="badge bg-danger"><i class="bi bi-exclamation-circle me-1"></i>Not Started</span>
                                    <?php elseif ($sk === 'draft'): ?>
                                        <span class="badge bg-secondary"><i class="bi bi-pencil me-1"></i>Draft (Not Submitted)</span>
                                    <?php elseif ($sk === 'returned'): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger border-opacity-25"><i class="bi bi-arrow-counterclockwise me-1"></i>Returned for Revision</span>
                                    <?php elseif ($sk === 'pending_hod'): ?>
                                        <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Pending HOD Review</span>
                                    <?php elseif ($sk === 'pending_jdr'): ?>
                                        <span class="badge bg-info text-dark"><i class="bi bi-clock-history me-1"></i>Pending JDR Approval</span>
                                    <?php else: ?>
                                        <span class="badge bg-success"><i class="bi bi-check-circle-fill me-1"></i>JDR Approved</span>
                                    <?php endif; ?>
                                    <?php if ($row['has_pending_req']): ?>
                                        <div class="mt-1">
                                            <a href="<?= base_url('director-requests.php?status=pending') ?>" class="badge bg-warning-subtle text-warning-emphasis border border-warning text-decoration-none fs-9">
                                                <i class="bi bi-envelope-exclamation me-1"></i>Director Approval Requested
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <?php if ($sub): ?>
                                        <a href="<?= base_url('submission-details.php?id=' . (int)$sub['id']) ?>" class="btn btn-sm btn-outline-primary">
                                            View Submission
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted fs-9">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
