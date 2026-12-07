<?php
/**
 * Modules Management (JDR Admin Only)
 * Manage system modules, open Manage Form (Form Builder), and View Submissions.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin();
$db = getDb();
$user = get_current_user_data();

// Handle Module Deletion
if (isset($_GET['action']) && $_GET['action'] === 'delete' && !empty($_GET['id'])) {
    $delId = (int)$_GET['id'];
    $stmt = $db->prepare("DELETE FROM modules WHERE id = :id");
    $stmt->execute([':id' => $delId]);
    redirect('modules.php?msg=Module+removed+successfully');
}

// Handle Module Creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_module') {
    $code = strtoupper(trim($_POST['code'] ?? ''));
    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $icon = trim($_POST['icon'] ?? 'bi-box-seam');

    if (empty($code) || empty($name)) {
        redirect('modules.php?error=Module+code+and+name+are+required');
    }

    try {
        $stmt = $db->prepare("
            INSERT INTO modules (code, name, description, icon, is_active)
            VALUES (:code, :name, :desc, :icon, 1)
        ");
        $stmt->execute([
            ':code' => $code,
            ':name' => $name,
            ':desc' => $description,
            ':icon' => $icon
        ]);
        $newModId = (int)$db->lastInsertId();
        get_or_create_module_form($db, $newModId, (int)$user['id']);
        redirect("module-builder.php?module_id={$newModId}&msg=" . urlencode('Module created! Now configure its dynamic form fields.'));
    } catch (Exception $e) {
        $error = "Error adding module: " . $e->getMessage();
    }
}

// Fetch all modules with form status, active fields count, assigned departments & users count, and submissions count
$modules = $db->query("
    SELECT m.*,
           f.id AS form_id,
           f.status AS form_status,
           (SELECT COUNT(*) FROM form_fields ff WHERE ff.form_id = f.id) AS fields_count,
           (SELECT COUNT(*) FROM department_module_assignments dma WHERE dma.module_id = m.id) AS dept_count,
           (SELECT COUNT(DISTINCT u.id)
            FROM users u
            JOIN departments d ON d.id = u.department_id AND d.is_active = 1
            JOIN department_module_assignments dma ON dma.department_id = d.id AND dma.module_id = m.id
           ) AS user_count,
           (SELECT COUNT(*) FROM form_submissions fs WHERE fs.module_id = m.id) AS submission_count
    FROM modules m
    LEFT JOIN forms f ON f.module_id = m.id
    ORDER BY m.name ASC
")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Modules & Form Builders</h2>
            <p class="text-muted mb-0">JDR Admin Control: Create modules, manage dynamic forms, and inspect user submissions.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= base_url('module-submissions.php') ?>" class="btn btn-outline-secondary shadow-sm">
                <i class="bi bi-inbox-fill me-1"></i> All Submissions
            </a>
            <button type="button" class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#addModuleModal">
                <i class="bi bi-plus-circle-fill me-1"></i> Create New Module
            </button>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error']) || isset($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error'] ?? $error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <?php foreach ($modules as $mod): ?>
            <?php
                $formStatus = $mod['form_status'] ?? 'draft';
                $hasForm = !empty($mod['form_id']);
            ?>
            <div class="col-md-6 col-xl-4">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center">
                            <span class="rounded bg-primary bg-opacity-10 text-primary p-2 me-2 fs-5">
                                <i class="bi <?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam') ?>"></i>
                            </span>
                            <span class="badge bg-light text-dark border font-monospace"><?= htmlspecialchars($mod['code']) ?></span>
                        </div>
                        <?php if ($hasForm && $formStatus === 'published'): ?>
                            <span class="badge bg-success-subtle text-success border border-success border-opacity-25">
                                <i class="bi bi-broadcast me-1"></i>Form Published
                            </span>
                        <?php elseif ($hasForm): ?>
                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25">
                                <i class="bi bi-pencil-square me-1"></i>Form Draft
                            </span>
                        <?php else: ?>
                            <span class="badge bg-light text-secondary border">No Form</span>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-4 d-flex flex-column">
                        <h5 class="fw-bold text-dark mb-2"><?= htmlspecialchars($mod['name']) ?></h5>
                        <p class="text-secondary small mb-3 flex-grow-1"><?= htmlspecialchars($mod['description'] ?? 'No description provided.') ?></p>

                        <!-- Module Stats Row -->
                        <div class="row g-2 mb-3 text-center">
                            <div class="col-4">
                                <div class="p-2 border rounded bg-light">
                                    <div class="fw-bold text-primary fs-5"><?= (int)$mod['fields_count'] ?></div>
                                    <div class="text-muted fs-9">Fields</div>
                                </div>
                            </div>
                            <div class="col-4">
                                <a href="<?= base_url('module-users.php?module_id=' . $mod['id']) ?>" class="text-decoration-none d-block p-2 border rounded bg-light" title="View Assigned Departments & Users">
                                    <div class="fw-bold text-dark fs-5"><?= (int)$mod['user_count'] ?></div>
                                    <div class="text-muted fs-9">Users (<?= (int)$mod['dept_count'] ?> Depts)</div>
                                </a>
                            </div>
                            <div class="col-4">
                                <a href="<?= base_url('module-submissions.php?module_id=' . $mod['id']) ?>" class="text-decoration-none d-block p-2 border rounded bg-light" title="View Module Submissions">
                                    <div class="fw-bold text-success fs-5"><?= (int)$mod['submission_count'] ?></div>
                                    <div class="text-muted fs-9">Submissions</div>
                                </a>
                            </div>
                        </div>

                        <!-- Primary Action Buttons -->
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <a href="<?= base_url('module-builder.php?module_id=' . $mod['id']) ?>" class="btn btn-primary btn-sm fw-semibold flex-fill text-nowrap">
                                <i class="bi bi-sliders me-1"></i> Manage Form
                            </a>
                            <a href="<?= base_url('module-submissions.php?module_id=' . $mod['id']) ?>" class="btn btn-outline-dark btn-sm fw-semibold flex-fill text-nowrap">
                                <i class="bi bi-inbox-fill me-1"></i> View Submissions
                            </a>
                            <a href="<?= base_url('module-users.php?module_id=' . $mod['id']) ?>" class="btn btn-outline-primary btn-sm fw-semibold flex-fill text-nowrap">
                                <i class="bi bi-people-fill me-1"></i> View Users
                                <span class="badge bg-primary-subtle text-primary ms-1"><?= (int)$mod['user_count'] ?></span>
                            </a>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pt-2 border-top mt-1">
                            <a href="<?= base_url('module-view.php?module_id=' . $mod['id'] . '&preview=1') ?>" target="_blank" class="text-decoration-none small text-secondary" title="Preview Form">
                                <i class="bi bi-eye me-1"></i>Preview Form
                            </a>

                            <a href="<?= base_url('modules.php?action=delete&id=' . $mod['id']) ?>" 
                               class="text-danger small text-decoration-none" 
                               onclick="return confirm('Delete this module? All associated fields, submissions, and department assignments will also be deleted.');"
                               title="Delete Module">
                                <i class="bi bi-trash me-1"></i>Delete
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Modal Add Module -->
<div class="modal fade" id="addModuleModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('modules.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="action" value="add_module">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-boxes me-2"></i>Create New System Module</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Module Code <span class="text-danger">*</span></label>
                    <input type="text" class="form-control font-monospace text-uppercase" name="code" placeholder="e.g. MOD_INNOVATION" required>
                    <small class="text-muted">Unique identifier code</small>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Module Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="name" placeholder="e.g. Patents & Technology Transfer" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" rows="3" placeholder="Brief summary of what this module covers"></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Icon Class (Bootstrap Icons)</label>
                    <input type="text" class="form-control font-monospace" name="icon" value="bi-box-seam" placeholder="e.g. bi-journal-text, bi-mortarboard-fill, bi-buildings-fill">
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Create Module & Manage Form</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
