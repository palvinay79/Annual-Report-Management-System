<?php
/**
 * Admin Submission Management (Admin Only)
 * Search, filter, sort, inspect, reopen/lock, and export submissions (individual, bulk, or all) as DOCX.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin_or_director();
$db = getDb();
$isAdmin = is_admin();
$isDirector = is_director();
$csrfToken = get_csrf_token();
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $isAdmin) {
    $adminUser = get_current_user_data();
    if ($adminUser && !empty($adminUser['id'])) {
        mark_admin_submissions_seen((int)$adminUser['id']);
    }
}

$moduleId     = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
$departmentId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$viewMode     = trim($_GET['view'] ?? 'module');
if (!in_array($viewMode, ['module', 'department', 'table'], true)) {
    $viewMode = 'module';
}
$module       = null;

if ($moduleId > 0) {
    $stmtMod = $db->prepare("
        SELECT m.*, pm.name AS parent_module_name
        FROM modules m
        LEFT JOIN modules pm ON pm.id = m.parent_id
        WHERE m.id = :id
        LIMIT 1
    ");
    $stmtMod->execute([':id' => $moduleId]);
    $module = $stmtMod->fetch();
    if (!$module) {
        redirect('modules.php?error=Module+not+found');
    }
}

// Handle Admin Actions: Reopen / Lock Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!$isAdmin) {
        redirect('module-submissions.php' . ($moduleId ? "?module_id={$moduleId}&error=" : '?error=') . urlencode('Director account has view-only access and cannot modify submissions.'));
    }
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
    $where[] = '(s.module_id = :mid OR m.parent_id = :mid2)';
    $params[':mid'] = $moduleId;
    $params[':mid2'] = $moduleId;
}

if ($departmentId > 0) {
    $where[] = 'u.department_id = :did';
    $params[':did'] = $departmentId;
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
           u.full_name AS user_name, u.email AS user_email, u.designation AS user_desig, u.department_id AS user_dept_id,
           d.name AS department_name, d.code AS department_code, d.reports_to AS department_reports_to,
           m.name AS module_name, m.code AS module_code, m.icon AS module_icon, m.parent_id AS module_parent_id, m.display_order AS module_display_order,
           pm.name AS parent_module_name, pm.display_order AS parent_display_order,
           ay.year_label AS annual_year_label, ay.is_current AS annual_year_is_current,
           hod.full_name AS hod_reviewer_name,
           jdr.full_name AS jdr_reviewer_name
    FROM form_submissions s
    JOIN users u ON s.user_id = u.id
    LEFT JOIN departments d ON d.id = u.department_id
    JOIN modules m ON s.module_id = m.id
    LEFT JOIN modules pm ON pm.id = m.parent_id
    LEFT JOIN annual_years ay ON s.annual_year_id = ay.id
    LEFT JOIN users hod ON hod.id = s.hod_reviewed_by
    LEFT JOIN users jdr ON jdr.id = s.jdr_reviewed_by
    WHERE " . implode(' AND ', $where) . "
    ORDER BY {$orderColSql} {$sortDir}, s.id DESC
";

$stmtSubs = $db->prepare($sql);
$stmtSubs->execute($params);
$submissions = $stmtSubs->fetchAll();

// Group submissions for By Module and By Department views
$groupedByModule = [];
$groupedByDept   = [];
foreach ($submissions as $s) {
    $mKey = (int)$s['module_id'];
    if (!isset($groupedByModule[$mKey])) {
        $groupedByModule[$mKey] = [
            'id'            => $mKey,
            'name'          => $s['module_name'],
            'parent_name'   => $s['parent_module_name'] ?? '',
            'display_order' => (int)($s['module_display_order'] ?? 0),
            'parent_order'  => $s['parent_module_name'] ? (int)($s['parent_display_order'] ?? 0) : (int)($s['module_display_order'] ?? 0),
            'code'          => $s['module_code'],
            'icon'          => $s['module_icon'] ?: 'bi-box-seam',
            'depts'         => [],
            'jdr_approved'  => 0,
            'pending'       => 0,
            'items'         => [],
        ];
    }
    $groupedByModule[$mKey]['items'][] = $s;
    $deptLabel = !empty($s['department_name']) ? $s['department_name'] : 'Unassigned';
    $groupedByModule[$mKey]['depts'][$deptLabel] = true;
    if ($s['status'] === 'jdr_approved') {
        $groupedByModule[$mKey]['jdr_approved']++;
    } elseif (in_array($s['status'], ['pending_hod', 'submitted', 'forwarded_to_jdr'], true)) {
        $groupedByModule[$mKey]['pending']++;
    }

    $dKey = !empty($s['user_dept_id']) ? (int)$s['user_dept_id'] : 0;
    if (!isset($groupedByDept[$dKey])) {
        $groupedByDept[$dKey] = [
            'id'           => $dKey,
            'name'         => $deptLabel,
            'is_jdr_dept'  => is_jdr_department($dKey ?: null, $s['department_code'] ?? null, $s['department_name'] ?? null, $s['department_reports_to'] ?? null),
            'modules'      => [],
            'jdr_approved' => 0,
            'pending'      => 0,
            'items'        => [],
        ];
    }
    $groupedByDept[$dKey]['items'][] = $s;
    $groupedByDept[$dKey]['modules'][$mKey] = true;
    if ($s['status'] === 'jdr_approved') {
        $groupedByDept[$dKey]['jdr_approved']++;
    } elseif (in_array($s['status'], ['pending_hod', 'submitted', 'forwarded_to_jdr'], true)) {
        $groupedByDept[$dKey]['pending']++;
    }
}
uasort($groupedByModule, static function ($a, $b) {
    if ($a['parent_order'] !== $b['parent_order']) {
        return $a['parent_order'] <=> $b['parent_order'];
    }
    $pa = $a['parent_name'] !== '' ? $a['parent_name'] : $a['name'];
    $pb = $b['parent_name'] !== '' ? $b['parent_name'] : $b['name'];
    $cmp = strcasecmp($pa, $pb);
    if ($cmp !== 0) return $cmp;
    $sa = $a['parent_name'] !== '' ? 1 : 0;
    $sb = $b['parent_name'] !== '' ? 1 : 0;
    if ($sa !== $sb) return $sa <=> $sb;
    if ($a['display_order'] !== $b['display_order']) {
        return $a['display_order'] <=> $b['display_order'];
    }
    return strcasecmp($a['name'], $b['name']);
});
uasort($groupedByDept, static fn($a, $b) => strcasecmp($a['name'], $b['name']));

// Fetch all modules (ordered by parent/child), departments, and annual years for filter dropdowns
$allModules     = get_modules_with_parent(false);
$allDepartments = $db->query("SELECT id, name, is_active FROM departments ORDER BY name ASC")->fetchAll();
$allYears       = get_all_annual_years(false);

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

function view_mode_url(string $mode): string {
    $qs = $_GET;
    $qs['view'] = $mode;
    return '?' . http_build_query($qs);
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
                <?php if ($module && !empty($module['parent_module_name'])): ?>
                    <span class="text-muted fs-8">/</span>
                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                        <i class="bi bi-layers me-1"></i><?= htmlspecialchars($module['parent_module_name']) ?>
                    </span>
                <?php endif; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1 d-flex align-items-center">
                <i class="bi bi-inbox-fill text-primary me-2"></i>
                <?= $module ? 'Submissions: ' . htmlspecialchars($module['name']) : 'All Module Submissions' ?>
            </h2>
            <p class="text-muted mb-0">Inspect user responses, manage editing permissions, and export professional DOCX documents.</p>
        </div>

        <div class="d-flex flex-wrap gap-2">
            <button type="button"
                    class="btn btn-success btn-sm shadow-sm"
                    data-bs-toggle="modal"
                    data-bs-target="#exportReportModal"
                    data-export-module-id="0"
                    data-export-module-name="Full Annual Report">
                <i class="bi bi-file-earmark-word-fill me-1"></i> Export Annual Report
            </button>
            <?php if (!$isAdmin): ?>
                <span class="badge bg-dark-subtle text-dark border fw-semibold py-2 px-2">
                    <i class="bi bi-eye-fill me-1"></i>View-Only Mode
                </span>
            <?php endif; ?>
            <?php if ($module): ?>
                <button type="button"
                        class="btn btn-outline-success btn-sm"
                        data-bs-toggle="modal"
                        data-bs-target="#exportReportModal"
                        data-export-module-id="<?= $moduleId ?>"
                        data-export-module-name="<?= htmlspecialchars($module['name'], ENT_QUOTES) ?>">
                    <i class="bi bi-file-earmark-text me-1"></i> Export Module Report
                </button>
                <?php if ($isAdmin): ?>
                    <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-pencil-square me-1"></i> Manage Form
                    </a>
                    <a href="<?= base_url('module-users.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-people-fill me-1"></i> View Users
                    </a>
                    <a href="<?= base_url('module-view.php?module_id=' . $moduleId . '&preview=1') ?>" target="_blank" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-eye me-1"></i> Preview Form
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

    <!-- Search, Filter & View Mode Toolbar -->
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body p-3">
            <form method="GET" action="<?= base_url('module-submissions.php') ?>" class="row g-2 align-items-end">
                <input type="hidden" name="view" value="<?= htmlspecialchars($viewMode) ?>">
                <div class="col-md-3 col-lg-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Module / Sub-Module</label>
                    <select class="form-select form-select-sm" name="module_id">
                        <option value="0">All Modules</option>
                        <?php foreach ($allModules as $am): ?>
                            <option value="<?= (int)$am['id'] ?>" <?= $moduleId === (int)$am['id'] ? 'selected' : '' ?>>
                                <?= !empty($am['parent_module_name']) ? '&#8627; ' . htmlspecialchars($am['name']) . ' (' . htmlspecialchars($am['parent_module_name']) . ')' : htmlspecialchars($am['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3 col-lg-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Department</label>
                    <select class="form-select form-select-sm" name="department_id">
                        <option value="0">All Departments</option>
                        <?php foreach ($allDepartments as $ad): ?>
                            <option value="<?= (int)$ad['id'] ?>" <?= $departmentId === (int)$ad['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ad['name']) ?><?= ((int)$ad['is_active'] !== 1) ? ' [Inactive]' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3 col-lg-2">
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

                <div class="col-md-3 col-lg-2">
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

                <div class="col-md-4 col-lg-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Search User / Email / ID</label>
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Name, email, or ID...">
                </div>

                <div class="col-md-4 col-lg-1">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">From</label>
                    <input type="date" class="form-control form-control-sm" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                </div>

                <div class="col-md-4 col-lg-1">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">To</label>
                    <input type="date" class="form-control form-control-sm" name="date_to" value="<?= htmlspecialchars($dateTo) ?>">
                </div>

                <div class="col-12 d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top mt-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="btn-group btn-group-sm" role="group" aria-label="View Mode">
                            <a href="<?= htmlspecialchars(view_mode_url('module')) ?>" class="btn <?= $viewMode === 'module' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                <i class="bi bi-boxes me-1"></i>By Module
                            </a>
                            <a href="<?= htmlspecialchars(view_mode_url('department')) ?>" class="btn <?= $viewMode === 'department' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                <i class="bi bi-buildings me-1"></i>By Department
                            </a>
                            <a href="<?= htmlspecialchars(view_mode_url('table')) ?>" class="btn <?= $viewMode === 'table' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                <i class="bi bi-table me-1"></i>All Records
                            </a>
                        </div>
                        <span class="text-muted fs-8 ms-1">
                            Showing <strong><?= count($submissions) ?></strong> submission(s) across <strong><?= count($groupedByModule) ?></strong> module(s) &amp; <strong><?= count($groupedByDept) ?></strong> department(s)
                        </span>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="text-muted small" id="selected-count-label">0 selected</span>
                        <button type="button" id="btn-bulk-export" class="btn btn-sm btn-outline-success fw-semibold" disabled>
                            <i class="bi bi-file-earmark-word me-1"></i> Export Selected
                        </button>
                        <a href="<?= base_url('module-submissions.php?view=' . urlencode($viewMode)) ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
                        <button type="submit" class="btn btn-sm btn-primary px-3"><i class="bi bi-funnel-fill me-1"></i>Apply</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <form id="bulk-export-form" action="<?= base_url('export-docx.php') ?>" method="POST">
        <input type="hidden" name="module_id" value="<?= $moduleId ?>">
    </form>

    <?php if (empty($submissions)): ?>
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-body text-center py-5 text-muted">
                <i class="bi bi-inbox fs-1 text-secondary opacity-50 d-block mb-2"></i>
                <div class="fw-semibold text-dark mb-1">No submissions matched your criteria</div>
                <p class="small mb-0">Try changing your module, department, year, or status filter.</p>
            </div>
        </div>

    <?php elseif ($viewMode === 'module'): ?>
        <!-- ================= GROUPED BY MODULE VIEW ================= -->
        <div class="d-flex flex-column gap-4">
            <?php foreach ($groupedByModule as $grp): ?>
                <div class="card border-0 shadow-sm rounded-3 overflow-hidden">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="rounded bg-primary bg-opacity-10 text-primary p-2 lh-1">
                                <i class="bi <?= htmlspecialchars($grp['icon']) ?> fs-5"></i>
                            </span>
                            <div>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <?php if (!empty($grp['parent_name'])): ?>
                                        <span class="badge bg-secondary-subtle text-secondary border fs-9">
                                            <?= htmlspecialchars($grp['parent_name']) ?>
                                        </span>
                                        <i class="bi bi-chevron-right text-muted fs-9"></i>
                                    <?php endif; ?>
                                    <h6 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($grp['name']) ?></h6>
                                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 fs-9">
                                        <?= count($grp['depts']) ?> Department<?= count($grp['depts']) === 1 ? '' : 's' ?>
                                    </span>
                                    <span class="badge bg-light text-dark border fs-9">
                                        <?= count($grp['items']) ?> Submission<?= count($grp['items']) === 1 ? '' : 's' ?>
                                    </span>
                                    <?php if ($grp['jdr_approved'] > 0): ?>
                                        <span class="badge bg-success-subtle text-success border border-success border-opacity-25 fs-9">
                                            <i class="bi bi-patch-check-fill me-1"></i><?= $grp['jdr_approved'] ?> JDR Approved
                                        </span>
                                    <?php endif; ?>
                                    <?php if ($grp['pending'] > 0): ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25 fs-9">
                                            <?= $grp['pending'] ?> In Review
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <button type="button"
                                    class="btn btn-sm btn-outline-success"
                                    data-bs-toggle="modal"
                                    data-bs-target="#exportReportModal"
                                    data-export-module-id="<?= (int)$grp['id'] ?>"
                                    data-export-module-name="<?= htmlspecialchars($grp['name'], ENT_QUOTES) ?>">
                                <i class="bi bi-file-earmark-word-fill me-1"></i>Export Module Report
                            </button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 40px;">
                                        <input class="form-check-input group-select-all" type="checkbox" data-group="mod-<?= $grp['id'] ?>" title="Select All in Module">
                                    </th>
                                    <th>Department / Route</th>
                                    <th>Nodal Officer</th>
                                    <th>Year</th>
                                    <th>Last Updated</th>
                                    <th>Status &amp; Review</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($grp['items'] as $s): ?>
                                    <?php
                                        $stMeta = get_submission_status_meta($s['status']);
                                        $subCode = format_submission_code((int)$s['id']);
                                        $isDirectJdr = is_jdr_department((int)($s['user_dept_id'] ?? 0), $s['department_code'] ?? null, $s['department_name'] ?? null, $s['department_reports_to'] ?? null);
                                    ?>
                                    <tr>
                                        <td>
                                            <input class="form-check-input sub-checkbox" data-group="mod-<?= $grp['id'] ?>" type="checkbox" value="<?= (int)$s['id'] ?>">
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark"><?= htmlspecialchars($s['department_name'] ?: 'Unassigned') ?></div>
                                            <?php if ($isDirectJdr): ?>
                                                <span class="badge arms-badge-jdr fs-9 mt-1"><i class="bi bi-arrow-right-circle me-1"></i>Direct to JDR Incharge</span>
                                            <?php else: ?>
                                                <span class="badge bg-light text-secondary border fs-9 mt-1"><i class="bi bi-diagram-3 me-1"></i>Via HOD / Incharge</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="fw-semibold text-dark small"><?= htmlspecialchars($s['user_name']) ?></div>
                                            <div class="text-muted fs-9"><code><?= htmlspecialchars($s['user_email']) ?></code> &bull; <?= $subCode ?></div>
                                        </td>
                                        <td>
                                            <?php if (!empty($s['annual_year_label'])): ?>
                                                <span class="badge <?= ((int)($s['annual_year_is_current'] ?? 0) === 1) ? 'bg-primary-subtle text-primary border border-primary border-opacity-25' : 'bg-secondary-subtle text-secondary border' ?>">
                                                    <?= htmlspecialchars($s['annual_year_label']) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted small">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-muted fs-8"><?= format_datetime($s['updated_at']) ?></td>
                                        <td>
                                            <span class="badge <?= $stMeta['badge'] ?>">
                                                <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                            </span>
                                            <?php if (!empty($s['hod_remarks'])): ?>
                                                <div class="text-secondary fs-9 text-truncate mt-1" style="max-width: 190px;" title="<?= htmlspecialchars($s['hod_remarks']) ?>">
                                                    <strong>HOD:</strong> <?= htmlspecialchars($s['hod_remarks']) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($s['jdr_remarks'])): ?>
                                                <div class="fs-9 text-truncate mt-1 <?= $s['status'] === 'returned_by_jdr' ? 'text-danger' : 'text-success' ?>" style="max-width: 190px;" title="<?= htmlspecialchars($s['jdr_remarks']) ?>">
                                                    <strong>JDR:</strong> <?= htmlspecialchars($s['jdr_remarks']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <a href="<?= base_url('submission-details.php?id=' . (int)$s['id']) ?>" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-eye-fill me-1"></i>View Details
                                                </a>
                                                <a href="<?= base_url('export-docx.php?submission_id=' . (int)$s['id']) ?>" class="btn btn-sm btn-outline-success" title="Export DOCX">
                                                    <i class="bi bi-file-earmark-word-fill"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    <?php elseif ($viewMode === 'department'): ?>
        <!-- ================= GROUPED BY DEPARTMENT VIEW ================= -->
        <div class="d-flex flex-column gap-4">
            <?php foreach ($groupedByDept as $dGrp): ?>
                <div class="card border-0 shadow-sm rounded-3 overflow-hidden">
                    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="rounded bg-primary bg-opacity-10 text-primary p-2 lh-1">
                                <i class="bi bi-building-fill fs-5"></i>
                            </span>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h6 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($dGrp['name']) ?></h6>
                                <?php if ($dGrp['is_jdr_dept']): ?>
                                    <span class="badge arms-badge-jdr fs-9"><i class="bi bi-arrow-right-circle me-1"></i>Direct to JDR Incharge</span>
                                <?php endif; ?>
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 fs-9">
                                    <?= count($dGrp['modules']) ?> Module<?= count($dGrp['modules']) === 1 ? '' : 's' ?>
                                </span>
                                <span class="badge bg-light text-dark border fs-9">
                                    <?= count($dGrp['items']) ?> Submission<?= count($dGrp['items']) === 1 ? '' : 's' ?>
                                </span>
                                <?php if ($dGrp['jdr_approved'] > 0): ?>
                                    <span class="badge bg-success-subtle text-success border border-success border-opacity-25 fs-9">
                                        <i class="bi bi-patch-check-fill me-1"></i><?= $dGrp['jdr_approved'] ?> JDR Approved
                                    </span>
                                <?php endif; ?>
                                <?php if ($dGrp['pending'] > 0): ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25 fs-9">
                                        <?= $dGrp['pending'] ?> In Review
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($dGrp['id'] > 0): ?>
                            <a href="<?= base_url('assignments.php?department_id=' . $dGrp['id']) ?>" class="btn btn-sm btn-outline-secondary">
                                <i class="bi bi-boxes me-1"></i>Department Modules
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="width: 40px;">
                                        <input class="form-check-input group-select-all" type="checkbox" data-group="dept-<?= $dGrp['id'] ?>" title="Select All in Department">
                                    </th>
                                    <th>Module</th>
                                    <th>Nodal Officer</th>
                                    <th>Year</th>
                                    <th>Last Updated</th>
                                    <th>Status &amp; Review</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($dGrp['items'] as $s): ?>
                                    <?php
                                        $stMeta = get_submission_status_meta($s['status']);
                                        $subCode = format_submission_code((int)$s['id']);
                                    ?>
                                    <tr>
                                        <td>
                                            <input class="form-check-input sub-checkbox" data-group="dept-<?= $dGrp['id'] ?>" type="checkbox" value="<?= (int)$s['id'] ?>">
                                        </td>
                                        <td>
                                            <?php if (!empty($s['parent_module_name'])): ?>
                                                <div class="text-muted fs-9 fw-semibold"><?= htmlspecialchars($s['parent_module_name']) ?></div>
                                            <?php endif; ?>
                                            <div class="fw-semibold text-dark small">
                                                <i class="bi <?= htmlspecialchars($s['module_icon'] ?: 'bi-box-seam') ?> text-primary me-1"></i>
                                                <?= htmlspecialchars($s['module_name']) ?>
                                            </div>
                                            <div class="text-muted fs-9"><?= $subCode ?></div>
                                        </td>
                                        <td>
                                            <div class="fw-semibold text-dark small"><?= htmlspecialchars($s['user_name']) ?></div>
                                            <div class="text-muted fs-9"><code><?= htmlspecialchars($s['user_email']) ?></code></div>
                                        </td>
                                        <td>
                                            <?php if (!empty($s['annual_year_label'])): ?>
                                                <span class="badge <?= ((int)($s['annual_year_is_current'] ?? 0) === 1) ? 'bg-primary-subtle text-primary border border-primary border-opacity-25' : 'bg-secondary-subtle text-secondary border' ?>">
                                                    <?= htmlspecialchars($s['annual_year_label']) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-muted small">&mdash;</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-muted fs-8"><?= format_datetime($s['updated_at']) ?></td>
                                        <td>
                                            <span class="badge <?= $stMeta['badge'] ?>">
                                                <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                            </span>
                                            <?php if (!empty($s['hod_remarks'])): ?>
                                                <div class="text-secondary fs-9 text-truncate mt-1" style="max-width: 190px;" title="<?= htmlspecialchars($s['hod_remarks']) ?>">
                                                    <strong>HOD:</strong> <?= htmlspecialchars($s['hod_remarks']) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($s['jdr_remarks'])): ?>
                                                <div class="fs-9 text-truncate mt-1 <?= $s['status'] === 'returned_by_jdr' ? 'text-danger' : 'text-success' ?>" style="max-width: 190px;" title="<?= htmlspecialchars($s['jdr_remarks']) ?>">
                                                    <strong>JDR:</strong> <?= htmlspecialchars($s['jdr_remarks']) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <a href="<?= base_url('submission-details.php?id=' . (int)$s['id']) ?>" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-eye-fill me-1"></i>View Details
                                                </a>
                                                <a href="<?= base_url('export-docx.php?submission_id=' . (int)$s['id']) ?>" class="btn btn-sm btn-outline-success" title="Export DOCX">
                                                    <i class="bi bi-file-earmark-word-fill"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

    <?php else: ?>
        <!-- ================= FLAT ALL RECORDS TABLE VIEW ================= -->
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-table text-primary me-2"></i>All Submissions Registry
                </h6>
            </div>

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
                            <th><?= sort_link('status', 'Status & Review', $sortBy, $sortDir) ?></th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($submissions as $s): ?>
                            <?php
                                $stMeta  = get_submission_status_meta($s['status']);
                                $subCode = format_submission_code((int)$s['id']);
                                $isDirectJdr = is_jdr_department((int)($s['user_dept_id'] ?? 0), $s['department_code'] ?? null, $s['department_name'] ?? null, $s['department_reports_to'] ?? null);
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
                                        <div class="text-primary fs-9 fw-semibold">
                                            <?= htmlspecialchars($s['department_name']) ?>
                                            <?php if ($isDirectJdr): ?>
                                                <span class="badge arms-badge-jdr fs-9 ms-1">Direct</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif (!empty($s['user_desig'])): ?>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($s['user_desig']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <code class="small"><?= htmlspecialchars($s['user_email']) ?></code>
                                </td>
                                <td>
                                    <?php if (!empty($s['parent_module_name'])): ?>
                                        <div class="text-muted fs-9 fw-semibold"><?= htmlspecialchars($s['parent_module_name']) ?></div>
                                    <?php endif; ?>
                                    <div class="fw-semibold text-dark small"><?= htmlspecialchars($s['module_name']) ?></div>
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
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const selectAll = document.getElementById('select-all-subs');
    const checkboxes = Array.from(document.querySelectorAll('.sub-checkbox'));
    const groupSelectAlls = Array.from(document.querySelectorAll('.group-select-all'));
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
        groupSelectAlls.forEach(ga => {
            const grp = ga.dataset.group;
            const grpBoxes = checkboxes.filter(cb => cb.dataset.group === grp);
            ga.checked = grpBoxes.length > 0 && grpBoxes.every(cb => cb.checked);
        });
    }

    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checkboxes.forEach(cb => cb.checked = selectAll.checked);
            updateBulkUI();
        });
    }

    groupSelectAlls.forEach(ga => {
        ga.addEventListener('change', function () {
            const grp = ga.dataset.group;
            checkboxes.filter(cb => cb.dataset.group === grp).forEach(cb => cb.checked = ga.checked);
            updateBulkUI();
        });
    });

    checkboxes.forEach(cb => cb.addEventListener('change', updateBulkUI));

    if (bulkBtn && bulkForm) {
        bulkBtn.addEventListener('click', function () {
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
    // Export Report modal dynamic target wiring
    const exportModalEl = document.getElementById('exportReportModal');
    if (exportModalEl) {
        exportModalEl.addEventListener('show.bs.modal', function (event) {
            const trigger = event.relatedTarget;
            const modId = trigger ? (trigger.getAttribute('data-export-module-id') || '0') : '0';
            const modName = trigger ? (trigger.getAttribute('data-export-module-name') || 'Full Annual Report') : 'Full Annual Report';
            const modeInp = document.getElementById('export-mode-input');
            const modInp = document.getElementById('export-module-id-input');
            const titleEl = document.getElementById('export-modal-title-text');
            const descEl = document.getElementById('export-modal-desc');
            if (parseInt(modId, 10) > 0) {
                modeInp.value = 'report';
                modInp.value = modId;
                titleEl.textContent = 'Export Module Report';
                descEl.innerHTML = 'Download a clean DOCX report for <strong></strong> without internal workflow metadata.';
                descEl.querySelector('strong').textContent = modName;
            } else {
                modeInp.value = 'annual_report';
                modInp.value = '0';
                titleEl.textContent = 'Export Full Annual Report';
                descEl.textContent = 'Download a clean Annual Report with all modules and sub-modules in your exact drag-and-drop serial order, without unnecessary workflow metadata.';
            }
        });
    }
});
</script>

<!-- Modal Export Clean Module-Wise / Annual Report (DOCX) -->
<div class="modal fade" id="exportReportModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('export-docx.php') ?>" method="GET" class="modal-content">
            <input type="hidden" name="mode" id="export-mode-input" value="annual_report">
            <input type="hidden" name="module_id" id="export-module-id-input" value="0">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="bi bi-file-earmark-word-fill me-2"></i><span id="export-modal-title-text">Export Full Annual Report</span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small mb-3" id="export-modal-desc">
                    Download a clean Annual Report with all modules and sub-modules in your exact drag-and-drop serial order, without unnecessary workflow metadata.
                </p>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Reporting Year</label>
                    <select class="form-select" name="year_id">
                        <?php foreach ($allYears as $ey): ?>
                            <option value="<?= (int)$ey['id'] ?>" <?= ($yearFilter > 0 ? $yearFilter === (int)$ey['id'] : (int)$ey['is_current'] === 1) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ey['year_label']) ?><?= ((int)$ey['is_current'] === 1) ? ' (Current)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                        <option value="0" <?= $yearFilter === 0 && empty($allYears) ? 'selected' : '' ?>>All Reporting Years</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department</label>
                    <select class="form-select" name="department_id">
                        <option value="0" <?= $departmentId === 0 ? 'selected' : '' ?>>All Departments</option>
                        <?php foreach ($allDepartments as $ad): ?>
                            <option value="<?= (int)$ad['id'] ?>" <?= $departmentId === (int)$ad['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ad['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-0">
                    <label class="form-label fw-semibold">Include Submissions</label>
                    <select class="form-select" name="scope">
                        <option value="approved">JDR Approved Only (Final)</option>
                        <option value="submitted">All Submitted &amp; Approved (Excl. Drafts)</option>
                    </select>
                    <div class="form-text">Internal IDs, emails, reviewer notes, form instructions, help text, and empty fields are omitted automatically.</div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success fw-semibold">
                    <i class="bi bi-download me-1"></i>Download DOCX Report
                </button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
