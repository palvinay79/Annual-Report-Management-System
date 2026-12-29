<?php
/**
 * Departments Management (Admin Only)
 * Allows Admin to add, edit, update, assign an Incharge (HOD / JDR), activate/deactivate, and delete Departments.
 * Users register under a Department, and Modules are assigned to Departments.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin_or_director();
$db = getDb();
$isAdmin = is_admin();
$isDirector = is_director();
$csrfToken = get_csrf_token();

$search         = trim($_GET['q'] ?? '');
$reportsToFilter = strtolower(trim($_GET['reports_to'] ?? ''));
if (!in_array($reportsToFilter, ['jdr', 'incharge'], true)) {
    $reportsToFilter = '';
}
$statusFilter   = strtolower(trim($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}
$inchargeFilter = strtolower(trim($_GET['incharge'] ?? ''));
if (!in_array($inchargeFilter, ['assigned', 'unassigned'], true)) {
    $inchargeFilter = '';
}
$hasActiveFilters = ($search !== '' || $reportsToFilter !== '' || $statusFilter !== '' || $inchargeFilter !== '');

// Handle POST Actions (CSRF-Protected, Admin Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isAdmin) {
        redirect('departments.php?error=' . urlencode('Director account has view-only access and cannot modify departments.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('departments.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    $now = date('Y-m-d H:i:s');

    try {
        if ($action === 'add_department') {
            $name       = trim($_POST['name'] ?? '');
            $code       = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($_POST['code'] ?? '')));
            $desc       = trim($_POST['description'] ?? '');
            $inchargeId = !empty($_POST['incharge_user_id']) ? (int)$_POST['incharge_user_id'] : 0;
            $reportsTo  = (($_POST['reports_to'] ?? 'incharge') === 'jdr') ? 'jdr' : 'incharge';
            $isAct      = isset($_POST['is_active']) ? 1 : 1; // New departments default active

            if ($name === '') {
                redirect('departments.php?error=' . urlencode('Department Name is required.'));
            }

            // Auto-generate an internal unique code if none is provided
            if ($code === '') {
                $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $name));
                $slug = trim($slug, '_');
                $slug = $slug !== '' ? substr($slug, 0, 20) : 'DEPT';
                $baseCode = 'DEPT_' . $slug;
                $code = $baseCode;
                $suffix = 2;
                $chkCode = $db->prepare("SELECT id FROM departments WHERE UPPER(code) = UPPER(:c) LIMIT 1");
                while (true) {
                    $chkCode->execute([':c' => $code]);
                    if (!$chkCode->fetch()) {
                        break;
                    }
                    $code = $baseCode . '_' . $suffix;
                    $suffix++;
                }
            }

            $chk = $db->prepare("SELECT id FROM departments WHERE LOWER(name) = LOWER(:n) OR UPPER(code) = UPPER(:c) LIMIT 1");
            $chk->execute([':n' => $name, ':c' => $code]);
            if ($chk->fetch()) {
                redirect('departments.php?error=' . urlencode('A department with that name already exists.'));
            }

            $db->beginTransaction();
            $stmt = $db->prepare("
                INSERT INTO departments (name, code, description, reports_to, is_active, created_at, updated_at)
                VALUES (:name, :code, :desc, :reports_to, :act, :cat, :uat)
            ");
            $stmt->execute([
                ':name'       => $name,
                ':code'       => $code,
                ':desc'       => $desc !== '' ? $desc : null,
                ':reports_to' => $reportsTo,
                ':act'        => $isAct,
                ':cat'        => $now,
                ':uat'        => $now,
            ]);
            $newDeptId = (int)$db->lastInsertId();

            $assignedMsg = '';
            if ($inchargeId > 0) {
                $stmtU = $db->prepare("SELECT id, full_name, role FROM users WHERE id = :uid AND role != :admin_role LIMIT 1");
                $stmtU->execute([':uid' => $inchargeId, ':admin_role' => ROLE_ADMIN]);
                $incUser = $stmtU->fetch();
                if ($incUser) {
                    // Keep JDR or HOD role intact; promote a Nodal Officer / legacy User to HOD when chosen as Incharge
                    $newRole = in_array($incUser['role'], [ROLE_JDR, ROLE_HOD], true) ? $incUser['role'] : ROLE_HOD;
                    $db->prepare("
                        UPDATE users
                        SET department_id = :did, department = :dname, role = :role, updated_at = :uat
                        WHERE id = :uid
                    ")->execute([
                        ':did'   => $newDeptId,
                        ':dname' => $name,
                        ':role'  => $newRole,
                        ':uat'   => $now,
                        ':uid'   => $inchargeId,
                    ]);
                    $assignedMsg = ' and assigned ' . $incUser['full_name'] . ' as Incharge';
                }
            }
            $db->commit();

            redirect('departments.php?msg=' . urlencode('Department "' . $name . '" added successfully' . $assignedMsg . '.'));
        }

        if ($action === 'edit_department') {
            $id             = (int)($_POST['department_id'] ?? 0);
            $name           = trim($_POST['name'] ?? '');
            $code           = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($_POST['code'] ?? '')));
            $desc           = trim($_POST['description'] ?? '');
            $isAct          = !empty($_POST['is_active']) ? 1 : 0;
            $inchargeId     = !empty($_POST['incharge_user_id']) ? (int)$_POST['incharge_user_id'] : 0;
            $prevInchargeId = !empty($_POST['previous_incharge_id']) ? (int)$_POST['previous_incharge_id'] : 0;
            $reportsTo      = (($_POST['reports_to'] ?? 'incharge') === 'jdr') ? 'jdr' : 'incharge';

            if ($id <= 0 || $name === '') {
                redirect('departments.php?error=' . urlencode('Valid Department Name is required.'));
            }

            // Preserve existing internal department code if not provided
            if ($code === '') {
                $stmtCurCode = $db->prepare("SELECT code FROM departments WHERE id = :id LIMIT 1");
                $stmtCurCode->execute([':id' => $id]);
                $code = (string)($stmtCurCode->fetchColumn() ?: '');
                if ($code === '') {
                    redirect('departments.php?error=' . urlencode('Department not found.'));
                }
            }

            $chk = $db->prepare("SELECT id FROM departments WHERE LOWER(name) = LOWER(:n) AND id != :id LIMIT 1");
            $chk->execute([':n' => $name, ':id' => $id]);
            if ($chk->fetch()) {
                redirect('departments.php?error=' . urlencode('Another department already uses that name.'));
            }

            $db->beginTransaction();
            $stmt = $db->prepare("
                UPDATE departments
                SET name = :name, code = :code, description = :desc, reports_to = :reports_to, is_active = :act, updated_at = :uat
                WHERE id = :id
            ");
            $stmt->execute([
                ':name'       => $name,
                ':code'       => $code,
                ':desc'       => $desc !== '' ? $desc : null,
                ':reports_to' => $reportsTo,
                ':act'        => $isAct,
                ':uat'        => $now,
                ':id'         => $id,
            ]);

            // Keep cached department text on linked users synced
            $db->prepare("UPDATE users SET department = :name WHERE department_id = :id")
               ->execute([':name' => $name, ':id' => $id]);

            // If the previous Incharge was explicitly replaced or cleared, unlink them from this department
            if ($prevInchargeId > 0 && $prevInchargeId !== $inchargeId) {
                $db->prepare("
                    UPDATE users
                    SET department_id = NULL, department = NULL, updated_at = :uat
                    WHERE id = :prev_id AND department_id = :did AND role IN ('JDR', 'HOD')
                ")->execute([
                    ':uat'     => $now,
                    ':prev_id' => $prevInchargeId,
                    ':did'     => $id,
                ]);
            }

            // Link the newly selected Incharge
            if ($inchargeId > 0) {
                $stmtU = $db->prepare("SELECT id, full_name, role FROM users WHERE id = :uid AND role != :admin_role LIMIT 1");
                $stmtU->execute([':uid' => $inchargeId, ':admin_role' => ROLE_ADMIN]);
                $incUser = $stmtU->fetch();
                if ($incUser) {
                    $newRole = in_array($incUser['role'], [ROLE_JDR, ROLE_HOD], true) ? $incUser['role'] : ROLE_HOD;
                    $db->prepare("
                        UPDATE users
                        SET department_id = :did, department = :dname, role = :role, updated_at = :uat
                        WHERE id = :uid
                    ")->execute([
                        ':did'   => $id,
                        ':dname' => $name,
                        ':role'  => $newRole,
                        ':uat'   => $now,
                        ':uid'   => $inchargeId,
                    ]);
                }
            }
            $db->commit();

            redirect('departments.php?msg=' . urlencode('Department "' . $name . '" updated successfully.'));
        }

        if ($action === 'toggle_status') {
            $id = (int)($_POST['department_id'] ?? 0);
            if ($id > 0) {
                $stmtCur = $db->prepare("SELECT name, is_active FROM departments WHERE id = :id LIMIT 1");
                $stmtCur->execute([':id' => $id]);
                $curDept = $stmtCur->fetch();
                if ($curDept) {
                    $newStatus = ((int)$curDept['is_active'] === 1) ? 0 : 1;
                    $db->prepare("UPDATE departments SET is_active = :act, updated_at = :uat WHERE id = :id")
                       ->execute([':act' => $newStatus, ':uat' => $now, ':id' => $id]);
                    $label = $newStatus === 1 ? 'activated' : 'deactivated';
                    redirect('departments.php?msg=' . urlencode('Department "' . $curDept['name'] . '" ' . $label . '.'));
                }
            }
        }

        if ($action === 'delete_department') {
            $id = (int)($_POST['department_id'] ?? 0);
            if ($id > 0) {
                $db->beginTransaction();
                $db->prepare("UPDATE users SET department_id = NULL, department = NULL, updated_at = :uat WHERE department_id = :id")
                   ->execute([':uat' => $now, ':id' => $id]);
                $db->prepare("DELETE FROM departments WHERE id = :id")->execute([':id' => $id]);
                $db->commit();
                redirect('departments.php?msg=' . urlencode('Department removed successfully. Any previously linked users are now unassigned and can be assigned to another department.'));
            }
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        redirect('departments.php?error=' . urlencode('Operation failed: ' . $e->getMessage()));
    }
}

// Fetch eligible users for the Incharge dropdown (non-Admin users, showing JDR & HOD first)
$assignableUsers = $db->query("
    SELECT u.id, u.full_name, u.email, u.role, u.department_id, u.is_active, u.approval_status,
           d.name AS dept_name
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.role IN ('JDR', 'HOD', 'NODAL_OFFICER', 'USER')
    ORDER BY
        CASE u.role WHEN 'JDR' THEN 0 WHEN 'HOD' THEN 1 ELSE 2 END ASC,
        u.full_name ASC
")->fetchAll();

$jdrUsers = [];
$hodUsers = [];
$otherUsers = [];
$deptInchargeMap = [];

foreach ($assignableUsers as $au) {
    if ($au['role'] === ROLE_JDR) {
        $jdrUsers[] = $au;
    } elseif ($au['role'] === ROLE_HOD) {
        $hodUsers[] = $au;
    } else {
        $otherUsers[] = $au;
    }

    if (!empty($au['department_id']) && in_array($au['role'], [ROLE_JDR, ROLE_HOD], true)) {
        $did = (int)$au['department_id'];
        // Prefer JDR role if both JDR and HOD are linked to the same department
        if (!isset($deptInchargeMap[$did]) || ($au['role'] === ROLE_JDR && $deptInchargeMap[$did]['role'] !== ROLE_JDR)) {
            $deptInchargeMap[$did] = $au;
        }
    }
}

// Compute overall summary counts for quick-filter chips (works on SQLite & MySQL)
$deptCountsRow = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(d.reports_to, 'incharge'))) = 'jdr' THEN 1 ELSE 0 END) AS jdr_count,
        SUM(CASE WHEN LOWER(TRIM(COALESCE(d.reports_to, 'incharge'))) != 'jdr' THEN 1 ELSE 0 END) AS incharge_count,
        SUM(CASE WHEN d.is_active = 1 THEN 1 ELSE 0 END) AS active_count,
        SUM(CASE WHEN d.is_active = 0 THEN 1 ELSE 0 END) AS inactive_count,
        SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM users u WHERE u.department_id = d.id AND u.role IN ('JDR', 'HOD')) THEN 1 ELSE 0 END) AS unassigned_incharge_count
    FROM departments d
")->fetch();
$deptCounts = [
    'total'      => (int)($deptCountsRow['total'] ?? 0),
    'jdr'        => (int)($deptCountsRow['jdr_count'] ?? 0),
    'incharge'   => (int)($deptCountsRow['incharge_count'] ?? 0),
    'active'     => (int)($deptCountsRow['active_count'] ?? 0),
    'inactive'   => (int)($deptCountsRow['inactive_count'] ?? 0),
    'unassigned' => (int)($deptCountsRow['unassigned_incharge_count'] ?? 0),
];

// Build filtered departments query
$where = [];
$params = [];
if ($search !== '') {
    $where[] = "(LOWER(d.name) LIKE LOWER(:q1) OR LOWER(d.code) LIKE LOWER(:q2) OR LOWER(COALESCE(d.description,'')) LIKE LOWER(:q3))";
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}
if ($reportsToFilter === 'jdr') {
    $where[] = "LOWER(TRIM(COALESCE(d.reports_to, 'incharge'))) = 'jdr'";
} elseif ($reportsToFilter === 'incharge') {
    $where[] = "LOWER(TRIM(COALESCE(d.reports_to, 'incharge'))) != 'jdr'";
}
if ($statusFilter === 'active') {
    $where[] = "d.is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $where[] = "d.is_active = 0";
}
if ($inchargeFilter === 'assigned') {
    $where[] = "EXISTS (SELECT 1 FROM users u WHERE u.department_id = d.id AND u.role IN ('JDR', 'HOD'))";
} elseif ($inchargeFilter === 'unassigned') {
    $where[] = "NOT EXISTS (SELECT 1 FROM users u WHERE u.department_id = d.id AND u.role IN ('JDR', 'HOD'))";
}
$whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

$stmtDepts = $db->prepare("
    SELECT d.*,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS user_count,
           (SELECT COUNT(*) FROM department_module_assignments dma WHERE dma.department_id = d.id) AS module_count
    FROM departments d
    {$whereSql}
    ORDER BY d.name ASC
");
$stmtDepts->execute($params);
$departments = $stmtDepts->fetchAll();

// Helper to build filter URLs while keeping current parameters
$buildDeptFilterUrl = static function (array $overrides) use ($search, $reportsToFilter, $statusFilter, $inchargeFilter): string {
    $query = [
        'q'          => $search,
        'reports_to' => $reportsToFilter,
        'status'     => $statusFilter,
        'incharge'   => $inchargeFilter,
    ];
    foreach ($overrides as $k => $v) {
        $query[$k] = $v;
    }
    $query = array_filter($query, static fn($val) => $val !== '');
    return base_url('departments.php' . (!empty($query) ? '?' . http_build_query($query) : ''));
};

// Helper to render dropdown options for Department Incharge
function render_incharge_options(array $jdrUsers, array $hodUsers, array $otherUsers): void {
    $fmt = static function (array $u): string {
        $deptInfo = !empty($u['dept_name']) ? ('Current: ' . $u['dept_name']) : 'Unassigned';
        $inactive = ((int)($u['is_active'] ?? 1) !== 1) ? ' • Inactive' : '';
        return htmlspecialchars($u['full_name'] . ' (' . $u['email'] . ') — ' . $deptInfo . $inactive);
    };
    echo '<option value="">-- No Incharge Assigned / Assign Later --</option>';
    if (!empty($jdrUsers)) {
        echo '<optgroup label="JDR Incharge">';
        foreach ($jdrUsers as $u) {
            echo '<option value="' . (int)$u['id'] . '" data-role="JDR">' . $fmt($u) . '</option>';
        }
        echo '</optgroup>';
    }
    if (!empty($hodUsers)) {
        echo '<optgroup label="HOD / Incharge">';
        foreach ($hodUsers as $u) {
            echo '<option value="' . (int)$u['id'] . '" data-role="HOD">' . $fmt($u) . '</option>';
        }
        echo '</optgroup>';
    }
    if (!empty($otherUsers)) {
        echo '<optgroup label="Other Users (Will be set as HOD / Incharge)">';
        foreach ($otherUsers as $u) {
            echo '<option value="' . (int)$u['id'] . '" data-role="NODAL_OFFICER">' . $fmt($u) . '</option>';
        }
        echo '</optgroup>';
    }
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Departments</h2>
            <p class="text-muted mb-0">Add and manage departments. Users register under a department, and modules are assigned directly to departments.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($isAdmin): ?>
                <a href="<?= base_url('assignments.php') ?>" class="btn btn-outline-secondary">
                    <i class="bi bi-building-check me-1"></i> Assign Modules
                </a>
                <button type="button" class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#addDepartmentModal">
                    <i class="bi bi-plus-circle-fill me-1"></i> Add Department
                </button>
            <?php else: ?>
                <span class="badge bg-info-subtle text-info-emphasis border border-info border-opacity-25 px-3 py-2">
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

    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <h6 class="fw-bold mb-0 text-dark">
                    <i class="bi bi-buildings-fill text-primary me-2"></i>
                    <?= $hasActiveFilters ? 'Filtered Departments' : 'All Departments' ?>
                    (<?= count($departments) ?><?= $hasActiveFilters ? ' of ' . $deptCounts['total'] : '' ?>)
                </h6>

                <!-- Quick Filter Tabs -->
                <div class="d-flex flex-wrap gap-1">
                    <a href="<?= base_url('departments.php') ?>"
                       class="btn btn-sm <?= !$hasActiveFilters ? 'btn-primary' : 'btn-outline-secondary' ?>">
                        All <span class="badge <?= !$hasActiveFilters ? 'bg-white text-primary' : 'bg-light text-dark border' ?> ms-1"><?= $deptCounts['total'] ?></span>
                    </a>
                    <a href="<?= $buildDeptFilterUrl(['reports_to' => ($reportsToFilter === 'jdr' ? '' : 'jdr')]) ?>"
                       class="btn btn-sm <?= $reportsToFilter === 'jdr' ? 'btn-warning text-dark fw-semibold' : 'btn-outline-secondary' ?>">
                        <i class="bi bi-arrow-right-circle me-1"></i>Reports to JDR
                        <span class="badge <?= $reportsToFilter === 'jdr' ? 'bg-dark text-white' : 'bg-light text-dark border' ?> ms-1"><?= $deptCounts['jdr'] ?></span>
                    </a>
                    <a href="<?= $buildDeptFilterUrl(['reports_to' => ($reportsToFilter === 'incharge' ? '' : 'incharge')]) ?>"
                       class="btn btn-sm <?= $reportsToFilter === 'incharge' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                        <i class="bi bi-diagram-3 me-1"></i>Reports to Incharge
                        <span class="badge <?= $reportsToFilter === 'incharge' ? 'bg-white text-primary' : 'bg-light text-dark border' ?> ms-1"><?= $deptCounts['incharge'] ?></span>
                    </a>
                    <a href="<?= $buildDeptFilterUrl(['incharge' => ($inchargeFilter === 'unassigned' ? '' : 'unassigned')]) ?>"
                       class="btn btn-sm <?= $inchargeFilter === 'unassigned' ? 'btn-danger' : 'btn-outline-secondary' ?>">
                        <i class="bi bi-person-exclamation me-1"></i>No Incharge
                        <span class="badge <?= $inchargeFilter === 'unassigned' ? 'bg-white text-danger' : 'bg-light text-dark border' ?> ms-1"><?= $deptCounts['unassigned'] ?></span>
                    </a>
                </div>
            </div>

            <form action="<?= base_url('departments.php') ?>" method="GET" class="row g-2 align-items-center">
                <div class="col-12 col-sm-6 col-lg-3">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                        <input type="text" class="form-control border-start-0" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search department name...">
                    </div>
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <select name="reports_to" class="form-select form-select-sm" aria-label="Filter by reporting line" onchange="this.form.submit()">
                        <option value="">All Reporting Lines</option>
                        <option value="jdr" <?= $reportsToFilter === 'jdr' ? 'selected' : '' ?>>JDR Directly</option>
                        <option value="incharge" <?= $reportsToFilter === 'incharge' ? 'selected' : '' ?>>Incharge (HOD)</option>
                    </select>
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <select name="status" class="form-select form-select-sm" aria-label="Filter by status" onchange="this.form.submit()">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
                <div class="col-6 col-sm-4 col-lg-2">
                    <select name="incharge" class="form-select form-select-sm" aria-label="Filter by incharge assignment" onchange="this.form.submit()">
                        <option value="">All Incharge</option>
                        <option value="assigned" <?= $inchargeFilter === 'assigned' ? 'selected' : '' ?>>Incharge Assigned</option>
                        <option value="unassigned" <?= $inchargeFilter === 'unassigned' ? 'selected' : '' ?>>Not Assigned</option>
                    </select>
                </div>
                <div class="col-6 col-sm-8 col-lg-3 d-flex justify-content-lg-end gap-2">
                    <button type="submit" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-funnel me-1"></i>Apply
                    </button>
                    <?php if ($hasActiveFilters): ?>
                        <a href="<?= base_url('departments.php') ?>" class="btn btn-sm btn-outline-secondary" title="Clear all filters">
                            <i class="bi bi-x-lg me-1"></i>Clear
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>Department Name</th>
                        <th>Reports To</th>
                        <th>Incharge (HOD / JDR)</th>
                        <th>Users</th>
                        <th>Assigned Modules</th>
                        <th>Status</th>
                        <?php if ($isAdmin): ?>
                            <th class="text-end">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($departments)): ?>
                        <tr>
                            <td colspan="<?= $isAdmin ? 7 : 6 ?>" class="text-center py-5 text-muted">
                                <i class="bi bi-buildings fs-1 d-block mb-2 opacity-50"></i>
                                <?php if ($hasActiveFilters): ?>
                                    <div class="fw-semibold text-dark mb-1">No departments match your selected filters</div>
                                    <p class="small mb-3">Try clearing or adjusting the reporting line, status, incharge, or search filter.</p>
                                    <a href="<?= base_url('departments.php') ?>" class="btn btn-outline-secondary btn-sm">
                                        <i class="bi bi-x-lg me-1"></i>Clear Filters
                                    </a>
                                <?php else: ?>
                                    <div class="fw-semibold text-dark mb-1">No departments found</div>
                                    <?php if ($isAdmin): ?>
                                        <p class="small mb-3">Click "Add Department" to create a department and assign its Incharge (HOD / JDR Incharge).</p>
                                        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addDepartmentModal">
                                            <i class="bi bi-plus-circle me-1"></i> Add Department
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($departments as $d): ?>
                            <?php
                                $did = (int)$d['id'];
                                $inc = $deptInchargeMap[$did] ?? null;
                                $incId = $inc ? (int)$inc['id'] : 0;
                                $deptReportsTo = (strtolower(trim((string)($d['reports_to'] ?? 'incharge'))) === 'jdr') ? 'jdr' : 'incharge';
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($d['name']) ?></div>
                                    <?php if (!empty($d['description'])): ?>
                                        <div class="text-muted fs-9 text-truncate mt-1" style="max-width: 280px;" title="<?= htmlspecialchars($d['description']) ?>"><?= htmlspecialchars($d['description']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($deptReportsTo === 'jdr'): ?>
                                        <span class="badge arms-badge-jdr fs-9"><i class="bi bi-arrow-right-circle me-1"></i>JDR Directly</span>
                                        <div class="text-muted fs-9 mt-1">HOD / Incharge reg. only</div>
                                    <?php else: ?>
                                        <span class="badge bg-light text-secondary border fs-9"><i class="bi bi-diagram-3 me-1"></i>Incharge</span>
                                        <div class="text-muted fs-9 mt-1">Nodal &amp; HOD reg.</div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($inc): ?>
                                        <div class="d-flex flex-column align-items-start">
                                            <?php if ($isAdmin): ?>
                                                <a href="<?= base_url('user-edit.php?id=' . $incId) ?>" class="fw-semibold text-dark text-decoration-none small">
                                                    <?= htmlspecialchars($inc['full_name']) ?>
                                                </a>
                                            <?php else: ?>
                                                <span class="fw-semibold text-dark small"><?= htmlspecialchars($inc['full_name']) ?></span>
                                            <?php endif; ?>
                                            <div class="d-flex align-items-center gap-1 mt-1">
                                                <?php if ($inc['role'] === ROLE_JDR): ?>
                                                    <span class="badge arms-badge-jdr fs-9"><i class="bi bi-patch-check-fill me-1"></i>JDR Incharge</span>
                                                <?php else: ?>
                                                    <span class="badge arms-badge-hod fs-9"><i class="bi bi-person-badge-fill me-1"></i>HOD / Incharge</span>
                                                <?php endif; ?>
                                                <span class="text-muted fs-9"><?= htmlspecialchars($inc['email']) ?></span>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25 fs-9">Not Assigned</span>
                                            <?php if ($isAdmin): ?>
                                                <button type="button"
                                                        class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold fs-8 btn-edit-dept"
                                                        data-focus-incharge="1"
                                                        data-id="<?= $did ?>"
                                                        data-name="<?= htmlspecialchars($d['name'], ENT_QUOTES) ?>"
                                                        data-description="<?= htmlspecialchars($d['description'] ?? '', ENT_QUOTES) ?>"
                                                        data-reports-to="<?= htmlspecialchars($deptReportsTo, ENT_QUOTES) ?>"
                                                        data-incharge="<?= $incId ?>"
                                                        data-active="<?= (int)$d['is_active'] ?>">
                                                    Assign
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= base_url('users.php?q=' . urlencode($d['name'])) ?>" class="badge bg-light text-dark border text-decoration-none">
                                        <i class="bi bi-people me-1 text-primary"></i><?= (int)$d['user_count'] ?> Users
                                    </a>
                                </td>
                                <td>
                                    <a href="<?= base_url('assignments.php?department_id=' . $did) ?>" class="badge bg-primary text-decoration-none">
                                        <i class="bi bi-boxes me-1"></i><?= (int)$d['module_count'] ?> Modules
                                    </a>
                                </td>
                                <td>
                                    <?php if ((int)$d['is_active'] === 1): ?>
                                        <span class="badge bg-success-subtle text-success border border-success border-opacity-25">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary-subtle text-secondary border border-secondary border-opacity-25">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($isAdmin): ?>
                                <td class="text-end">
                                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                        <button type="button"
                                                class="btn btn-sm btn-outline-primary btn-edit-dept"
                                                title="Edit Department & Incharge"
                                                data-id="<?= $did ?>"
                                                data-name="<?= htmlspecialchars($d['name'], ENT_QUOTES) ?>"
                                                data-description="<?= htmlspecialchars($d['description'] ?? '', ENT_QUOTES) ?>"
                                                data-reports-to="<?= htmlspecialchars($deptReportsTo, ENT_QUOTES) ?>"
                                                data-incharge="<?= $incId ?>"
                                                data-active="<?= (int)$d['is_active'] ?>">
                                            <i class="bi bi-pencil-square me-1"></i>Edit
                                        </button>
                                        <a href="<?= base_url('assignments.php?department_id=' . $did) ?>" class="btn btn-sm btn-outline-secondary" title="Assign Modules to Department">
                                            <i class="bi bi-boxes me-1"></i>Modules
                                        </a>
                                        <form action="<?= base_url('departments.php') ?>" method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="department_id" value="<?= $did ?>">
                                            <?php if ((int)$d['is_active'] === 1): ?>
                                                <button type="submit" class="btn btn-sm btn-outline-warning" title="Deactivate Department">
                                                    <i class="bi bi-pause-circle"></i>
                                                </button>
                                            <?php else: ?>
                                                <button type="submit" class="btn btn-sm btn-outline-success" title="Activate Department">
                                                    <i class="bi bi-play-circle"></i>
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-danger btn-delete-dept"
                                                title="Delete Department"
                                                data-id="<?= $did ?>"
                                                data-name="<?= htmlspecialchars($d['name'], ENT_QUOTES) ?>"
                                                data-users="<?= (int)$d['user_count'] ?>">
                                            <i class="bi bi-trash"></i>
                                        </button>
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
<!-- Modal: Add Department -->
<div class="modal fade" id="addDepartmentModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('departments.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="add_department">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-buildings-fill me-2"></i>Add New Department</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="name" id="add-dept-name" placeholder="e.g. JDR or Biotechnology &amp; Genetics" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="add-dept-reports-to">Reports To <span class="text-danger">*</span></label>
                    <select class="form-select" name="reports_to" id="add-dept-reports-to" required>
                        <option value="incharge" selected>Incharge (Nodal Officer submits to HOD / Incharge)</option>
                        <option value="jdr">JDR Directly (Reports directly to JDR Incharge)</option>
                    </select>
                    <div class="form-text">
                        Departments reporting to <strong>JDR Directly</strong> appear only under <strong>HOD / Incharge</strong> registration. Departments reporting to <strong>Incharge</strong> appear under both Nodal Officer and HOD / Incharge registration.
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Incharge (HOD / JDR Incharge)</label>
                    <select class="form-select" name="incharge_user_id" id="add-dept-incharge">
                        <?php render_incharge_options($jdrUsers, $hodUsers, $otherUsers); ?>
                    </select>
                    <div class="form-text">
                        Assign an existing user to this department. An existing <strong>JDR Incharge</strong> keeps the JDR role; a Nodal Officer chosen here is promoted to <strong>HOD / Incharge</strong>.
                    </div>
                </div>
                <div class="mb-0">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" rows="2" placeholder="Brief summary of department (optional)"></textarea>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Add Department</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Edit Department -->
<div class="modal fade" id="editDepartmentModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('departments.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_department">
            <input type="hidden" name="department_id" id="edit-dept-id">
            <input type="hidden" name="previous_incharge_id" id="edit-dept-prev-incharge" value="0">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit &amp; Update Department</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="name" id="edit-dept-name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="edit-dept-reports-to">Reports To <span class="text-danger">*</span></label>
                    <select class="form-select" name="reports_to" id="edit-dept-reports-to" required>
                        <option value="incharge">Incharge (Nodal Officer submits to HOD / Incharge)</option>
                        <option value="jdr">JDR Directly (Reports directly to JDR Incharge)</option>
                    </select>
                    <div class="form-text">
                        Departments reporting to <strong>JDR Directly</strong> appear only under <strong>HOD / Incharge</strong> registration and submit directly to JDR Incharge.
                    </div>
                </div>
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label fw-semibold mb-0" for="edit-dept-incharge">Department Incharge (HOD / JDR Incharge)</label>
                        <a href="<?= base_url('users.php') ?>" class="small text-decoration-none">Manage Users &rarr;</a>
                    </div>
                    <select class="form-select" name="incharge_user_id" id="edit-dept-incharge">
                        <?php render_incharge_options($jdrUsers, $hodUsers, $otherUsers); ?>
                    </select>
                    <div class="form-text">
                        Select who manages this department. Changing this unlinks the previous HOD / JDR Incharge from this department without deleting their account.
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" id="edit-dept-desc" rows="2"></textarea>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="edit-dept-active">
                    <label class="form-check-label fw-semibold" for="edit-dept-active">Department Active</label>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check2-circle me-1"></i>Update Department</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Delete Department Confirmation -->
<div class="modal fade" id="deleteDepartmentModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('departments.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="delete_department">
            <input type="hidden" name="department_id" id="delete-dept-id">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Delete Department</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-2">Are you sure you want to delete <strong id="delete-dept-name"></strong>?</p>
                <div class="alert alert-warning py-2 px-3 small mb-0">
                    <i class="bi bi-info-circle me-1"></i>
                    Its module assignments will be removed, and <strong id="delete-dept-users">0</strong> linked user(s) (including any Incharge) will become <strong>Unassigned</strong> so you can link them to another department later. User accounts are <strong>not</strong> deleted.
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger fw-semibold"><i class="bi bi-trash me-1"></i>Delete Department</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Open Edit Department modal
    const editModalEl = document.getElementById('editDepartmentModal');
    const editModal = new bootstrap.Modal(editModalEl);
    document.querySelectorAll('.btn-edit-dept').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('edit-dept-id').value = this.dataset.id;
            document.getElementById('edit-dept-name').value = this.dataset.name;
            document.getElementById('edit-dept-desc').value = this.dataset.description || '';
            document.getElementById('edit-dept-reports-to').value = (this.dataset.reportsTo === 'jdr') ? 'jdr' : 'incharge';
            document.getElementById('edit-dept-active').checked = (this.dataset.active === '1');
            const incVal = this.dataset.incharge && this.dataset.incharge !== '0' ? this.dataset.incharge : '';
            document.getElementById('edit-dept-incharge').value = incVal;
            document.getElementById('edit-dept-prev-incharge').value = incVal || '0';
            editModal.show();
            if (this.dataset.focusIncharge === '1') {
                setTimeout(() => document.getElementById('edit-dept-incharge').focus(), 250);
            }
        });
    });

    // Open Delete Department confirmation modal
    const delModal = new bootstrap.Modal(document.getElementById('deleteDepartmentModal'));
    document.querySelectorAll('.btn-delete-dept').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('delete-dept-id').value = this.dataset.id;
            document.getElementById('delete-dept-name').textContent = this.dataset.name;
            document.getElementById('delete-dept-users').textContent = this.dataset.users || '0';
            delModal.show();
        });
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
