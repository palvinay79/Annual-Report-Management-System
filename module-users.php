<?php
/**
 * Module Assigned Users & Departments View (JDR Admin Only)
 * Displays all users who have access to this module through its assigned Departments,
 * along with submission progress and quick department assignment management.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin();
$db = getDb();
$currentUser = get_current_user_data();
$csrfToken = get_csrf_token();

$moduleId = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
if ($moduleId <= 0) {
    redirect('modules.php?error=' . urlencode('Please select a valid module to view its users.'));
}

// Fetch module details
$stmtMod = $db->prepare("
    SELECT m.*, f.id AS form_id, f.status AS form_status
    FROM modules m
    LEFT JOIN forms f ON f.module_id = m.id
    WHERE m.id = :id
    LIMIT 1
");
$stmtMod->execute([':id' => $moduleId]);
$module = $stmtMod->fetch();

if (!$module) {
    redirect('modules.php?error=' . urlencode('Module not found.'));
}

// Handle POST Actions (CSRF-protected): Assign / Revoke Departments for this Module
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect("module-users.php?module_id={$moduleId}&error=" . urlencode('Security token expired. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');

    if ($action === 'remove_dept_assignment') {
        $assignmentId = (int)($_POST['assignment_id'] ?? 0);
        if ($assignmentId > 0) {
            $del = $db->prepare("DELETE FROM department_module_assignments WHERE id = :id AND module_id = :mid");
            $del->execute([':id' => $assignmentId, ':mid' => $moduleId]);
            redirect("module-users.php?module_id={$moduleId}&msg=" . urlencode('Department removed from this module successfully.'));
        }
    } elseif ($action === 'assign_departments') {
        $deptIds = isset($_POST['department_ids']) && is_array($_POST['department_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $_POST['department_ids']), fn($id) => $id > 0)))
            : [];

        if (empty($deptIds)) {
            redirect("module-users.php?module_id={$moduleId}&error=" . urlencode('Please select at least one department to assign.'));
        }

        $now = date('Y-m-d H:i:s');
        $added = 0;

        $chkStmt = $db->prepare("SELECT id FROM department_module_assignments WHERE department_id = :did AND module_id = :mid LIMIT 1");
        $insStmt = $db->prepare("
            INSERT INTO department_module_assignments (department_id, module_id, assigned_by, assigned_at)
            VALUES (:did, :mid, :admin_id, :now)
        ");

        foreach ($deptIds as $did) {
            $chkStmt->execute([':did' => $did, ':mid' => $moduleId]);
            if (!$chkStmt->fetch()) {
                $insStmt->execute([
                    ':did'      => $did,
                    ':mid'      => $moduleId,
                    ':admin_id' => $currentUser['id'],
                    ':now'      => $now,
                ]);
                $added++;
            }
        }

        $msg = $added > 0
            ? ($added . ' department' . ($added > 1 ? 's' : '') . ' assigned to this module successfully.')
            : 'Selected departments are already assigned to this module.';
        redirect("module-users.php?module_id={$moduleId}&msg=" . urlencode($msg));
    }
}

// Annual Years & Filters
$allYears        = get_all_annual_years(false);
$currentYear     = get_current_annual_year();
$selectedYearId  = !empty($_GET['year_id']) ? (int)$_GET['year_id'] : ($currentYear ? (int)$currentYear['id'] : 0);
$selectedYearObj = $selectedYearId > 0 ? get_annual_year_by_id($selectedYearId) : $currentYear;
if (!$selectedYearObj && $currentYear) {
    $selectedYearObj = $currentYear;
    $selectedYearId  = (int)$currentYear['id'];
}

$search     = trim($_GET['q'] ?? '');
$deptFilter = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$subFilter  = trim($_GET['sub_status'] ?? '');
if (!in_array($subFilter, ['', 'jdr_approved', 'returned_by_jdr', 'forwarded_to_jdr', 'pending_hod', 'returned_by_hod', 'submitted', 'draft', 'reopened', 'not_started'], true)) {
    $subFilter = '';
}

// Fetch all departments assigned to this module
$stmtAssignedDepts = $db->prepare("
    SELECT dma.id AS assignment_id,
           dma.assigned_at,
           d.id AS department_id,
           d.name AS dept_name,
           d.code AS dept_code,
           d.is_active AS dept_active,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS dept_user_count
    FROM department_module_assignments dma
    JOIN departments d ON d.id = dma.department_id
    WHERE dma.module_id = :mid
    ORDER BY d.name ASC
");
$stmtAssignedDepts->execute([':mid' => $moduleId]);
$assignedDepts = $stmtAssignedDepts->fetchAll();

// Fetch all users belonging to departments assigned to this module (scoped to selected Annual Year)
$stmtAssignedUsers = $db->prepare("
    SELECT u.id AS user_id,
           u.full_name,
           u.email,
           u.role,
           u.designation,
           u.phone,
           u.is_active,
           u.approval_status,
           d.id AS department_id,
           d.name AS dept_name,
           d.code AS dept_code,
           dma.assigned_at,
           ab.full_name AS assigned_by_name,
           fs.id AS submission_id,
           fs.status AS submission_status,
           fs.submitted_at,
           fs.updated_at AS submission_updated_at
    FROM department_module_assignments dma
    JOIN departments d ON d.id = dma.department_id AND d.is_active = 1
    JOIN users u ON u.department_id = d.id
    LEFT JOIN users ab ON ab.id = dma.assigned_by
    LEFT JOIN form_submissions fs ON fs.module_id = dma.module_id AND fs.user_id = u.id AND fs.annual_year_id = :yid
    WHERE dma.module_id = :mid
    ORDER BY d.name ASC, u.full_name ASC
");
$stmtAssignedUsers->execute([':mid' => $moduleId, ':yid' => $selectedYearId]);
$allAssignedUsers = $stmtAssignedUsers->fetchAll();

// Compute summary counts
$totalAssigned   = count($allAssignedUsers);
$totalDepts      = count($assignedDepts);
$countSubmitted  = 0;
$countInProgress = 0;
$countNotStarted = 0;

foreach ($allAssignedUsers as $au) {
    $st = $au['submission_status'] ?? '';
    if (in_array($st, ['jdr_approved', 'forwarded_to_jdr', 'submitted'], true)) {
        $countSubmitted++;
    } elseif (in_array($st, ['pending_hod', 'returned_by_hod', 'returned_by_jdr', 'draft', 'reopened'], true)) {
        $countInProgress++;
    } else {
        $countNotStarted++;
    }
}

// Apply search, department & submission status filter
$filteredUsers = array_values(array_filter($allAssignedUsers, function ($u) use ($search, $deptFilter, $subFilter) {
    if ($deptFilter > 0 && (int)$u['department_id'] !== $deptFilter) {
        return false;
    }
    if ($subFilter !== '') {
        $st = $u['submission_status'] ?? '';
        if ($subFilter === 'not_started' && $st !== '') {
            return false;
        }
        if ($subFilter !== 'not_started' && $st !== $subFilter) {
            return false;
        }
    }
    if ($search !== '') {
        $haystack = strtolower(
            ($u['full_name'] ?? '') . ' ' .
            ($u['email'] ?? '') . ' ' .
            ($u['designation'] ?? '') . ' ' .
            ($u['dept_name'] ?? '') . ' ' .
            ($u['phone'] ?? '')
        );
        if (strpos($haystack, strtolower($search)) === false) {
            return false;
        }
    }
    return true;
}));

// Fetch unassigned active departments for the "Assign Departments" modal
$stmtUnassignedDepts = $db->prepare("
    SELECT d.*
    FROM departments d
    WHERE d.is_active = 1
      AND d.id NOT IN (SELECT department_id FROM department_module_assignments WHERE module_id = :mid)
    ORDER BY d.name ASC
");
$stmtUnassignedDepts->execute([':mid' => $moduleId]);
$unassignedDepts = $stmtUnassignedDepts->fetchAll();

// Fetch all modules for quick module switcher
$allModules = $db->query("SELECT id, name, code FROM modules ORDER BY name ASC")->fetchAll();

// Fetch total submissions count for header badge
$stmtSubCount = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE module_id = :mid");
$stmtSubCount->execute([':mid' => $moduleId]);
$submissionsCount = (int)$stmtSubCount->fetchColumn();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Header & Breadcrumb -->
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <a href="<?= base_url('modules.php') ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Back to Modules
                </a>
                <span class="text-muted fs-8">/</span>
                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 font-monospace">
                    <?= htmlspecialchars($module['code']) ?>
                </span>
                <?php if (($module['form_status'] ?? '') === 'published'): ?>
                    <span class="badge bg-success-subtle text-success border border-success border-opacity-25">
                        <i class="bi bi-broadcast me-1"></i>Form Published
                    </span>
                <?php else: ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25">
                        <i class="bi bi-pencil-square me-1"></i>Form Draft
                    </span>
                <?php endif; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1 d-flex align-items-center">
                <i class="bi <?= htmlspecialchars($module['icon'] ?: 'bi-box-seam') ?> text-primary me-2"></i>
                <?= htmlspecialchars($module['name']) ?> &ndash; Module Users
            </h2>
            <p class="text-muted mb-0">
                Users automatically receive access to this module through their registered Department.
            </p>
        </div>

        <div class="d-flex flex-wrap gap-2">
            <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                <i class="bi bi-sliders me-1"></i> Manage Form
            </a>
            <a href="<?= base_url('module-submissions.php?module_id=' . $moduleId) ?>" class="btn btn-outline-dark btn-sm fw-semibold">
                <i class="bi bi-inbox-fill me-1"></i> View Submissions
                <?php if ($submissionsCount > 0): ?>
                    <span class="badge bg-primary ms-1"><?= $submissionsCount ?></span>
                <?php endif; ?>
            </a>
            <button type="button" class="btn btn-primary btn-sm fw-semibold shadow-sm" data-bs-toggle="modal" data-bs-target="#assignDeptsModal">
                <i class="bi bi-building-add me-1"></i> Assign Departments
            </button>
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

    <!-- Assigned Departments Bar -->
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="bi bi-buildings-fill text-primary me-2"></i>Assigned Departments (<?= $totalDepts ?>)
            </h6>
            <div class="d-flex gap-2">
                <a href="<?= base_url('assignments.php') ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-building-check me-1"></i> All Assignments
                </a>
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#assignDeptsModal">
                    <i class="bi bi-plus-lg me-1"></i> Add Department
                </button>
            </div>
        </div>
        <div class="card-body py-3">
            <?php if (empty($assignedDepts)): ?>
                <div class="text-muted small">
                    No departments are assigned to this module yet. Assign one or more departments so their registered users can access this module.
                </div>
            <?php else: ?>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($assignedDepts as $ad): ?>
                        <div class="d-inline-flex align-items-center gap-2 px-3 py-2 rounded-3 border bg-light">
                            <div>
                                <span class="fw-semibold text-dark small"><?= htmlspecialchars($ad['dept_name']) ?></span>
                                <span class="badge bg-primary-subtle text-primary ms-1 fs-9"><?= (int)$ad['dept_user_count'] ?> users</span>
                            </div>
                            <form action="<?= base_url('module-users.php?module_id=' . $moduleId) ?>" method="POST" class="d-inline m-0" onsubmit="return confirm('Revoke module access for <?= htmlspecialchars($ad['dept_name'], ENT_QUOTES) ?>?');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="remove_dept_assignment">
                                <input type="hidden" name="assignment_id" value="<?= (int)$ad['assignment_id'] ?>">
                                <button type="submit" class="btn btn-link text-danger p-0 lh-1" title="Remove Department from Module">
                                    <i class="bi bi-x-circle-fill"></i>
                                </button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Summary KPI Row -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted fs-8 fw-semibold text-uppercase">Module Users</div>
                        <div class="fs-3 fw-bold text-dark mt-1"><?= $totalAssigned ?></div>
                    </div>
                    <div class="stat-icon bg-primary bg-opacity-10 text-primary">
                        <i class="bi bi-people-fill"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted fs-8 fw-semibold text-uppercase">Submitted</div>
                        <div class="fs-3 fw-bold text-success mt-1"><?= $countSubmitted ?></div>
                    </div>
                    <div class="stat-icon bg-success bg-opacity-10 text-success">
                        <i class="bi bi-check-circle-fill"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted fs-8 fw-semibold text-uppercase">Draft / Reopened</div>
                        <div class="fs-3 fw-bold text-warning-emphasis mt-1"><?= $countInProgress ?></div>
                    </div>
                    <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                        <i class="bi bi-pencil-square"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <div class="text-muted fs-8 fw-semibold text-uppercase">Not Started</div>
                        <div class="fs-3 fw-bold text-secondary mt-1"><?= $countNotStarted ?></div>
                    </div>
                    <div class="stat-icon bg-secondary bg-opacity-10 text-secondary">
                        <i class="bi bi-hourglass-split"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter & Module Switcher Bar -->
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body p-3">
            <form method="GET" action="<?= base_url('module-users.php') ?>" class="row g-2 align-items-end">
                <div class="col-md-3">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Switch Module</label>
                    <select class="form-select form-select-sm" name="module_id" onchange="this.form.submit()">
                        <?php foreach ($allModules as $am): ?>
                            <option value="<?= (int)$am['id'] ?>" <?= $moduleId === (int)$am['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($am['name']) ?> (<?= htmlspecialchars($am['code']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Annual Year</label>
                    <select class="form-select form-select-sm" name="year_id" onchange="this.form.submit()">
                        <?php foreach ($allYears as $yr): ?>
                            <option value="<?= (int)$yr['id'] ?>" <?= $selectedYearId === (int)$yr['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($yr['year_label']) ?><?= ((int)$yr['is_current'] === 1) ? ' (Current)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Department</label>
                    <select class="form-select form-select-sm" name="department_id">
                        <option value="0">All Assigned</option>
                        <?php foreach ($assignedDepts as $ad): ?>
                            <option value="<?= (int)$ad['department_id'] ?>" <?= $deptFilter === (int)$ad['department_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ad['dept_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Search User</label>
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Name, email...">
                </div>

                <div class="col-md-2">
                    <label class="form-label fs-8 fw-semibold text-muted mb-1">Status</label>
                    <select class="form-select form-select-sm" name="sub_status">
                        <option value="">All Statuses</option>
                        <option value="submitted" <?= $subFilter === 'submitted' ? 'selected' : '' ?>>Submitted</option>
                        <option value="draft" <?= $subFilter === 'draft' ? 'selected' : '' ?>>Draft</option>
                        <option value="reopened" <?= $subFilter === 'reopened' ? 'selected' : '' ?>>Reopened</option>
                        <option value="not_started" <?= $subFilter === 'not_started' ? 'selected' : '' ?>>Not Started</option>
                    </select>
                </div>

                <div class="col-md-1 d-flex gap-1">
                    <button type="submit" class="btn btn-sm btn-primary flex-grow-1" title="Apply Filter">
                        <i class="bi bi-funnel-fill"></i>
                    </button>
                    <?php if ($search !== '' || $subFilter !== '' || $deptFilter > 0): ?>
                        <a href="<?= base_url('module-users.php?module_id=' . $moduleId . ($selectedYearId ? '&year_id=' . $selectedYearId : '')) ?>" class="btn btn-sm btn-outline-secondary" title="Reset">
                            <i class="bi bi-x-lg"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Module Users Table -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="bi bi-people-fill text-primary me-2"></i>Users with Access to <?= htmlspecialchars($module['name']) ?>
                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 ms-2"><?= count($filteredUsers) ?></span>
            </h6>
            <span class="text-muted fs-8">
                Showing status for Annual Year:
                <strong class="text-primary"><?= htmlspecialchars($selectedYearObj['year_label'] ?? 'All') ?></strong>
            </span>
        </div>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>User &amp; Role</th>
                        <th>Department</th>
                        <th>Email &amp; Phone</th>
                        <th>Dept Assigned On</th>
                        <th>Submission Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($filteredUsers)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                <i class="bi bi-people fs-1 d-block mb-2 opacity-50"></i>
                                <?php if ($totalDepts === 0): ?>
                                    <div class="fw-semibold text-dark mb-1">No departments are assigned to this module yet.</div>
                                    <p class="small mb-3">Assign a department to this module so its registered users appear here and gain access.</p>
                                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#assignDeptsModal">
                                        <i class="bi bi-building-add me-1"></i> Assign Departments Now
                                    </button>
                                <?php elseif ($totalAssigned === 0): ?>
                                    <div class="fw-semibold text-dark mb-1">No users are registered under the assigned department(s) yet.</div>
                                    <p class="small mb-0">Users registered under assigned departments will automatically appear here.</p>
                                <?php else: ?>
                                    <div>No users match your current search or filter criteria.</div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($filteredUsers as $u): ?>
                            <?php
                                $subStatus = $u['submission_status'] ?? null;
                                $appStatus = $u['approval_status'] ?? 'approved';
                                $isAct = ((int)($u['is_active'] ?? 1) === 1);
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($u['full_name']) ?></div>
                                    <?php if (!empty($u['designation'])): ?>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($u['designation']) ?></div>
                                    <?php endif; ?>
                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                        <?php if ($u['role'] === ROLE_ADMIN): ?>
                                            <span class="badge bg-danger fs-9"><i class="bi bi-shield-fill me-1"></i>Admin</span>
                                        <?php elseif ($u['role'] === ROLE_JDR): ?>
                                            <span class="badge arms-badge-jdr fs-9"><i class="bi bi-patch-check-fill me-1"></i>JDR Incharge</span>
                                        <?php elseif ($u['role'] === ROLE_HOD): ?>
                                            <span class="badge arms-badge-hod fs-9"><i class="bi bi-person-badge-fill me-1"></i>HOD / Incharge</span>
                                        <?php else: ?>
                                            <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 fs-9"><i class="bi bi-person-workspace me-1"></i>Nodal Officer</span>
                                        <?php endif; ?>

                                        <?php if ($appStatus === 'pending'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning fs-9">Pending Approval</span>
                                        <?php elseif (!$isAct || $appStatus === 'rejected'): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger fs-9">Inactive</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark small"><?= htmlspecialchars($u['dept_name']) ?></div>
                                    <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($u['dept_code']) ?></span>
                                </td>
                                <td>
                                    <div><code><?= htmlspecialchars($u['email']) ?></code></div>
                                    <?php if (!empty($u['phone'])): ?>
                                        <div class="text-muted fs-9 mt-1"><i class="bi bi-telephone me-1"></i><?= htmlspecialchars($u['phone']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="small text-dark"><?= format_date($u['assigned_at']) ?></div>
                                    <?php if (!empty($u['assigned_by_name'])): ?>
                                        <div class="text-muted fs-9">by <?= htmlspecialchars($u['assigned_by_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($subStatus): ?>
                                        <?php $stMeta = get_submission_status_meta($subStatus); ?>
                                        <span class="badge <?= $stMeta['badge'] ?>">
                                            <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                                        </span>
                                        <?php if (!empty($u['submitted_at'])): ?>
                                            <div class="text-muted fs-9 mt-1"><?= format_date($u['submitted_at']) ?></div>
                                        <?php elseif (!empty($u['submission_updated_at'])): ?>
                                            <div class="text-muted fs-9 mt-1">Saved <?= format_date($u['submission_updated_at']) ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-light text-secondary border">
                                            <i class="bi bi-dash-circle me-1"></i>Not Started
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                        <?php if (!empty($u['submission_id'])): ?>
                                            <a href="<?= base_url('submission-details.php?id=' . (int)$u['submission_id']) ?>" class="btn btn-sm btn-outline-success" title="View User Submission">
                                                <i class="bi bi-file-earmark-text me-1"></i>Submission
                                            </a>
                                        <?php endif; ?>

                                        <a href="<?= base_url('user-edit.php?id=' . (int)$u['user_id']) ?>" class="btn btn-sm btn-outline-secondary" title="Edit User Profile">
                                            <i class="bi bi-pencil-square"></i>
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

<!-- Modal Assign Departments to This Module -->
<div class="modal fade" id="assignDeptsModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form action="<?= base_url('module-users.php?module_id=' . $moduleId) ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="assign_departments">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-building-add me-2"></i>Assign Departments to <?= htmlspecialchars($module['name']) ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <?php if (empty($unassignedDepts)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-check-circle-fill text-success fs-2 d-block mb-2"></i>
                        <div class="fw-semibold text-dark">All active departments are already assigned to this module.</div>
                        <p class="small mb-0 mt-1">You can create additional departments in <a href="<?= base_url('departments.php') ?>">Departments</a>.</p>
                    </div>
                <?php else: ?>
                    <p class="text-muted small mb-3">Select one or more departments below. All users registered under these departments will gain access to this module.</p>
                    <div class="list-group" style="max-height: 360px; overflow-y: auto;">
                        <?php foreach ($unassignedDepts as $ud): ?>
                            <label class="list-group-item d-flex align-items-center gap-3 py-2 px-3">
                                <input class="form-check-input flex-shrink-0 m-0" type="checkbox" name="department_ids[]" value="<?= (int)$ud['id'] ?>">
                                <div class="flex-grow-1 min-w-0">
                                    <div class="fw-semibold text-dark small">
                                        <?= htmlspecialchars($ud['name']) ?>
                                        <span class="badge bg-light text-secondary border font-monospace fs-9 ms-1"><?= htmlspecialchars($ud['code']) ?></span>
                                    </div>
                                    <?php if (!empty($ud['description'])): ?>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($ud['description']) ?></div>
                                    <?php endif; ?>
                                </div>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <?php if (!empty($unassignedDepts)): ?>
                    <button type="submit" class="btn btn-primary fw-semibold">
                        <i class="bi bi-check-lg me-1"></i> Assign Selected Departments
                    </button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
