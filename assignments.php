<?php
/**
 * Module Assignment Manager (JDR Admin Only)
 * Assigns modules strictly to Departments (NOT individual users).
 * Users registered under a Department automatically inherit access to that Department's modules.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin();
$db = getDb();
$currentUser = get_current_user_data();
$csrfToken = get_csrf_token();

$selectedDeptId = !empty($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$filterDeptId   = !empty($_GET['filter_dept']) ? (int)$_GET['filter_dept'] : 0;

// Handle POST Actions (CSRF-Protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('assignments.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    $now = date('Y-m-d H:i:s');

    // 1. Revoke single department-module assignment
    if ($action === 'remove_assignment') {
        $delId = (int)($_POST['assignment_id'] ?? 0);
        if ($delId > 0) {
            $db->prepare("DELETE FROM department_module_assignments WHERE id = :id")->execute([':id' => $delId]);
            $qs = $selectedDeptId ? "&department_id={$selectedDeptId}" : '';
            redirect('assignments.php?msg=' . urlencode('Department module assignment removed successfully.') . $qs);
        }
    }

    // 2. Save Module Assignments for a Selected Department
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
                redirect("assignments.php?department_id={$targetDeptId}&msg=" . urlencode('Department module assignments updated successfully.'));
            } catch (Throwable $e) {
                $db->rollBack();
                $error = 'Error updating assignments: ' . $e->getMessage();
            }
        } else {
            $error = 'Please select a valid department.';
        }
    }
}

// Fetch all departments
$allDepartments = get_all_departments(false);

// Default selected department
if (!$selectedDeptId && !empty($allDepartments)) {
    $selectedDeptId = (int)$allDepartments[0]['id'];
}

$selectedDept = $selectedDeptId ? get_department_by_id($selectedDeptId) : null;

// Fetch all active modules
$allModules = $db->query("SELECT * FROM modules WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

// Fetch currently assigned module IDs for the selected department
$assignedModuleIds = [];
if ($selectedDeptId) {
    $stmtAssigned = $db->prepare("SELECT module_id FROM department_module_assignments WHERE department_id = :did");
    $stmtAssigned->execute([':did' => $selectedDeptId]);
    $assignedModuleIds = array_map('intval', $stmtAssigned->fetchAll(PDO::FETCH_COLUMN));
}

// Fetch user count in selected department
$selectedDeptUserCount = 0;
if ($selectedDeptId) {
    $stmtUc = $db->prepare("SELECT COUNT(*) FROM users WHERE department_id = :did");
    $stmtUc->execute([':did' => $selectedDeptId]);
    $selectedDeptUserCount = (int)$stmtUc->fetchColumn();
}

// Fetch master list of department-module assignments (optionally filtered by department)
$assignWhere = '';
$assignParams = [];
if ($filterDeptId > 0) {
    $assignWhere = 'WHERE d.id = :dept_id';
    $assignParams[':dept_id'] = $filterDeptId;
}

$stmtList = $db->prepare("
    SELECT a.*,
           d.name AS dept_name, d.code AS dept_code, d.is_active AS dept_active,
           (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id) AS dept_user_count,
           m.name AS module_name, m.code AS module_code, m.icon AS module_icon
    FROM department_module_assignments a
    JOIN departments d ON a.department_id = d.id
    JOIN modules m ON a.module_id = m.id
    {$assignWhere}
    ORDER BY d.name ASC, m.name ASC
");
$stmtList->execute($assignParams);
$assignmentsList = $stmtList->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Assign Modules to Departments</h2>
            <p class="text-muted mb-0">JDR Admin Control: Assign modules directly to departments. Registered users automatically access only their department's modules.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= base_url('departments.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-buildings-fill me-1"></i> Manage Departments
            </a>
            <a href="<?= base_url('modules.php') ?>" class="btn btn-outline-dark">
                <i class="bi bi-boxes me-1"></i> View Modules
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
        <!-- Left Card: Configure Department Module Access -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-building-check text-primary me-2"></i>Configure Department Access
                    </h5>
                </div>
                <div class="card-body p-4">
                    <?php if (empty($allDepartments)): ?>
                        <div class="text-center py-4 text-muted">
                            <i class="bi bi-buildings fs-1 d-block mb-2 opacity-50"></i>
                            <div class="fw-semibold text-dark mb-1">No Departments Configured</div>
                            <p class="small mb-3">Create at least one Department before assigning modules.</p>
                            <a href="<?= base_url('departments.php') ?>" class="btn btn-primary btn-sm">
                                <i class="bi bi-plus-circle me-1"></i> Add Departments
                            </a>
                        </div>
                    <?php else: ?>
                        <!-- Department Selector Dropdown -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold">Select Department</label>
                            <select class="form-select" onchange="window.location.href='<?= base_url('assignments.php?department_id=') ?>' + this.value;">
                                <?php foreach ($allDepartments as $d): ?>
                                    <option value="<?= (int)$d['id'] ?>" <?= ((int)$d['id'] === $selectedDeptId) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)<?= ((int)$d['is_active'] !== 1) ? ' [Inactive]' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <?php if ($selectedDept): ?>
                            <div class="alert alert-light border small d-flex justify-content-between align-items-center mb-4 py-2 px-3">
                                <div>
                                    <span class="text-muted">Code:</span>
                                    <strong class="text-dark font-monospace ms-1"><?= htmlspecialchars($selectedDept['code']) ?></strong>
                                </div>
                                <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                    <i class="bi bi-people me-1"></i><?= $selectedDeptUserCount ?> Registered User<?= $selectedDeptUserCount === 1 ? '' : 's' ?>
                                </span>
                            </div>
                        <?php endif; ?>

                        <form action="<?= base_url('assignments.php') ?>" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="save_dept_assignments">
                            <input type="hidden" name="target_department_id" value="<?= $selectedDeptId ?>">

                            <label class="form-label fw-semibold text-secondary mb-2">Available Modules (Check to Assign to Department)</label>
                            <div class="list-group mb-4">
                                <?php foreach ($allModules as $mod): ?>
                                    <?php $isAssigned = in_array((int)$mod['id'], $assignedModuleIds, true); ?>
                                    <label class="list-group-item d-flex align-items-center p-3 <?= $isAssigned ? 'bg-primary-subtle border-primary-subtle' : '' ?>">
                                        <input class="form-check-input me-3 fs-5" type="checkbox" name="module_ids[]" value="<?= (int)$mod['id'] ?>" <?= $isAssigned ? 'checked' : '' ?>>
                                        <div class="flex-grow-1">
                                            <div class="d-flex align-items-center flex-wrap gap-1">
                                                <i class="bi <?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam') ?> text-primary me-1 fs-5"></i>
                                                <span class="fw-bold text-dark"><?= htmlspecialchars($mod['name']) ?></span>
                                                <span class="badge bg-light text-secondary border font-monospace ms-1"><?= htmlspecialchars($mod['code']) ?></span>
                                            </div>
                                            <small class="text-muted d-block mt-1"><?= htmlspecialchars($mod['description'] ?? '') ?></small>
                                        </div>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm">
                                <i class="bi bi-save-fill me-1"></i> Save Department Assignments
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Right Card: Master List of All Department Module Assignments -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-list-check text-primary me-2"></i>Active Department Assignments (<?= count($assignmentsList) ?>)
                    </h5>

                    <form action="<?= base_url('assignments.php') ?>" method="GET" class="d-flex align-items-center gap-2">
                        <?php if ($selectedDeptId): ?>
                            <input type="hidden" name="department_id" value="<?= $selectedDeptId ?>">
                        <?php endif; ?>
                        <select class="form-select form-select-sm" name="filter_dept" onchange="this.form.submit()" style="min-width: 190px;">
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
                                <th>Department</th>
                                <th>Module Name &amp; Code</th>
                                <th>Dept Users</th>
                                <th>Assigned Date</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($assignmentsList)): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-5 text-muted">
                                        <i class="bi bi-building-slash fs-2 d-block mb-2 opacity-50"></i>
                                        No active department module assignments. Use the panel on the left to assign modules to a department.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($assignmentsList as $item): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-bold text-dark">
                                                <?= htmlspecialchars($item['dept_name']) ?>
                                                <?php if ((int)$item['dept_active'] !== 1): ?>
                                                    <span class="badge bg-secondary fs-9 ms-1">Inactive</span>
                                                <?php endif; ?>
                                            </div>
                                            <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($item['dept_code']) ?></span>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <i class="bi <?= htmlspecialchars($item['module_icon'] ?: 'bi-box-seam') ?> text-primary me-2"></i>
                                                <span class="fw-semibold text-dark"><?= htmlspecialchars($item['module_name']) ?></span>
                                            </div>
                                            <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($item['module_code']) ?></span>
                                        </td>
                                        <td>
                                            <a href="<?= base_url('module-users.php?module_id=' . (int)$item['module_id']) ?>" class="badge bg-light text-dark border text-decoration-none">
                                                <i class="bi bi-people me-1 text-primary"></i><?= (int)$item['dept_user_count'] ?>
                                            </a>
                                        </td>
                                        <td class="text-muted fs-8"><?= format_date($item['assigned_at']) ?></td>
                                        <td class="text-end">
                                            <form action="<?= base_url('assignments.php' . ($selectedDeptId ? '?department_id=' . $selectedDeptId : '')) ?>" method="POST" class="d-inline" onsubmit="return confirm('Revoke access to this module for <?= htmlspecialchars($item['dept_name'], ENT_QUOTES) ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="remove_assignment">
                                                <input type="hidden" name="assignment_id" value="<?= (int)$item['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Revoke Department Access">
                                                    <i class="bi bi-x-circle me-1"></i> Revoke
                                                </button>
                                            </form>
                                        </td>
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

<?php include __DIR__ . '/includes/footer.php'; ?>
