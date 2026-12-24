<?php
/**
 * Module & Sub-Module Assignment Manager (Admin Only)
 * Assign modules or sub-modules strictly to Departments using either:
 *  - By Module / Sub-Module (pick 1 sub-module -> check 3-6 departments)
 *  - By Department (pick 1 department -> check its modules/sub-modules)
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin_or_director();
$db = getDb();
$currentUser = get_current_user_data();
$isAdmin = is_admin();
$isDirector = is_director();
$csrfToken = get_csrf_token();

$mode             = trim($_GET['mode'] ?? '');
$selectedDeptId   = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$selectedModuleId = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
$filterDeptId     = !empty($_GET['filter_dept']) ? (int)$_GET['filter_dept'] : 0;
$filterModuleId   = !empty($_GET['filter_module']) ? (int)$_GET['filter_module'] : 0;

if (!in_array($mode, ['module', 'department'], true)) {
    $mode = ($selectedModuleId > 0) ? 'module' : 'department';
}

// Handle POST Actions (CSRF-Protected, Admin Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isAdmin) {
        redirect('assignments.php?error=' . urlencode('Director account has view-only access and cannot modify module assignments.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('assignments.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    $now = date('Y-m-d H:i:s');
    $returnMode = trim($_POST['return_mode'] ?? $mode);

    // 1. Revoke single department-module assignment
    if ($action === 'remove_assignment') {
        $delId = (int)($_POST['assignment_id'] ?? 0);
        if ($delId > 0) {
            $db->prepare("DELETE FROM department_module_assignments WHERE id = :id")->execute([':id' => $delId]);
            $qs = http_build_query(array_filter([
                'mode'          => $returnMode,
                'department_id' => $selectedDeptId ?: null,
                'module_id'     => $selectedModuleId ?: null,
                'filter_dept'   => $filterDeptId ?: null,
                'filter_module' => $filterModuleId ?: null,
                'msg'           => 'Department module assignment removed successfully.',
            ]));
            redirect('assignments.php?' . $qs);
        }
    }

    // 2. Save Module Assignments for a Selected Department (Department -> Modules)
    if ($action === 'save_dept_assignments') {
        $targetDeptId = (int)($_POST['target_department_id'] ?? 0);
        $selectedModuleIds = isset($_POST['module_ids']) && is_array($_POST['module_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $_POST['module_ids']), fn($v) => $v > 0)))
            : [];

        if ($targetDeptId > 0) {
            $db->beginTransaction();
            try {
                $db->prepare("DELETE FROM department_module_assignments WHERE department_id = :did")
                   ->execute([':did' => $targetDeptId]);

                if (!empty($selectedModuleIds)) {
                    $insStmt = $db->prepare("
                        INSERT INTO department_module_assignments (department_id, module_id, assigned_by, assigned_at)
                        VALUES (:did, :mid, :admin_id, :now)
                    ");
                    foreach ($selectedModuleIds as $mid) {
                        $insStmt->execute([
                            ':did'      => $targetDeptId,
                            ':mid'      => $mid,
                            ':admin_id' => $currentUser['id'],
                            ':now'      => $now,
                        ]);
                    }
                }
                $db->commit();
                redirect("assignments.php?mode=department&department_id={$targetDeptId}&msg=" . urlencode('Department module assignments updated successfully.'));
            } catch (Throwable $e) {
                $db->rollBack();
                $error = 'Error updating assignments: ' . $e->getMessage();
            }
        } else {
            $error = 'Please select a valid department.';
        }
    }

    // 3. Save Department Assignments for a Selected Module / Sub-Module (Module -> Departments)
    if ($action === 'save_module_assignments') {
        $targetModuleId = (int)($_POST['target_module_id'] ?? 0);
        $selectedDeptIds = isset($_POST['department_ids']) && is_array($_POST['department_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $_POST['department_ids']), fn($v) => $v > 0)))
            : [];

        if ($targetModuleId > 0) {
            $db->beginTransaction();
            try {
                $db->prepare("DELETE FROM department_module_assignments WHERE module_id = :mid")
                   ->execute([':mid' => $targetModuleId]);

                if (!empty($selectedDeptIds)) {
                    $insStmt = $db->prepare("
                        INSERT INTO department_module_assignments (department_id, module_id, assigned_by, assigned_at)
                        VALUES (:did, :mid, :admin_id, :now)
                    ");
                    foreach ($selectedDeptIds as $did) {
                        $insStmt->execute([
                            ':did'      => $did,
                            ':mid'      => $targetModuleId,
                            ':admin_id' => $currentUser['id'],
                            ':now'      => $now,
                        ]);
                    }
                }
                $db->commit();
                redirect("assignments.php?mode=module&module_id={$targetModuleId}&msg=" . urlencode('Assigned departments updated for this module/sub-module.'));
            } catch (Throwable $e) {
                $db->rollBack();
                $error = 'Error updating assignments: ' . $e->getMessage();
            }
        } else {
            $error = 'Please select a valid module or sub-module.';
        }
    }
}

// Fetch all departments & hierarchical modules
$allDepartments = get_all_departments(false);
$allModules     = get_modules_with_parent(true);

// Group modules by parent for clean display
$topLevelModules = [];
$subModulesByParent = [];
$modulesById = [];
foreach ($allModules as $m) {
    $modulesById[(int)$m['id']] = $m;
    $pid = !empty($m['parent_id']) ? (int)$m['parent_id'] : 0;
    if ($pid > 0) {
        $subModulesByParent[$pid][] = $m;
    } else {
        $topLevelModules[] = $m;
    }
}

// Defaults
if (!$selectedDeptId && !empty($allDepartments)) {
    $selectedDeptId = (int)$allDepartments[0]['id'];
}
if (!$selectedModuleId && !empty($allModules)) {
    $selectedModuleId = (int)$allModules[0]['id'];
}

$selectedDept   = $selectedDeptId ? get_department_by_id($selectedDeptId) : null;
$selectedModule = $selectedModuleId ? ($modulesById[$selectedModuleId] ?? null) : null;

// Assigned IDs for current selection
$assignedModuleIds = [];
$selectedDeptUserCount = 0;
if ($selectedDeptId) {
    $stmtAssigned = $db->prepare("SELECT module_id FROM department_module_assignments WHERE department_id = :did");
    $stmtAssigned->execute([':did' => $selectedDeptId]);
    $assignedModuleIds = array_map('intval', $stmtAssigned->fetchAll(PDO::FETCH_COLUMN));

    $stmtUc = $db->prepare("SELECT COUNT(*) FROM users WHERE department_id = :did");
    $stmtUc->execute([':did' => $selectedDeptId]);
    $selectedDeptUserCount = (int)$stmtUc->fetchColumn();
}

$assignedDeptIdsForModule = [];
if ($selectedModuleId) {
    $stmtAssD = $db->prepare("SELECT department_id FROM department_module_assignments WHERE module_id = :mid");
    $stmtAssD->execute([':mid' => $selectedModuleId]);
    $assignedDeptIdsForModule = array_map('intval', $stmtAssD->fetchAll(PDO::FETCH_COLUMN));
}

// User count per department for quick preview
$deptUserCounts = [];
foreach ($db->query("SELECT department_id, COUNT(*) AS cnt FROM users WHERE department_id IS NOT NULL GROUP BY department_id")->fetchAll() as $r) {
    $deptUserCounts[(int)$r['department_id']] = (int)$r['cnt'];
}

// Master list of active assignments
$assignWhere = [];
$assignParams = [];
if ($filterDeptId > 0) {
    $assignWhere[] = 'd.id = :dept_id';
    $assignParams[':dept_id'] = $filterDeptId;
}
if ($filterModuleId > 0) {
    $assignWhere[] = '(m.id = :mod_id OR m.parent_id = :mod_id2)';
    $assignParams[':mod_id']  = $filterModuleId;
    $assignParams[':mod_id2'] = $filterModuleId;
}
$whereSql = !empty($assignWhere) ? 'WHERE ' . implode(' AND ', $assignWhere) : '';

$stmtList = $db->prepare("
    SELECT a.*,
           d.name AS dept_name, d.is_active AS dept_active,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS dept_user_count,
           m.name AS module_name, m.parent_id AS module_parent_id, m.icon AS module_icon,
           pm.name AS parent_module_name
    FROM department_module_assignments a
    JOIN departments d ON a.department_id = d.id
    JOIN modules m ON a.module_id = m.id
    LEFT JOIN modules pm ON pm.id = m.parent_id
    {$whereSql}
    ORDER BY COALESCE(pm.display_order, m.display_order, 0) ASC,
             COALESCE(pm.name, m.name) ASC,
             CASE WHEN m.parent_id IS NULL THEN 0 ELSE 1 END ASC,
             COALESCE(m.display_order, 0) ASC,
             m.name ASC,
             d.name ASC
");
$stmtList->execute($assignParams);
$assignmentsList = $stmtList->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Assign Modules &amp; Sub-Modules</h2>
            <p class="text-muted mb-0">
                <?= $isAdmin ? 'Divide any module or sub-module across the exact departments that should submit it. Users automatically inherit their department\'s assignments.' : 'View which modules and sub-modules are assigned to each department (read-only).' ?>
            </p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if (!$isAdmin): ?>
                <span class="badge bg-dark-subtle text-dark border fw-semibold py-2 px-2">
                    <i class="bi bi-eye-fill me-1"></i>View-Only Mode
                </span>
            <?php endif; ?>
            <a href="<?= base_url('departments.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-buildings-fill me-1"></i> <?= $isAdmin ? 'Manage Departments' : 'Departments' ?>
            </a>
            <a href="<?= base_url('modules.php') ?>" class="btn btn-outline-dark">
                <i class="bi bi-boxes me-1"></i> <?= $isAdmin ? 'Manage Modules' : 'Modules' ?>
            </a>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error']) || isset($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error'] ?? $error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Left Card: Assignment Configurator (By Module OR By Department) -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3">
                    <div class="btn-group w-100" role="group" aria-label="Assignment Mode">
                        <a href="<?= base_url('assignments.php?mode=module' . ($selectedModuleId ? '&module_id=' . $selectedModuleId : '')) ?>"
                           class="btn btn-sm <?= $mode === 'module' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <i class="bi bi-layers me-1"></i>By Module / Sub-Module
                        </a>
                        <a href="<?= base_url('assignments.php?mode=department' . ($selectedDeptId ? '&department_id=' . $selectedDeptId : '')) ?>"
                           class="btn btn-sm <?= $mode === 'department' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <i class="bi bi-building-check me-1"></i>By Department
                        </a>
                    </div>
                </div>
                <div class="card-body p-4">
                    <?php if (empty($allDepartments) || empty($allModules)): ?>
                        <div class="text-center py-4 text-muted">
                            <i class="bi bi-buildings fs-1 d-block mb-2 opacity-50"></i>
                            <div class="fw-semibold text-dark mb-1">Setup Required</div>
                            <p class="small mb-3">Ensure at least one Department and one active Module exist before assigning.</p>
                            <a href="<?= base_url('departments.php') ?>" class="btn btn-primary btn-sm">Add Departments</a>
                        </div>

                    <?php elseif ($mode === 'module'): ?>
                        <!-- MODULE-FIRST ASSIGNMENT: Pick 1 module/sub-module -> Check multiple departments -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Select Module or Sub-Module</label>
                            <select class="form-select" onchange="window.location.href='<?= base_url('assignments.php?mode=module&module_id=') ?>' + this.value;">
                                <?php foreach ($topLevelModules as $tm): ?>
                                    <?php $subs = $subModulesByParent[(int)$tm['id']] ?? []; ?>
                                    <?php if (!empty($subs)): ?>
                                        <optgroup label="<?= htmlspecialchars($tm['name']) ?>">
                                            <option value="<?= (int)$tm['id'] ?>" <?= ((int)$tm['id'] === $selectedModuleId) ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($tm['name']) ?> (Parent)
                                            </option>
                                            <?php foreach ($subs as $sm): ?>
                                                <option value="<?= (int)$sm['id'] ?>" <?= ((int)$sm['id'] === $selectedModuleId) ? 'selected' : '' ?>>
                                                    &#8627; <?= htmlspecialchars($sm['name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php else: ?>
                                        <option value="<?= (int)$tm['id'] ?>" <?= ((int)$tm['id'] === $selectedModuleId) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($tm['name']) ?>
                                        </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php if ($selectedModule): ?>
                            <div class="alert alert-light border small d-flex justify-content-between align-items-center mb-3 py-2 px-3">
                                <div>
                                    <?php if (!empty($selectedModule['parent_module_name'])): ?>
                                        <div class="text-muted fs-9"><?= htmlspecialchars($selectedModule['parent_module_name']) ?></div>
                                    <?php endif; ?>
                                    <div class="fw-semibold text-dark">
                                        <i class="bi <?= htmlspecialchars($selectedModule['icon'] ?: 'bi-box-seam') ?> me-1 text-primary"></i>
                                        <?= htmlspecialchars($selectedModule['name']) ?>
                                    </div>
                                </div>
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                    <?= count($assignedDeptIdsForModule) ?> Dept<?= count($assignedDeptIdsForModule) === 1 ? '' : 's' ?>
                                </span>
                            </div>
                        <?php endif; ?>

                        <form action="<?= base_url('assignments.php') ?>" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="save_module_assignments">
                            <input type="hidden" name="return_mode" value="module">
                            <input type="hidden" name="target_module_id" value="<?= $selectedModuleId ?>">

                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label fw-semibold text-secondary mb-0">
                                    <?= $isAdmin ? 'Select Departments for This Item' : 'Assigned Departments for This Item' ?>
                                </label>
                                <?php if ($isAdmin): ?>
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="btnCheckAllDepts">Select All</button>
                                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none text-secondary" id="btnClearAllDepts">Clear</button>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="list-group mb-4">
                                <?php foreach ($allDepartments as $d): ?>
                                    <?php
                                        $did = (int)$d['id'];
                                        $isChecked = in_array($did, $assignedDeptIdsForModule, true);
                                        $uCnt = $deptUserCounts[$did] ?? 0;
                                    ?>
                                    <label class="list-group-item d-flex align-items-center p-3 <?= $isChecked ? 'bg-primary-subtle border-primary-subtle' : '' ?>">
                                        <input class="form-check-input me-3 fs-5 dept-check-input" type="checkbox" name="department_ids[]" value="<?= $did ?>" <?= $isChecked ? 'checked' : '' ?> <?= !$isAdmin ? 'disabled' : '' ?>>
                                        <div class="flex-grow-1">
                                            <div class="fw-semibold text-dark">
                                                <?= htmlspecialchars($d['name']) ?>
                                                <?php if ((int)$d['is_active'] !== 1): ?>
                                                    <span class="badge bg-secondary fs-9 ms-1">Inactive</span>
                                                <?php endif; ?>
                                            </div>
                                            <small class="text-muted"><?= $uCnt ?> registered user<?= $uCnt === 1 ? '' : 's' ?></small>
                                        </div>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <?php if ($isAdmin): ?>
                                <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm">
                                    <i class="bi bi-save-fill me-1"></i> Save Assigned Departments
                                </button>
                            <?php endif; ?>
                        </form>

                    <?php else: ?>
                        <!-- DEPARTMENT-FIRST ASSIGNMENT: Pick 1 department -> Check multiple modules/sub-modules -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Select Department</label>
                            <select class="form-select" onchange="window.location.href='<?= base_url('assignments.php?mode=department&department_id=') ?>' + this.value;">
                                <?php foreach ($allDepartments as $d): ?>
                                    <option value="<?= (int)$d['id'] ?>" <?= ((int)$d['id'] === $selectedDeptId) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['name']) ?><?= ((int)$d['is_active'] !== 1) ? ' [Inactive]' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php if ($selectedDept): ?>
                            <div class="alert alert-light border small d-flex justify-content-between align-items-center mb-3 py-2 px-3">
                                <div class="fw-semibold text-dark">
                                    <i class="bi bi-building me-1 text-primary"></i><?= htmlspecialchars($selectedDept['name']) ?>
                                </div>
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                    <i class="bi bi-people me-1"></i><?= $selectedDeptUserCount ?> User<?= $selectedDeptUserCount === 1 ? '' : 's' ?>
                                </span>
                            </div>
                        <?php endif; ?>

                        <form action="<?= base_url('assignments.php') ?>" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="save_dept_assignments">
                            <input type="hidden" name="return_mode" value="department">
                            <input type="hidden" name="target_department_id" value="<?= $selectedDeptId ?>">

                            <label class="form-label fw-semibold text-secondary mb-2">Available Modules &amp; Sub-Modules</label>
                            <div class="list-group mb-4">
                                <?php foreach ($topLevelModules as $tm): ?>
                                    <?php
                                        $isAssigned = in_array((int)$tm['id'], $assignedModuleIds, true);
                                        $subs = $subModulesByParent[(int)$tm['id']] ?? [];
                                    ?>
                                    <label class="list-group-item d-flex align-items-center p-3 <?= $isAssigned ? 'bg-primary-subtle border-primary-subtle' : '' ?>">
                                        <input class="form-check-input me-3 fs-5" type="checkbox" name="module_ids[]" value="<?= (int)$tm['id'] ?>" <?= $isAssigned ? 'checked' : '' ?> <?= !$isAdmin ? 'disabled' : '' ?>>
                                        <div class="flex-grow-1">
                                            <div class="d-flex align-items-center gap-2">
                                                <i class="bi <?= htmlspecialchars($tm['icon'] ?: 'bi-box-seam') ?> text-primary"></i>
                                                <span class="fw-bold text-dark"><?= htmlspecialchars($tm['name']) ?></span>
                                                <?php if (!empty($subs)): ?>
                                                    <span class="badge bg-light text-secondary border fs-9"><?= count($subs) ?> sub-modules</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($tm['description'])): ?>
                                                <small class="text-muted d-block mt-1"><?= htmlspecialchars($tm['description']) ?></small>
                                            <?php endif; ?>
                                        </div>
                                    </label>
                                    <?php foreach ($subs as $sm): ?>
                                        <?php $smAssigned = in_array((int)$sm['id'], $assignedModuleIds, true); ?>
                                        <label class="list-group-item d-flex align-items-center py-2 px-3 ps-5 <?= $smAssigned ? 'bg-primary-subtle border-primary-subtle' : 'bg-light bg-opacity-50' ?>">
                                            <input class="form-check-input me-2" type="checkbox" name="module_ids[]" value="<?= (int)$sm['id'] ?>" <?= $smAssigned ? 'checked' : '' ?> <?= !$isAdmin ? 'disabled' : '' ?>>
                                            <i class="bi bi-arrow-return-right text-muted me-2 small"></i>
                                            <div class="flex-grow-1">
                                                <span class="fw-semibold text-dark small"><?= htmlspecialchars($sm['name']) ?></span>
                                            </div>
                                        </label>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </div>

                            <?php if ($isAdmin): ?>
                                <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm">
                                    <i class="bi bi-save-fill me-1"></i> Save Department Assignments
                                </button>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Right Card: Master List of Active Assignments -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-list-check text-primary me-2"></i>Active Assignments (<?= count($assignmentsList) ?>)
                    </h5>

                    <form action="<?= base_url('assignments.php') ?>" method="GET" class="d-flex flex-wrap align-items-center gap-2">
                        <input type="hidden" name="mode" value="<?= htmlspecialchars($mode) ?>">
                        <?php if ($selectedDeptId): ?>
                            <input type="hidden" name="department_id" value="<?= $selectedDeptId ?>">
                        <?php endif; ?>
                        <?php if ($selectedModuleId): ?>
                            <input type="hidden" name="module_id" value="<?= $selectedModuleId ?>">
                        <?php endif; ?>

                        <select class="form-select form-select-sm" name="filter_module" onchange="this.form.submit()" style="min-width: 170px;">
                            <option value="0">All Modules</option>
                            <?php foreach ($topLevelModules as $tm): ?>
                                <option value="<?= (int)$tm['id'] ?>" <?= $filterModuleId === (int)$tm['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($tm['name']) ?>
                                </option>
                                <?php foreach ($subModulesByParent[(int)$tm['id']] ?? [] as $sm): ?>
                                    <option value="<?= (int)$sm['id'] ?>" <?= $filterModuleId === (int)$sm['id'] ? 'selected' : '' ?>>
                                        &#8627; <?= htmlspecialchars($sm['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </select>

                        <select class="form-select form-select-sm" name="filter_dept" onchange="this.form.submit()" style="min-width: 165px;">
                            <option value="0">All Departments</option>
                            <?php foreach ($allDepartments as $d): ?>
                                <option value="<?= (int)$d['id'] ?>" <?= $filterDeptId === (int)$d['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($d['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>

                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Module / Sub-Module</th>
                                <th>Department</th>
                                <th>Users</th>
                                <th>Assigned</th>
                                <?php if ($isAdmin): ?>
                                    <th class="text-end">Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($assignmentsList)): ?>
                                <tr>
                                    <td colspan="<?= $isAdmin ? 5 : 4 ?>" class="text-center py-5 text-muted">
                                        <i class="bi bi-building-slash fs-2 d-block mb-2 opacity-50"></i>
                                        No active assignments match the selected filter.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($assignmentsList as $item): ?>
                                    <tr>
                                        <td>
                                            <?php if (!empty($item['parent_module_name'])): ?>
                                                <div class="text-muted fs-9 fw-semibold">
                                                    <?= htmlspecialchars($item['parent_module_name']) ?>
                                                </div>
                                            <?php endif; ?>
                                            <div class="d-flex align-items-center">
                                                <i class="bi <?= htmlspecialchars($item['module_icon'] ?: 'bi-box-seam') ?> text-primary me-2"></i>
                                                <span class="fw-semibold text-dark"><?= htmlspecialchars($item['module_name']) ?></span>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark">
                                                <?= htmlspecialchars($item['dept_name']) ?>
                                                <?php if ((int)$item['dept_active'] !== 1): ?>
                                                    <span class="badge bg-secondary fs-9 ms-1">Inactive</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($isAdmin): ?>
                                                <a href="<?= base_url('module-users.php?module_id=' . (int)$item['module_id']) ?>" class="badge bg-light text-dark border text-decoration-none">
                                                    <i class="bi bi-people me-1 text-primary"></i><?= (int)$item['dept_user_count'] ?>
                                                </a>
                                            <?php else: ?>
                                                <span class="badge bg-light text-dark border">
                                                    <i class="bi bi-people me-1 text-primary"></i><?= (int)$item['dept_user_count'] ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-muted fs-8"><?= format_date($item['assigned_at']) ?></td>
                                        <?php if ($isAdmin): ?>
                                            <td class="text-end">
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-danger btn-revoke-assign"
                                                        data-id="<?= (int)$item['id'] ?>"
                                                        data-dept="<?= htmlspecialchars($item['dept_name'], ENT_QUOTES) ?>"
                                                        data-mod="<?= htmlspecialchars($item['module_name'], ENT_QUOTES) ?>">
                                                    <i class="bi bi-x-circle me-1"></i>Revoke
                                                </button>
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
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Revoke Confirmation Modal -->
<div class="modal fade" id="revokeAssignModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('assignments.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="remove_assignment">
            <input type="hidden" name="return_mode" value="<?= htmlspecialchars($mode) ?>">
            <input type="hidden" name="assignment_id" id="revoke-assign-id">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-x-circle me-2"></i>Revoke Department Access</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-0">Revoke access to <strong id="revoke-mod-name"></strong> for <strong id="revoke-dept-name"></strong>?</p>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger fw-semibold">Revoke Access</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.getElementById('btnCheckAllDepts')?.addEventListener('click', function () {
        document.querySelectorAll('.dept-check-input').forEach(cb => cb.checked = true);
    });
    document.getElementById('btnClearAllDepts')?.addEventListener('click', function () {
        document.querySelectorAll('.dept-check-input').forEach(cb => cb.checked = false);
    });

    const revokeModalEl = document.getElementById('revokeAssignModal');
    document.querySelectorAll('.btn-revoke-assign').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('revoke-assign-id').value = btn.dataset.id;
            document.getElementById('revoke-dept-name').textContent = btn.dataset.dept;
            document.getElementById('revoke-mod-name').textContent = btn.dataset.mod;
            bootstrap.Modal.getOrCreateInstance(revokeModalEl).show();
        });
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
