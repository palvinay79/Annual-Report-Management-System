<?php
/**
 * Admin Submission Management (Admin Only)
 * Search, filter, sort, inspect, reopen/lock, and export submissions (individual, bulk, or all) as DOCX.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin();
$db = getDb();
$csrfToken = get_csrf_token();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $adminUser = get_current_user_data();
    if ($adminUser && !empty($adminUser['id'])) {
        mark_admin_submissions_seen((int)$adminUser['id']);
    }
}

$moduleId = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
$module   = null;

if ($moduleId > 0) {
    $stmtMod = $db->prepare("SELECT * FROM modules WHERE id = :id LIMIT 1");
    $stmtMod->execute([':id' => $moduleId]);
    $module = $stmtMod->fetch();
    if (!$module) {
        redirect('modules.php?error=Module+not+found');
    }
}

// Handle Admin Actions: Reopen / Lock Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('module-submissions.php' . ($moduleId ? "?module_id={$moduleId}&error=" : '?error=') . urlencode('Security token expired.'));
    }

    $subId  = (int)($_POST['submission_id'] ?? 0);
    $action = trim($_POST['action']);
    $now    = date('Y-m-d H:i:s');

    if ($subId > 0) {
        if ($action === 'reopen_submission') {
            $stmtChkYr = $db->prepare("
                SELECT ay.is_current, ay.year_label
                FROM form_submissions s
                LEFT JOIN annual_years ay ON ay.id = s.annual_year_id
                WHERE s.id = :id LIMIT 1
            ");
            $stmtChkYr->execute([':id' => $subId]);
            $yrRow = $stmtChkYr->fetch();
            if ($yrRow && $yrRow['is_current'] !== null && (int)$yrRow['is_current'] !== 1) {
                $qs = $moduleId ? "module_id={$moduleId}&" : '';
                redirect("module-submissions.php?{$qs}error=" . urlencode('Previous annual year reports (' . $yrRow['year_label'] . ') are permanently read-only and cannot be reopened.'));
            }
            $db->prepare("UPDATE form_submissions SET status = 'reopened', is_editable = 1, updated_at = :uat WHERE id = :id")
               ->execute([':uat' => $now, ':id' => $subId]);
            $msg = 'Submission #' . format_submission_code($subId) . ' reopened for user editing.';
        } elseif ($action === 'lock_submission') {
            $db->prepare("UPDATE form_submissions SET status = 'submitted', is_editable = 0, updated_at = :uat WHERE id = :id")
               ->execute([':uat' => $now, ':id' => $subId]);
            $msg = 'Submission #' . format_submission_code($subId) . ' locked.';
        }
        $qs = $moduleId ? "module_id={$moduleId}&" : '';
        redirect("module-submissions.php?{$qs}msg=" . urlencode($msg ?? 'Updated'));
    }
}

// Filters & Sorting Parameters
$search     = trim($_GET['q'] ?? '');
$status     = trim($_GET['status'] ?? '');
$yearFilter = !empty($_GET['year_id']) ? (int)$_GET['year_id'] : 0;
$dateFrom   = trim($_GET['date_from'] ?? '');
$dateTo     = trim($_GET['date_to'] ?? '');
$sortBy     = trim($_GET['sort'] ?? 'updated_at');
$sortDir    = strtoupper(trim($_GET['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

// Strict whitelist for ORDER BY
$allowedSortCols = [
    'id'           => 's.id',
    'user_name'    => 'u.full_name',
    'module_name'  => 'm.name',
    'annual_year'  => 'ay.year_label',
    'submitted_at' => 's.submitted_at',
    'updated_at'   => 's.updated_at',
    'status'       => 's.status',
];
$orderColSql = $allowedSortCols[$sortBy] ?? 's.updated_at';

// Build query
$where = ['1=1'];
$params = [];

if ($moduleId > 0) {
    $where[] = 's.module_id = :mid';
    $params[':mid'] = $moduleId;
}

if ($yearFilter > 0) {
    $where[] = 's.annual_year_id = :yid';
    $params[':yid'] = $yearFilter;
}

if ($search !== '') {
    $where[] = '(u.full_name LIKE :q1 OR u.email LIKE :q2 OR CAST(s.id AS CHAR) LIKE :q3)';
    $params[':q1'] = '%' . $search . '%';
    $params[':q2'] = '%' . $search . '%';
    $params[':q3'] = '%' . preg_replace('/[^0-9]/', '', $search) . '%';
    if (preg_replace('/[^0-9]/', '', $search) === '') {
        $where[count($where) - 1] = '(u.full_name LIKE :q1 OR u.email LIKE :q2)';
        unset($params[':q3']);
    }
}

if (in_array($status, ['draft', 'pending_hod', 'returned_by_hod', 'forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved', 'submitted', 'reopened'], true)) {
    $where[] = 's.status = :status';
    $params[':status'] = $status;
}

if ($dateFrom !== '') {
    $where[] = 'COALESCE(s.submitted_at, s.updated_at) >= :dfrom';
    $params[':dfrom'] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $where[] = 'COALESCE(s.submitted_at, s.updated_at) <= :dto';
    $params[':dto'] = $dateTo . ' 23:59:59';
}

$sql = "
    SELECT s.*,
           u.full_name AS user_name, u.email AS user_email, u.designation AS user_desig,
           d.name AS department_name,
           m.name AS module_name, m.code AS module_code,
           ay.year_label AS annual_year_label, ay.is_current AS annual_year_is_current,
           hod.full_name AS hod_reviewer_name,
           jdr.full_name AS jdr_reviewer_name
    FROM form_submissions s
    JOIN users u ON s.user_id = u.id
    LEFT JOIN departments d ON d.id = u.department_id
    JOIN modules m ON s.module_id = m.id
    LEFT JOIN annual_years ay ON s.annual_year_id = ay.id
    LEFT JOIN users hod ON hod.id = s.hod_reviewed_by
    LEFT JOIN users jdr ON jdr.id = s.jdr_reviewed_by
    WHERE " . implode(' AND ', $where) . "
    ORDER BY {$orderColSql} {$sortDir}, s.id DESC
";

$stmtSubs = $db->prepare($sql);
$stmtSubs->execute($params);
$submissions = $stmtSubs->fetchAll();

// Fetch all modules and annual years for quick filter dropdowns
$allModules = $db->query("SELECT id, name, code FROM modules ORDER BY name ASC")->fetchAll();
$allYears   = get_all_annual_years(false);

// Helper for sortable column links
function sort_link(string $colKey, string $label, string $currentSort, string $currentDir): string {
    $nextDir = ($currentSort === $colKey && $currentDir === 'ASC') ? 'DESC' : 'ASC';
    $qs = $_GET;
    $qs['sort'] = $colKey;
    $qs['dir']  = $nextDir;
    $icon = '';
    if ($currentSort === $colKey) {
        $icon = ($currentDir === 'ASC') ? ' <i class="bi bi-caret-up-fill text-primary"></i>' : ' <i class="bi bi-caret-down-fill text-primary"></i>';
    }
    return '<a href="?' . htmlspecialchars(http_build_query($qs)) . '" class="text-decoration-none text-reset">' . htmlspecialchars($label) . $icon . '</a>';
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <a href="<?= base_url('modules.php') ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Modules
                </a>
                <?php if ($module): ?>
                    <span class="text-muted fs-8">/</span>
                    <span class="badge bg-light text-secondary border font-monospace"><?= htmlspecialchars($module['code']) ?></span>
                <?php endif; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1 d-flex align-items-center">
                <i class="bi bi-inbox-fill text-primary me-2"></i>
                <?= $module ? 'Submissions: ' . htmlspecialchars($module['name']) : 'All Module Submissions' ?>
            </h2>
            <p class="text-muted mb-0">Inspect user responses, manage editing permissions, and export professional DOCX documents.</p>
        </div>

        <div class="d-flex flex-wrap gap-2">
            <?php if ($module): ?>
                <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-pencil-square me-1"></i> Manage Form
                </a>
                <a href="<?= base_url('module-users.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-people-fill me-1"></i> View Users
                </a>
                <a href="<?= base_url('module-view.php?module_id=' . $moduleId . '&preview=1') ?>" target="_blank" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-eye me-1"></i> Preview Form
                </a>
                <?php if (!empty($submissions)): ?>
                    <a href="<?= base_url('export-docx.php?module_id=' . $moduleId . '&export_all=1&status=' . urlencode($status) . '&q=' . urlencode($search) . ($yearFilter > 0 ? '&year_id=' . $yearFilter : '')) ?>"
                       class="btn btn-success btn-sm shadow-sm">
                        <i class="bi bi-file-earmark-word-fill me-1"></i> Export All Module Submissions (DOCX)
                    </a>
                <?php endif; ?>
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

    <!-- Search, Filter & Sort Toolbar -->
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body p-3">
            <form method="GET" action="<?= base_url('module-submissions.php') ?>" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Module</label>
                    <select class="form-select form-select-sm" name="module_id">
                        <option value="0">All Modules</option>
                        <?php foreach ($allModules as $am): ?>
                            <option value="<?= (int)$am['id'] ?>" <?= $moduleId === (int)$am['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($am['name']) ?> (<?= htmlspecialchars($am['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Annual Year</label>
                    <select class="form-select form-select-sm" name="year_id">
                        <option value="0">All Years</option>
                        <?php foreach ($allYears as $yr): ?>
                            <option value="<?= (int)$yr['id'] ?>" <?= $yearFilter === (int)$yr['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($yr['year_label']) ?><?= ((int)$yr['is_current'] === 1) ? ' (Current)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Search User / Email / ID</label>
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Name, email, or ID...">
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Status</label>
                    <select class="form-select form-select-sm" name="status">
                        <option value="">All Statuses</option>
                        <option value="jdr_approved" <?= $status === 'jdr_approved' ? 'selected' : '' ?>>Approved by JDR</option>
                        <option value="returned_by_jdr" <?= $status === 'returned_by_jdr' ? 'selected' : '' ?>>Returned by JDR</option>
                        <option value="forwarded_to_jdr" <?= $status === 'forwarded_to_jdr' ? 'selected' : '' ?>>Pending JDR Approval</option>
                        <option value="pending_hod" <?= $status === 'pending_hod' ? 'selected' : '' ?>>Pending HOD / Incharge</option>
                        <option value="returned_by_hod" <?= $status === 'returned_by_hod' ? 'selected' : '' ?>>Returned by HOD / Incharge</option>
                        <option value="draft" <?= $status === 'draft' ? 'selected' : '' ?>>Draft</option>
                        <option value="reopened" <?= $status === 'reopened' ? 'selected' : '' ?>>Reopened</option>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Date From</label>
                    <input type="date" class="form-control form-control-sm" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Date To</label>
                    <input type="date" class="form-control form-control-sm" name="date_to" value="<?= htmlspecialchars($dateTo) ?>">
                </div>

                <div class="col-12 d-flex justify-content-between align-items-center pt-2">
                    <div class="text-muted fs-8">
                        Showing <strong><?= count($submissions) ?></strong> submission record(s)
                    </div>
                    <div class="d-flex gap-2">
                        <a href="<?= base_url('module-submissions.php' . ($moduleId ? '?module_id=' . $moduleId : '')) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
                        <button type="submit" class="btn btn-sm btn-primary px-3"><i class="bi bi-funnel-fill me-1"></i>Apply Filters</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Submissions Data Table + Bulk Export Form -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="bi bi-table text-primary me-2"></i>Submissions Registry
            </h6>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small" id="selected-count-label">0 selected</span>
                <button type="button" id="btn-bulk-export" class="btn btn-sm btn-outline-primary fw-semibold" disabled>
                    <i class="bi bi-file-earmark-word me-1"></i> Export Selected (DOCX)
                </button>
            </div>
        </div>

        <form id="bulk-export-form" action="<?= base_url('export-docx.php') ?>" method="POST">
            <input type="hidden" name="module_id" value="<?= $moduleId ?>">
        </form>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th style="width: 40px;">
                            <input class="form-check-input" type="checkbox" id="select-all-subs" title="Select All">
                        </th>
                        <th><?= sort_link('id', 'Submission ID', $sortBy, $sortDir) ?></th>
                        <th><?= sort_link('user_name', 'Nodal Officer / Dept', $sortBy, $sortDir) ?></th>
                        <th>User Email</th>
                        <th><?= sort_link('module_name', 'Module Name', $sortBy, $sortDir) ?></th>
                        <th><?= sort_link('annual_year', 'Report Year', $sortBy, $sortDir) ?></th>
                        <th><?= sort_link('submitted_at', 'Submission Date', $sortBy, $sortDir) ?></th>
                        <th><?= sort_link('updated_at', 'Last Updated', $sortBy, $sortDir) ?></th>
                        <th><?= sort_link('status', 'Status & HOD Review', $sortBy, $sortDir) ?></th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($submissions)): ?>
                        <tr>
                            <td colspan="10" class="text-center py-5 text-muted">
                                <i class="bi bi-inbox fs-1 text-secondary opacity-50 d-block mb-2"></i>
                                No submissions matched your criteria.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($submissions as $s): ?>
                            <?php
                                $stMeta  = get_submission_status_meta($s['status']);
                                $subCode = format_submission_code((int)$s['id']);
                            ?>
                            <tr>
                                <td>
                                    <input class="form-check-input sub-checkbox" type="checkbox" value="<?= (int)$s['id'] ?>">
                                </td>
                                <td>
                                    <span class="badge bg-light text-primary border font-monospace"><?= $subCode ?></span>
                                </td>
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($s['user_name']) ?></div>
                                    <?php if (!empty($s['department_name'])): ?>
                                        <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($s['department_name']) ?></div>
                                    <?php elseif (!empty($s['user_desig'])): ?>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($s['user_desig']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <code class="small"><?= htmlspecialchars($s['user_email']) ?></code>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark small"><?= htmlspecialchars($s['module_name']) ?></div>
                                    <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($s['module_code']) ?></span>
                                </td>
                                <td>
                                    <?php if (!empty($s['annual_year_label'])): ?>
                                        <span class="badge <?= ((int)($s['annual_year_is_current'] ?? 0) === 1) ? 'bg-primary-subtle text-primary border border-primary border-opacity-25' : 'bg-secondary-subtle text-secondary border' ?>">
                                            <i class="bi bi-calendar-event me-1"></i><?= htmlspecialchars($s['annual_year_label']) ?>
                                        </span>
                                        <?php if ((int)($s['annual_year_is_current'] ?? 0) === 1): ?>
                                            <div class="text-success fs-9 fw-semibold mt-1">Current Year</div>
                                        <?php else: ?>
                                            <div class="text-muted fs-9 mt-1">Archived</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted small">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-muted fs-8">
                                    <?= !empty($s['submitted_at']) ? format_datetime($s['submitted_at']) : '<span class="fst-italic">Not finalized</span>' ?>
                                </td>
                                <td class="text-muted fs-8">
                                    <?= format_datetime($s['updated_at']) ?>
                                </td>
                                <td>
                                    <span class="badge <?= $stMeta['badge'] ?>">
                                        <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                    </span>
                                    <?php if (!empty($s['hod_reviewer_name'])): ?>
                                        <div class="text-muted fs-9 mt-1">HOD: <?= htmlspecialchars($s['hod_reviewer_name']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($s['hod_remarks'])): ?>
                                        <div class="text-secondary fs-9 text-truncate" style="max-width: 170px;" title="<?= htmlspecialchars($s['hod_remarks']) ?>">
                                            "<?= htmlspecialchars($s['hod_remarks']) ?>"
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!empty($s['jdr_reviewer_name'])): ?>
                                        <div class="text-warning-emphasis fs-9 mt-1">JDR: <?= htmlspecialchars($s['jdr_reviewer_name']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($s['jdr_remarks'])): ?>
                                        <div class="text-secondary fs-9 text-truncate" style="max-width: 170px;" title="<?= htmlspecialchars($s['jdr_remarks']) ?>">
                                            "<?= htmlspecialchars($s['jdr_remarks']) ?>"
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= base_url('submission-details.php?id=' . $s['id']) ?>" class="btn btn-sm btn-outline-primary" title="View Details">
                                            <i class="bi bi-eye-fill me-1"></i>View Details
                                        </a>
                                        <a href="<?= base_url('export-docx.php?submission_id=' . $s['id']) ?>" class="btn btn-sm btn-outline-success" title="Export DOCX">
                                            <i class="bi bi-file-earmark-word-fill me-1"></i>DOCX
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const selectAll = document.getElementById('select-all-subs');
    const checkboxes = Array.from(document.querySelectorAll('.sub-checkbox'));
    const bulkBtn = document.getElementById('btn-bulk-export');
    const bulkForm = document.getElementById('bulk-export-form');
    const countLabel = document.getElementById('selected-count-label');

    function updateBulkUI() {
        const selected = checkboxes.filter(cb => cb.checked);
        if (countLabel) countLabel.textContent = selected.length + ' selected';
        if (bulkBtn) bulkBtn.disabled = selected.length === 0;
        if (selectAll) {
            selectAll.checked = checkboxes.length > 0 && selected.length === checkboxes.length;
        }
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checkboxes.forEach(cb => cb.checked = selectAll.checked);
            updateBulkUI();
        });
    }

    checkboxes.forEach(cb => cb.addEventListener('change', updateBulkUI));

    if (bulkBtn && bulkForm) {
        bulkBtn.addEventListener('click', function () {
            // Clear old hidden inputs except module_id
            bulkForm.querySelectorAll('input[name="submission_ids[]"]').forEach(el => el.remove());
            checkboxes.filter(cb => cb.checked).forEach(cb => {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'submission_ids[]';
                inp.value = cb.value;
                bulkForm.appendChild(inp);
            });
            bulkForm.submit();
        });
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
