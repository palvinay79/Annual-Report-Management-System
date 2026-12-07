<?php
/**
 * Departments Management (JDR Admin Only)
 * Allows Admin to add, edit, activate/deactivate, and delete unlimited Departments.
 * Users register under a Department, and Modules are assigned to Departments.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin();
$db = getDb();
$csrfToken = get_csrf_token();

$search = trim($_GET['q'] ?? '');

// Handle POST Actions (CSRF-Protected)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('departments.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    $now = date('Y-m-d H:i:s');

    try {
        if ($action === 'add_department') {
            $name = trim($_POST['name'] ?? '');
            $code = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($_POST['code'] ?? '')));
            $desc = trim($_POST['description'] ?? '');

            if ($name === '' || $code === '') {
                redirect('departments.php?error=' . urlencode('Department Name and Code are required.'));
            }

            $chk = $db->prepare("SELECT id FROM departments WHERE LOWER(name) = LOWER(:n) OR UPPER(code) = UPPER(:c) LIMIT 1");
            $chk->execute([':n' => $name, ':c' => $code]);
            if ($chk->fetch()) {
                redirect('departments.php?error=' . urlencode('A department with that name or code already exists.'));
            }

            $stmt = $db->prepare("
                INSERT INTO departments (name, code, description, is_active, created_at, updated_at)
                VALUES (:name, :code, :desc, 1, :cat, :uat)
            ");
            $stmt->execute([
                ':name' => $name,
                ':code' => $code,
                ':desc' => $desc !== '' ? $desc : null,
                ':cat'  => $now,
                ':uat'  => $now,
            ]);
            redirect('departments.php?msg=' . urlencode('Department "' . $name . '" added successfully.'));
        }

        if ($action === 'edit_department') {
            $id    = (int)($_POST['department_id'] ?? 0);
            $name  = trim($_POST['name'] ?? '');
            $code  = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '_', trim($_POST['code'] ?? '')));
            $desc  = trim($_POST['description'] ?? '');
            $isAct = !empty($_POST['is_active']) ? 1 : 0;

            if ($id <= 0 || $name === '' || $code === '') {
                redirect('departments.php?error=' . urlencode('Valid Department Name and Code are required.'));
            }

            $chk = $db->prepare("SELECT id FROM departments WHERE (LOWER(name) = LOWER(:n) OR UPPER(code) = UPPER(:c)) AND id != :id LIMIT 1");
            $chk->execute([':n' => $name, ':c' => $code, ':id' => $id]);
            if ($chk->fetch()) {
                redirect('departments.php?error=' . urlencode('Another department already uses that name or code.'));
            }

            $stmt = $db->prepare("
                UPDATE departments
                SET name = :name, code = :code, description = :desc, is_active = :act, updated_at = :uat
                WHERE id = :id
            ");
            $stmt->execute([
                ':name' => $name,
                ':code' => $code,
                ':desc' => $desc !== '' ? $desc : null,
                ':act'  => $isAct,
                ':uat'  => $now,
                ':id'   => $id,
            ]);

            // Keep cached department text on linked users synced
            $db->prepare("UPDATE users SET department = :name WHERE department_id = :id")
               ->execute([':name' => $name, ':id' => $id]);

            redirect('departments.php?msg=' . urlencode('Department "' . $name . '" updated successfully.'));
        }

        if ($action === 'delete_department') {
            $id = (int)($_POST['department_id'] ?? 0);
            if ($id > 0) {
                $db->prepare("UPDATE users SET department_id = NULL, department = NULL WHERE department_id = :id")->execute([':id' => $id]);
                $db->prepare("DELETE FROM departments WHERE id = :id")->execute([':id' => $id]);
                redirect('departments.php?msg=' . urlencode('Department removed successfully.'));
            }
        }
    } catch (Throwable $e) {
        redirect('departments.php?error=' . urlencode('Operation failed: ' . $e->getMessage()));
    }
}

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

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Departments</h2>
            <p class="text-muted mb-0">Add and manage departments. Users register under a department, and modules are assigned directly to departments.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= base_url('assignments.php') ?>" class="btn btn-outline-secondary">
                <i class="bi bi-building-check me-1"></i> Assign Modules
            </a>
            <button type="button" class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#addDepartmentModal">
                <i class="bi bi-plus-circle-fill me-1"></i> Add Department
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

    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="bi bi-buildings-fill text-primary me-2"></i>All Departments (<?= count($departments) ?>)
            </h6>

            <form action="<?= base_url('departments.php') ?>" method="GET" class="d-flex gap-2">
                <div class="input-group input-group-sm" style="min-width: 240px;">
                    <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" class="form-control border-start-0" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search department or code...">
                    <?php if ($search !== ''): ?>
                        <a href="<?= base_url('departments.php') ?>" class="btn btn-outline-secondary" title="Clear"><i class="bi bi-x"></i></a>
                    <?php endif; ?>
                </div>
                <button type="submit" class="btn btn-sm btn-outline-primary">Search</button>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>Department Name &amp; Code</th>
                        <th>Description</th>
                        <th>Users</th>
                        <th>Assigned Modules</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($departments)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                <i class="bi bi-buildings fs-1 d-block mb-2 opacity-50"></i>
                                <div class="fw-semibold text-dark mb-1">No departments found</div>
                                <p class="small mb-3">Click "Add Department" to create your first department.</p>
                                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addDepartmentModal">
                                    <i class="bi bi-plus-circle me-1"></i> Add Department
                                </button>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($departments as $d): ?>
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($d['name']) ?></div>
                                    <span class="badge bg-light text-secondary border font-monospace fs-9"><?= htmlspecialchars($d['code']) ?></span>
                                </td>
                                <td class="text-muted small">
                                    <?= !empty($d['description']) ? htmlspecialchars($d['description']) : '<span class="fst-italic">—</span>' ?>
                                </td>
                                <td>
                                    <a href="<?= base_url('users.php?q=' . urlencode($d['name'])) ?>" class="badge bg-light text-dark border text-decoration-none">
                                        <i class="bi bi-people me-1 text-primary"></i><?= (int)$d['user_count'] ?> Users
                                    </a>
                                </td>
                                <td>
                                    <a href="<?= base_url('assignments.php?department_id=' . (int)$d['id']) ?>" class="badge bg-primary text-decoration-none">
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
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= base_url('assignments.php?department_id=' . (int)$d['id']) ?>" class="btn btn-sm btn-outline-primary" title="Assign Modules to Department">
                                            <i class="bi bi-boxes me-1"></i>Assign Modules
                                        </a>
                                        <button type="button"
                                                class="btn btn-sm btn-outline-secondary btn-edit-dept"
                                                title="Edit Department"
                                                data-id="<?= (int)$d['id'] ?>"
                                                data-name="<?= htmlspecialchars($d['name'], ENT_QUOTES) ?>"
                                                data-code="<?= htmlspecialchars($d['code'], ENT_QUOTES) ?>"
                                                data-description="<?= htmlspecialchars($d['description'] ?? '', ENT_QUOTES) ?>"
                                                data-active="<?= (int)$d['is_active'] ?>">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form action="<?= base_url('departments.php') ?>" method="POST" class="d-inline" onsubmit="return confirm('Delete department <?= htmlspecialchars($d['name'], ENT_QUOTES) ?>? Its module assignments will also be removed.');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_department">
                                            <input type="hidden" name="department_id" value="<?= (int)$d['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Department">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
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
                    <input type="text" class="form-control" name="name" placeholder="e.g. Biotechnology & Genetics" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Code <span class="text-danger">*</span></label>
                    <input type="text" class="form-control font-monospace text-uppercase" name="code" placeholder="e.g. DEPT_BIO" required>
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
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit Department</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="name" id="edit-dept-name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Code <span class="text-danger">*</span></label>
                    <input type="text" class="form-control font-monospace text-uppercase" name="code" id="edit-dept-code" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" id="edit-dept-desc" rows="2"></textarea>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="edit-dept-active">
                    <label class="form-check-label fw-semibold" for="edit-dept-active">Active</label>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Save Department</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.btn-edit-dept').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('edit-dept-id').value = this.dataset.id;
            document.getElementById('edit-dept-name').value = this.dataset.name;
            document.getElementById('edit-dept-code').value = this.dataset.code;
            document.getElementById('edit-dept-desc').value = this.dataset.description || '';
            document.getElementById('edit-dept-active').checked = (this.dataset.active === '1');
            new bootstrap.Modal(document.getElementById('editDepartmentModal')).show();
        });
    });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
