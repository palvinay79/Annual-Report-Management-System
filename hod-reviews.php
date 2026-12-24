<?php
/**
 * Review & Approval Queue
 * - JDR Incharge ($isJdr): Final approval queue across ALL departments
 *   (both HOD-forwarded reports and direct submissions from JDR department Nodal Officers).
 * - HOD / Incharge ($isHod): Department-scoped review queue; also sees JDR status & remarks.
 * - Admin ($isAdmin): Cross-department overview of all review stages.
 * Previous calendar years remain strictly read-only.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_reviewer();
$currentUser = get_current_user_data();
$isAdmin     = is_admin();
$isDirector  = is_director();
$isJdr       = is_jdr();
$isHod       = is_hod();
$isGlobal    = ($isAdmin || $isDirector || $isJdr);
$db          = getDb();

$currentYear   = get_current_annual_year();
$allYears      = get_all_annual_years(false);
$viewMode      = trim($_GET['view'] ?? '');
$hodDeptId     = (int)($currentUser['department_id'] ?? 0);
$hodDept       = $hodDeptId > 0 ? get_department_by_id($hodDeptId) : null;

// Determine default selected year
if (isset($_GET['year_id'])) {
    $yearFilter = (int)$_GET['year_id'];
} elseif ($viewMode === 'previous') {
    $yearFilter = 0;
    foreach ($allYears as $yr) {
        if ((int)$yr['is_current'] === 0) {
            $yearFilter = (int)$yr['id'];
            break;
        }
    }
} else {
    $yearFilter = $currentYear ? (int)$currentYear['id'] : 0;
}

$selectedYearObj    = $yearFilter > 0 ? get_annual_year_by_id($yearFilter) : null;
$isPreviousYearView = ($selectedYearObj && (int)$selectedYearObj['is_current'] === 0);

$moduleFilter = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
$statusFilter = trim($_GET['status'] ?? '');
$deptFilter   = $isGlobal ? (!empty($_GET['department_id']) ? (int)$_GET['department_id'] : 0) : $hodDeptId;
$search       = trim($_GET['q'] ?? '');

$allowedStatuses = ['pending_hod', 'returned_by_hod', 'forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved', 'draft', 'submitted', 'reopened'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

// Compute KPI counts scoped by role, department & year
$kpiWhere  = ['1=1'];
$kpiParams = [];

if ($isJdr) {
    $kpiWhere[] = "s.status IN ('forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved')";
}
if (!$isGlobal) {
    $kpiWhere[] = 'u.department_id = :kdept';
    $kpiParams[':kdept'] = $hodDeptId;
} elseif ($deptFilter > 0) {
    $kpiWhere[] = 'u.department_id = :kdept';
    $kpiParams[':kdept'] = $deptFilter;
}

if ($yearFilter > 0) {
    $kpiWhere[] = 's.annual_year_id = :kyid';
    $kpiParams[':kyid'] = $yearFilter;
}

$kpiCounts = [
    'pending_hod'      => 0,
    'returned_by_hod'  => 0,
    'forwarded_to_jdr' => 0,
    'returned_by_jdr'  => 0,
    'jdr_approved'     => 0,
    'total'            => 0,
];

if ($isGlobal || $hodDeptId > 0) {
    $stmtKpi = $db->prepare("
        SELECT s.status, COUNT(*) AS cnt
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        WHERE " . implode(' AND ', $kpiWhere) . "
        GROUP BY s.status
    ");
    $stmtKpi->execute($kpiParams);
    foreach ($stmtKpi->fetchAll() as $krow) {
        $st = $krow['status'];
        $cnt = (int)$krow['cnt'];
        $kpiCounts['total'] += $cnt;
        if ($st === 'pending_hod' || $st === 'submitted') {
            $kpiCounts['pending_hod'] += $cnt;
        } elseif ($st === 'returned_by_hod') {
            $kpiCounts['returned_by_hod'] += $cnt;
        } elseif ($st === 'forwarded_to_jdr') {
            $kpiCounts['forwarded_to_jdr'] += $cnt;
        } elseif ($st === 'returned_by_jdr') {
            $kpiCounts['returned_by_jdr'] += $cnt;
        } elseif ($st === 'jdr_approved') {
            $kpiCounts['jdr_approved'] += $cnt;
        }
    }
}

// Build main queue query
$submissions = [];
if ($isGlobal || $hodDeptId > 0) {
    $where  = ['1=1'];
    $params = [];

    if ($isJdr && $statusFilter === '') {
        // Default JDR Incharge queue shows all submissions sent to JDR (pending, returned by JDR, approved by JDR)
        $where[] = "s.status IN ('forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved')";
    }

    if (!$isGlobal) {
        $where[] = 'u.department_id = :dept_id';
        $params[':dept_id'] = $hodDeptId;
    } elseif ($deptFilter > 0) {
        $where[] = 'u.department_id = :dept_id';
        $params[':dept_id'] = $deptFilter;
    }

    if ($yearFilter > 0) {
        $where[] = 's.annual_year_id = :yid';
        $params[':yid'] = $yearFilter;
    }

    if ($moduleFilter > 0) {
        $where[] = 's.module_id = :mid';
        $params[':mid'] = $moduleFilter;
    }

    if ($statusFilter !== '') {
        $where[] = 's.status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($search !== '') {
        $where[] = '(LOWER(u.full_name) LIKE LOWER(:q1) OR LOWER(u.email) LIKE LOWER(:q2) OR LOWER(m.name) LIKE LOWER(:q3) OR LOWER(COALESCE(d.name, \'\')) LIKE LOWER(:q4))';
        $like = '%' . $search . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
    }

    $orderSql = $isJdr
        ? "CASE s.status
                WHEN 'forwarded_to_jdr' THEN 0
                WHEN 'returned_by_jdr' THEN 1
                WHEN 'jdr_approved' THEN 2
                ELSE 3
           END ASC, s.updated_at DESC, s.id DESC"
        : "CASE s.status
                WHEN 'pending_hod' THEN 0
                WHEN 'submitted' THEN 1
                WHEN 'returned_by_jdr' THEN 2
                WHEN 'returned_by_hod' THEN 3
                WHEN 'reopened' THEN 4
                WHEN 'forwarded_to_jdr' THEN 5
                WHEN 'jdr_approved' THEN 6
                ELSE 7
           END ASC, s.updated_at DESC, s.id DESC";

    $stmtList = $db->prepare("
        SELECT s.*,
               u.full_name AS user_name,
               u.email AS user_email,
               u.designation AS user_desig,
               u.department_id AS user_department_id,
               d.name AS department_name,
               d.code AS department_code,
               d.reports_to AS department_reports_to,
               m.name AS module_name,
               m.code AS module_code,
               pm.name AS parent_module_name,
               ay.year_label AS annual_year_label,
               ay.is_current AS annual_year_is_current,
               hod.full_name AS hod_reviewer_name,
               jdr.full_name AS jdr_reviewer_name
        FROM form_submissions s
        JOIN users u ON u.id = s.user_id
        LEFT JOIN departments d ON d.id = u.department_id
        JOIN modules m ON m.id = s.module_id
        LEFT JOIN modules pm ON pm.id = m.parent_id
        LEFT JOIN annual_years ay ON ay.id = s.annual_year_id
        LEFT JOIN users hod ON hod.id = s.hod_reviewed_by
        LEFT JOIN users jdr ON jdr.id = s.jdr_reviewed_by
        WHERE " . implode(' AND ', $where) . "
        ORDER BY {$orderSql}
    ");
    $stmtList->execute($params);
    $submissions = $stmtList->fetchAll();
}

// Fetch filter options
if ($isGlobal) {
    $availableModules = $db->query("SELECT id, name, code FROM modules ORDER BY name ASC")->fetchAll();
    $allDepts = get_all_departments(false);
} else {
    $stmtMods = $db->prepare("
        SELECT m.id, m.name, m.code
        FROM department_module_assignments dma
        JOIN modules m ON m.id = dma.module_id
        WHERE dma.department_id = :did
        ORDER BY m.name ASC
    ");
    $stmtMods->execute([':did' => $hodDeptId]);
    $availableModules = $stmtMods->fetchAll();
    $allDepts = [];
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <a href="<?= base_url('dashboard.php') ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Dashboard
                </a>
                <?php if ($hodDept && !$isGlobal): ?>
                    <span class="text-muted fs-8">/</span>
                    <span class="badge arms-badge-hod">
                        <i class="bi bi-building me-1"></i><?= htmlspecialchars($hodDept['name']) ?>
                    </span>
                <?php elseif ($isJdr): ?>
                    <span class="text-muted fs-8">/</span>
                    <span class="badge arms-badge-jdr">
                        <i class="bi bi-patch-check-fill me-1"></i>JDR Final Approval Office
                    </span>
                <?php endif; ?>
                <?php if ($selectedYearObj): ?>
                    <span class="badge <?= (int)$selectedYearObj['is_current'] === 1 ? 'bg-primary text-white' : 'bg-secondary text-white' ?>">
                        <i class="bi bi-calendar-event me-1"></i>Report Year <?= htmlspecialchars($selectedYearObj['year_label']) ?><?= (int)$selectedYearObj['is_current'] === 1 ? ' (Current)' : ' (Read-Only)' ?>
                    </span>
                <?php endif; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1">
                <i class="bi <?= $isJdr ? 'bi-patch-check-fill text-warning' : 'bi-clipboard2-check-fill text-primary' ?> me-2"></i>
                <?= $isJdr ? 'JDR Approval Queue' : ($isAdmin ? 'Department & JDR Review Queue' : 'HOD / Incharge Review Queue') ?>
            </h2>
            <p class="text-muted mb-0">
                <?php if ($isJdr): ?>
                    Approve or return reports forwarded by Department HOD / Incharge or submitted directly by JDR department Nodal Officers.
                <?php elseif ($isAdmin): ?>
                    Monitor all submissions across HOD / Incharge review, revision loops, and JDR Incharge final approvals.
                <?php else: ?>
                    Review reports from Nodal Officers in your department, forward to JDR Incharge, return for revision, and track final JDR approval status.
                <?php endif; ?>
            </p>
        </div>

        <div class="d-flex gap-2">
            <?php if ($isPreviousYearView && $currentYear): ?>
                <a href="<?= base_url('hod-reviews.php?year_id=' . (int)$currentYear['id']) ?>" class="btn btn-primary btn-sm fw-semibold">
                    <i class="bi bi-calendar2-check me-1"></i> Current Year (<?= htmlspecialchars($currentYear['year_label']) ?>)
                </a>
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

    <?php if (!$isGlobal && $hodDeptId <= 0): ?>
        <div class="alert alert-warning shadow-sm">
            <i class="bi bi-exclamation-triangle-fill me-2"></i>
            Your HOD / Incharge account is not yet assigned to a Department. Please contact the Administrator.
        </div>
    <?php else: ?>
        <?php if ($isPreviousYearView): ?>
            <div class="alert alert-secondary border d-flex align-items-center gap-2 shadow-sm mb-4">
                <i class="bi bi-archive-fill fs-5 text-secondary"></i>
                <div>
                    <strong>Previous Year Reports (<?= htmlspecialchars($selectedYearObj['year_label']) ?>) &mdash; Read-Only Archive:</strong>
                    Historical reports cannot be approved, returned, or edited. You may view details and download DOCX copies.
                </div>
            </div>
        <?php endif; ?>

        <!-- KPI Row -->
        <?php if ($isJdr): ?>
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Pending JDR Approval</div>
                                <div class="fs-3 fw-bold text-primary mt-1"><?= $kpiCounts['forwarded_to_jdr'] ?></div>
                            </div>
                            <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                                <i class="bi bi-send-check-fill"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Returned by JDR</div>
                                <div class="fs-3 fw-bold text-danger mt-1"><?= $kpiCounts['returned_by_jdr'] ?></div>
                            </div>
                            <div class="stat-icon bg-danger bg-opacity-10 text-danger">
                                <i class="bi bi-arrow-counterclockwise"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Approved by JDR</div>
                                <div class="fs-3 fw-bold text-success mt-1"><?= $kpiCounts['jdr_approved'] ?></div>
                            </div>
                            <div class="stat-icon bg-success bg-opacity-10 text-success">
                                <i class="bi bi-patch-check-fill"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Total Sent to JDR</div>
                                <div class="fs-3 fw-bold text-dark mt-1"><?= $kpiCounts['total'] ?></div>
                            </div>
                            <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                                <i class="bi bi-inbox-fill"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Pending HOD Review</div>
                                <div class="fs-3 fw-bold text-warning-emphasis mt-1"><?= $kpiCounts['pending_hod'] ?></div>
                            </div>
                            <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                                <i class="bi bi-hourglass-split"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Returned (HOD / JDR)</div>
                                <div class="fs-3 fw-bold text-danger mt-1"><?= $kpiCounts['returned_by_hod'] + $kpiCounts['returned_by_jdr'] ?></div>
                            </div>
                            <div class="stat-icon bg-danger bg-opacity-10 text-danger">
                                <i class="bi bi-arrow-counterclockwise"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Pending JDR Approval</div>
                                <div class="fs-3 fw-bold text-primary mt-1"><?= $kpiCounts['forwarded_to_jdr'] ?></div>
                            </div>
                            <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                                <i class="bi bi-send-check-fill"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <div class="text-muted fs-8 fw-semibold text-uppercase">Approved by JDR</div>
                                <div class="fs-3 fw-bold text-success mt-1"><?= $kpiCounts['jdr_approved'] ?></div>
                            </div>
                            <div class="stat-icon bg-success bg-opacity-10 text-success">
                                <i class="bi bi-patch-check-fill"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Filters -->
        <div class="card border-0 shadow-sm rounded-3 mb-4">
            <div class="card-body p-3">
                <form method="GET" action="<?= base_url('hod-reviews.php') ?>" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label fs-8 fw-semibold text-muted mb-1">Calendar Year</label>
                        <select class="form-select form-select-sm" name="year_id">
                            <option value="0" <?= $yearFilter === 0 ? 'selected' : '' ?>>All Years</option>
                            <?php foreach ($allYears as $yr): ?>
                                <option value="<?= (int)$yr['id'] ?>" <?= $yearFilter === (int)$yr['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($yr['year_label']) ?><?= ((int)$yr['is_current'] === 1) ? ' (Current)' : ' (Read-Only)' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if ($isGlobal): ?>
                        <div class="col-md-2">
                            <label class="form-label fs-8 fw-semibold text-muted mb-1">Department</label>
                            <select class="form-select form-select-sm" name="department_id">
                                <option value="0">All Departments</option>
                                <?php foreach ($allDepts as $d): ?>
                                    <option value="<?= (int)$d['id'] ?>" <?= $deptFilter === (int)$d['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div class="col-md-3">
                        <label class="form-label fs-8 fw-semibold text-muted mb-1">Module</label>
                        <select class="form-select form-select-sm" name="module_id">
                            <option value="0">All Modules</option>
                            <?php foreach ($availableModules as $am): ?>
                                <option value="<?= (int)$am['id'] ?>" <?= $moduleFilter === (int)$am['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($am['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <label class="form-label fs-8 fw-semibold text-muted mb-1">Status</label>
                        <select class="form-select form-select-sm" name="status">
                            <option value=""><?= $isJdr ? 'All JDR Queue' : 'All Statuses' ?></option>
                            <?php if (!$isJdr): ?>
                                <option value="pending_hod" <?= $statusFilter === 'pending_hod' ? 'selected' : '' ?>>Pending HOD / Incharge</option>
                                <option value="returned_by_hod" <?= $statusFilter === 'returned_by_hod' ? 'selected' : '' ?>>Returned by HOD / Incharge</option>
                            <?php endif; ?>
                            <option value="forwarded_to_jdr" <?= $statusFilter === 'forwarded_to_jdr' ? 'selected' : '' ?>>Pending JDR Approval</option>
                            <option value="returned_by_jdr" <?= $statusFilter === 'returned_by_jdr' ? 'selected' : '' ?>>Returned by JDR</option>
                            <option value="jdr_approved" <?= $statusFilter === 'jdr_approved' ? 'selected' : '' ?>>Approved by JDR</option>
                            <?php if (!$isJdr): ?>
                                <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Draft</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="col-md-3">
                        <label class="form-label fs-8 fw-semibold text-muted mb-1">Search</label>
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Officer, email, module, dept...">
                            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel-fill"></i></button>
                            <a href="<?= base_url('hod-reviews.php') ?>" class="btn btn-outline-secondary" title="Reset"><i class="bi bi-x-lg"></i></a>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Review Table -->
        <div class="card border-0 shadow-sm rounded-3">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-list-check text-primary me-2"></i>Submissions Queue (<?= count($submissions) ?>)
                </h6>
            </div>
            <div class="table-responsive">
                <table class="table table-arms align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Submission ID</th>
                            <th>Nodal Officer</th>
                            <?php if ($isGlobal): ?>
                                <th>Department &amp; Route</th>
                            <?php endif; ?>
                            <th>Module</th>
                            <th>Year</th>
                            <th>Status</th>
                            <th>HOD Remarks</th>
                            <th>JDR Remarks</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($submissions)): ?>
                            <tr>
                                <td colspan="<?= $isGlobal ? '9' : '8' ?>" class="text-center py-5 text-muted">
                                    <i class="bi bi-inbox fs-1 opacity-50 d-block mb-2"></i>
                                    No submissions match your selected filters.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($submissions as $s): ?>
                                <?php
                                    $stMeta   = get_submission_status_meta($s['status']);
                                    $subCode  = format_submission_code((int)$s['id']);
                                    $isCurYr  = ((int)($s['annual_year_is_current'] ?? 1) === 1);
                                    $isDirectJdr = is_jdr_department(
                                        !empty($s['user_department_id']) ? (int)$s['user_department_id'] : null,
                                        $s['department_code'] ?? null,
                                        $s['department_name'] ?? null,
                                        $s['department_reports_to'] ?? null
                                    );
                                    $needsAct = $isJdr
                                        ? ($isCurYr && $s['status'] === 'forwarded_to_jdr')
                                        : ($isHod && $isCurYr && in_array($s['status'], ['pending_hod', 'submitted'], true));
                                ?>
                                <tr class="<?= $needsAct ? 'table-warning bg-opacity-25' : '' ?>">
                                    <td><span class="badge bg-light text-primary border font-monospace"><?= $subCode ?></span></td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($s['user_name']) ?></div>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($s['user_email']) ?></div>
                                    </td>
                                    <?php if ($isGlobal): ?>
                                        <td>
                                            <div class="small fw-semibold text-dark"><?= htmlspecialchars($s['department_name'] ?: '—') ?></div>
                                            <?php if ($isDirectJdr): ?>
                                                <span class="badge arms-badge-jdr fs-9">Direct from JDR Dept</span>
                                            <?php else: ?>
                                                <span class="text-muted fs-9">Via HOD / Incharge</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                    <td>
                                        <?php if (!empty($s['parent_module_name'])): ?>
                                            <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($s['parent_module_name']) ?></div>
                                        <?php endif; ?>
                                        <div class="fw-semibold text-dark small"><?= htmlspecialchars($s['module_name']) ?></div>
                                    </td>
                                    <td>
                                        <span class="badge <?= $isCurYr ? 'bg-primary-subtle text-primary border border-primary border-opacity-25' : 'bg-secondary-subtle text-secondary border' ?>">
                                            <?= htmlspecialchars($s['annual_year_label'] ?? '—') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge <?= $stMeta['badge'] ?>">
                                            <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                        </span>
                                    </td>
                                    <td style="max-width: 190px;">
                                        <?php if (!empty($s['hod_remarks'])): ?>
                                            <div class="small text-truncate" title="<?= htmlspecialchars($s['hod_remarks']) ?>">
                                                <?= htmlspecialchars($s['hod_remarks']) ?>
                                            </div>
                                        <?php elseif ($isDirectJdr): ?>
                                            <span class="text-muted fs-9 fst-italic">Skipped (JDR Dept)</span>
                                        <?php else: ?>
                                            <span class="text-muted fs-9 fst-italic">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="max-width: 190px;">
                                        <?php if (!empty($s['jdr_remarks'])): ?>
                                            <div class="small text-truncate" title="<?= htmlspecialchars($s['jdr_remarks']) ?>">
                                                <?= htmlspecialchars($s['jdr_remarks']) ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted fs-9 fst-italic">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1">
                                            <a href="<?= base_url('submission-details.php?id=' . (int)$s['id']) ?>" class="btn btn-sm <?= $needsAct ? 'btn-primary fw-semibold' : 'btn-outline-primary' ?>">
                                                <i class="bi <?= $needsAct ? 'bi-clipboard2-check' : 'bi-eye-fill' ?> me-1"></i><?= $needsAct ? 'Review' : 'View' ?>
                                            </a>
                                            <a href="<?= base_url('export-docx.php?submission_id=' . (int)$s['id']) ?>" class="btn btn-sm btn-outline-success" title="Download DOCX">
                                                <i class="bi bi-file-earmark-word-fill"></i>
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
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
