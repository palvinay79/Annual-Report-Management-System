<?php
/**
 * Modules & Sub-Modules Management (Admin Only)
 * Create top-level modules or sub-modules under a parent module,
 * edit hierarchy, open Form Builder, assign departments, and view submissions.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin_or_director();
$db = getDb();
$user = get_current_user_data();
$isAdmin = is_admin();
$isDirector = is_director();
$csrfToken = get_csrf_token();

/**
 * Generates a unique internal module code from a module name if the admin leaves code blank.
 */
function generate_unique_module_code(PDO $db, string $name): string {
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', trim($name)));
    $slug = trim($slug, '_');
    if ($slug === '') {
        $slug = 'MODULE';
    }
    $base = 'MOD_' . substr($slug, 0, 36);
    $code = $base;
    $i = 2;
    $chk = $db->prepare("SELECT id FROM modules WHERE code = :code LIMIT 1");
    while (true) {
        $chk->execute([':code' => $code]);
        if (!$chk->fetch()) {
            return $code;
        }
        $code = substr($base, 0, 44) . '_' . $i;
        $i++;
    }
}

// Handle POST Actions (CSRF-Protected, Admin Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!$isAdmin) {
        redirect('modules.php?error=' . urlencode('Director account has view-only access and cannot modify modules.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('modules.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action = trim($_POST['action']);

    // 1. Delete Module (detaches any child sub-modules safely so they are not lost)
    if ($action === 'delete_module') {
        $delId = (int)($_POST['module_id'] ?? 0);
        if ($delId > 0) {
            $db->beginTransaction();
            try {
                $db->prepare("UPDATE modules SET parent_id = NULL WHERE parent_id = :pid")->execute([':pid' => $delId]);
                $db->prepare("DELETE FROM modules WHERE id = :id")->execute([':id' => $delId]);
                $db->commit();
                redirect('modules.php?msg=' . urlencode('Module removed successfully. Any sub-modules were kept as top-level modules.'));
            } catch (Throwable $e) {
                $db->rollBack();
                $error = 'Error deleting module: ' . $e->getMessage();
            }
        }
    }

    // 2. Create Module or Sub-Module
    if ($action === 'add_module') {
        $name        = trim($_POST['name'] ?? '');
        $rawCode     = strtoupper(trim($_POST['code'] ?? ''));
        $description = trim($_POST['description'] ?? '');
        $icon        = trim($_POST['icon'] ?? 'bi-box-seam') ?: 'bi-box-seam';
        $parentId    = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
        $afterCreate = trim($_POST['after_create'] ?? 'builder');

        if ($name === '') {
            redirect('modules.php?error=' . urlencode('Module name is required.'));
        }

        if ($parentId !== null) {
            $chkP = $db->prepare("SELECT id FROM modules WHERE id = :id AND parent_id IS NULL LIMIT 1");
            $chkP->execute([':id' => $parentId]);
            if (!$chkP->fetch()) {
                $parentId = null;
            }
        }

        $code = ($rawCode !== '') ? preg_replace('/[^A-Z0-9_]+/', '_', $rawCode) : generate_unique_module_code($db, $name);

        try {
            if ($parentId !== null) {
                $stmtMaxOrd = $db->prepare("SELECT COALESCE(MAX(display_order), 0) FROM modules WHERE parent_id = :pid");
                $stmtMaxOrd->execute([':pid' => $parentId]);
                $nextOrder = ((int)$stmtMaxOrd->fetchColumn()) + 1;
            } else {
                $nextOrder = ((int)$db->query("SELECT COALESCE(MAX(display_order), 0) FROM modules WHERE parent_id IS NULL")->fetchColumn()) + 1;
            }

            $stmt = $db->prepare("
                INSERT INTO modules (parent_id, display_order, code, name, description, icon, is_active)
                VALUES (:parent_id, :display_order, :code, :name, :desc, :icon, 1)
            ");
            $stmt->execute([
                ':parent_id'     => $parentId,
                ':display_order' => $nextOrder,
                ':code'          => $code,
                ':name'          => $name,
                ':desc'          => $description,
                ':icon'          => $icon,
            ]);
            $newModId = (int)$db->lastInsertId();
            get_or_create_module_form($db, $newModId, (int)$user['id']);

            if ($afterCreate === 'assign') {
                redirect("assignments.php?mode=module&module_id={$newModId}&msg=" . urlencode('Sub-module created! Now select the departments assigned to it.'));
            } elseif ($afterCreate === 'stay') {
                redirect('modules.php?msg=' . urlencode(($parentId ? 'Sub-module' : 'Module') . ' "' . $name . '" created successfully.'));
            }
            redirect("module-builder.php?module_id={$newModId}&msg=" . urlencode(($parentId ? 'Sub-module' : 'Module') . ' created! Now configure its dynamic form fields.'));
        } catch (Throwable $e) {
            $error = 'Error adding module: ' . $e->getMessage();
        }
    }

    // 3. Edit / Move Module (including assigning or removing parent module)
    if ($action === 'edit_module') {
        $editId      = (int)($_POST['module_id'] ?? 0);
        $name        = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $icon        = trim($_POST['icon'] ?? 'bi-box-seam') ?: 'bi-box-seam';
        $parentId    = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;

        if ($editId <= 0 || $name === '') {
            redirect('modules.php?error=' . urlencode('Valid module and name are required.'));
        }

        // Prevent setting self or a child module as parent
        if ($parentId === $editId) {
            $parentId = null;
        }
        if ($parentId !== null) {
            $hasChildren = (int)$db->query("SELECT COUNT(*) FROM modules WHERE parent_id = " . $editId)->fetchColumn();
            if ($hasChildren > 0) {
                redirect('modules.php?error=' . urlencode('Cannot move a module that already contains sub-modules under another parent.'));
            }
            $chkP = $db->prepare("SELECT id FROM modules WHERE id = :id AND parent_id IS NULL LIMIT 1");
            $chkP->execute([':id' => $parentId]);
            if (!$chkP->fetch()) {
                $parentId = null;
            }
        }

        try {
            $stmt = $db->prepare("
                UPDATE modules
                SET parent_id = :parent_id, name = :name, description = :desc, icon = :icon
                WHERE id = :id
            ");
            $stmt->execute([
                ':parent_id' => $parentId,
                ':name'      => $name,
                ':desc'      => $description,
                ':icon'      => $icon,
                ':id'        => $editId,
            ]);
            redirect('modules.php?msg=' . urlencode('Module updated successfully.'));
        } catch (Throwable $e) {
            $error = 'Error updating module: ' . $e->getMessage();
        }
    }
}

// Fetch all modules with form status, fields count, assigned departments & users count, and submissions count
$allModules = $db->query("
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
    ORDER BY COALESCE(m.display_order, 0) ASC, m.name ASC, m.id ASC
")->fetchAll();
$exportYears = get_all_annual_years(false);
$currentExportYear = get_current_annual_year();

// Organize into parent modules and their sub-modules
$topLevelModules = [];
$childrenByParent = [];
foreach ($allModules as $m) {
    $pid = !empty($m['parent_id']) ? (int)$m['parent_id'] : 0;
    if ($pid > 0) {
        $childrenByParent[$pid][] = $m;
    } else {
        $topLevelModules[] = $m;
    }
}
$hasAnySubModules = !empty($childrenByParent);

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Modules &amp; Sub-Modules</h2>
            <p class="text-muted mb-0">
                <?= $isAdmin ? 'Drag modules or sub-modules using the grip handle to set their serial order for the portal and exported Annual Report.' : 'View module structure, assigned departments, submissions, and export Annual or Module-wise DOCX reports.' ?>
            </p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($isAdmin): ?>
                <span id="module-reorder-status" class="badge bg-light text-muted border fw-normal py-2 px-2">
                    <i class="bi bi-grip-vertical me-1"></i>Drag to Reorder
                </span>
            <?php else: ?>
                <span class="badge bg-dark-subtle text-dark border fw-semibold py-2 px-2">
                    <i class="bi bi-eye-fill me-1"></i>View-Only Mode
                </span>
            <?php endif; ?>
            <?php if ($hasAnySubModules): ?>
                <div class="btn-group shadow-sm" role="group" aria-label="Sub-modules visibility">
                    <button type="button" class="btn btn-outline-secondary" id="btnExpandAllSubmods" title="Open all sub-modules">
                        <i class="bi bi-arrows-expand me-1"></i>Expand All
                    </button>
                    <button type="button" class="btn btn-outline-secondary" id="btnCollapseAllSubmods" title="Close all sub-modules">
                        <i class="bi bi-arrows-collapse me-1"></i>Collapse All
                    </button>
                </div>
            <?php endif; ?>
            <button type="button" class="btn btn-success shadow-sm" data-bs-toggle="modal" data-bs-target="#exportReportModal" data-export-module-id="0" data-export-module-name="Full Annual Report">
                <i class="bi bi-file-earmark-word-fill me-1"></i> Export Annual Report
            </button>
            <a href="<?= base_url('assignments.php?mode=module') ?>" class="btn btn-outline-primary shadow-sm">
                <i class="bi bi-diagram-3-fill me-1"></i> <?= $isAdmin ? 'Assign to Departments' : 'View Assignments' ?>
            </a>
            <a href="<?= base_url('module-submissions.php') ?>" class="btn btn-outline-secondary shadow-sm">
                <i class="bi bi-inbox-fill me-1"></i> All Submissions
            </a>
            <?php if ($isAdmin): ?>
                <button type="button" class="btn btn-primary shadow-sm" data-bs-toggle="modal" data-bs-target="#addModuleModal" id="btnOpenAddModule">
                    <i class="bi bi-plus-circle-fill me-1"></i> Create Module / Sub-Module
                </button>
            <?php endif; ?>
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

    <div class="d-flex flex-column gap-4" id="sortable-parent-modules">
        <?php $parentSerial = 1; ?>
        <?php foreach ($topLevelModules as $mod): ?>
            <?php
                $formStatus = $mod['form_status'] ?? 'draft';
                $hasForm = !empty($mod['form_id']);
                $subMods = $childrenByParent[(int)$mod['id']] ?? [];
                $subCount = count($subMods);
                $totalSubSubmissions = array_sum(array_map(static fn($sm) => (int)$sm['submission_count'], $subMods));
                $thisParentSerial = $parentSerial++;
            ?>
            <div class="card border-0 shadow-sm rounded-3 overflow-hidden parent-module-card" data-module-id="<?= (int)$mod['id'] ?>">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($isAdmin): ?>
                            <span class="module-drag-handle text-muted px-1" title="Drag to reorder module" aria-label="Drag to reorder module">
                                <i class="bi bi-grip-vertical fs-5"></i>
                            </span>
                        <?php endif; ?>
                        <span class="badge bg-dark text-white rounded-pill parent-serial-badge" style="min-width: 28px;"><?= $thisParentSerial ?></span>
                        <span class="rounded bg-primary bg-opacity-10 text-primary p-2 fs-5 lh-1 ms-1">
                            <i class="bi <?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam') ?>"></i>
                        </span>
                        <div class="ms-1">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <h5 class="fw-bold text-dark mb-0"><?= htmlspecialchars($mod['name']) ?></h5>
                                <?php if ($subCount > 0): ?>
                                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                        <i class="bi bi-layers me-1"></i><?= $subCount ?> Sub-Module<?= $subCount === 1 ? '' : 's' ?>
                                    </span>
                                <?php endif; ?>
                                <?php if ($hasForm && $formStatus === 'published'): ?>
                                    <span class="badge bg-success-subtle text-success border border-success border-opacity-25">
                                        <i class="bi bi-broadcast me-1"></i>Form Published
                                    </span>
                                <?php elseif ($hasForm && $subCount === 0): ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25">
                                        <i class="bi bi-pencil-square me-1"></i>Form Draft
                                    </span>
                                <?php endif; ?>
                            </div>
                            <p class="text-muted small mb-0 mt-1"><?= htmlspecialchars($mod['description'] ?: 'No description provided.') ?></p>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <?php if ($subCount > 0): ?>
                            <button type="button"
                                    class="btn btn-sm btn-light border text-secondary fw-semibold btn-toggle-submods"
                                    data-bs-toggle="collapse"
                                    data-bs-target="#subModsCollapse<?= (int)$mod['id'] ?>"
                                    aria-expanded="true"
                                    aria-controls="subModsCollapse<?= (int)$mod['id'] ?>">
                                <i class="bi bi-chevron-down submods-chevron me-1"></i>
                                <span class="submods-toggle-label">Hide Sub-Modules</span>
                            </button>
                        <?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline-primary btn-icon-sm btn-add-submodule"
                                    data-parent-id="<?= (int)$mod['id'] ?>"
                                    data-parent-name="<?= htmlspecialchars($mod['name'], ENT_QUOTES) ?>"
                                    data-bs-toggle="tooltip"
                                    data-bs-placement="top"
                                    title="Add Sub-Module"
                                    aria-label="Add Sub-Module">
                                <i class="bi bi-plus-lg"></i>
                            </button>
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary btn-icon-sm btn-edit-module"
                                    data-id="<?= (int)$mod['id'] ?>"
                                    data-parent-id="0"
                                    data-has-children="<?= $subCount > 0 ? '1' : '0' ?>"
                                    data-name="<?= htmlspecialchars($mod['name'], ENT_QUOTES) ?>"
                                    data-description="<?= htmlspecialchars($mod['description'] ?? '', ENT_QUOTES) ?>"
                                    data-icon="<?= htmlspecialchars($mod['icon'] ?: 'bi-box-seam', ENT_QUOTES) ?>"
                                    data-bs-toggle="tooltip"
                                    data-bs-placement="top"
                                    title="Edit Module"
                                    aria-label="Edit Module">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <button type="button"
                                    class="btn btn-sm btn-outline-danger btn-icon-sm btn-delete-module"
                                    data-id="<?= (int)$mod['id'] ?>"
                                    data-name="<?= htmlspecialchars($mod['name'], ENT_QUOTES) ?>"
                                    data-sub-count="<?= $subCount ?>"
                                    data-bs-toggle="tooltip"
                                    data-bs-placement="top"
                                    title="Delete Module"
                                    aria-label="Delete Module">
                                <i class="bi bi-trash"></i>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card-body py-3 px-4 bg-light bg-opacity-50">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex flex-wrap align-items-center gap-3 small">
                            <span><strong class="text-primary"><?= (int)$mod['fields_count'] ?></strong> <span class="text-muted">Fields</span></span>
                            <span>
                                <a href="<?= base_url('assignments.php?mode=module&module_id=' . $mod['id']) ?>" class="text-decoration-none">
                                    <strong class="text-dark"><?= (int)$mod['dept_count'] ?></strong> <span class="text-muted">Dept<?= (int)$mod['dept_count'] === 1 ? '' : 's' ?> Assigned</span>
                                </a>
                            </span>
                            <span><strong class="text-dark"><?= (int)$mod['user_count'] ?></strong> <span class="text-muted">Users</span></span>
                            <span>
                                <a href="<?= base_url('module-submissions.php?module_id=' . $mod['id']) ?>" class="text-decoration-none">
                                    <strong class="text-success"><?= (int)$mod['submission_count'] + $totalSubSubmissions ?></strong>
                                    <span class="text-muted">Submission<?= ((int)$mod['submission_count'] + $totalSubSubmissions) === 1 ? '' : 's' ?><?= $subCount > 0 ? ' (incl. sub-modules)' : '' ?></span>
                                </a>
                            </span>
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <?php if ($isAdmin): ?>
                                <a href="<?= base_url('module-builder.php?module_id=' . $mod['id']) ?>" class="btn btn-primary btn-sm fw-semibold">
                                    <i class="bi bi-sliders me-1"></i>Manage Form
                                </a>
                            <?php endif; ?>
                            <a href="<?= base_url('assignments.php?mode=module&module_id=' . $mod['id']) ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                                <i class="bi bi-buildings me-1"></i><?= $isAdmin ? 'Assign Depts' : 'View Depts' ?>
                            </a>
                            <a href="<?= base_url('module-submissions.php?module_id=' . $mod['id']) ?>" class="btn btn-outline-dark btn-sm fw-semibold">
                                <i class="bi bi-inbox-fill me-1"></i>View Submissions
                            </a>
                            <button type="button"
                                    class="btn btn-outline-success btn-sm btn-icon-sm btn-open-export-modal"
                                    data-bs-toggle="modal"
                                    data-bs-target="#exportReportModal"
                                    data-export-module-id="<?= (int)$mod['id'] ?>"
                                    data-export-module-name="<?= htmlspecialchars($mod['name'], ENT_QUOTES) ?>"
                                    title="Export Clean Module Report (DOCX)"
                                    aria-label="Export Clean Module Report (DOCX)">
                                <i class="bi bi-file-earmark-word-fill"></i>
                            </button>
                            <?php if ($isAdmin): ?>
                                <a href="<?= base_url('module-view.php?module_id=' . $mod['id'] . '&preview=1') ?>" target="_blank" class="btn btn-outline-secondary btn-sm btn-icon-sm" data-bs-toggle="tooltip" data-bs-placement="top" title="Preview Form" aria-label="Preview Form">
                                    <i class="bi bi-eye"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if (!empty($subMods)): ?>
                    <div class="collapse show border-top submods-collapse" id="subModsCollapse<?= (int)$mod['id'] ?>">
                        <div class="table-responsive">
                        <table class="table table-arms align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-4">Sub-Module</th>
                                    <th>Form</th>
                                    <th>Fields</th>
                                    <th>Assigned Depts</th>
                                    <th>Submissions</th>
                                    <th class="text-end pe-4">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="sortable-submodules" data-parent-id="<?= (int)$mod['id'] ?>">
                                <?php $subSerial = 1; ?>
                                <?php foreach ($subMods as $sm): ?>
                                    <?php
                                        $smStatus = $sm['form_status'] ?? 'draft';
                                        $smHasForm = !empty($sm['form_id']);
                                        $thisSubSerial = $subSerial++;
                                    ?>
                                    <tr class="submodule-row" data-module-id="<?= (int)$sm['id'] ?>">
                                        <td class="ps-3">
                                            <div class="d-flex align-items-center gap-2">
                                                <?php if ($isAdmin): ?>
                                                    <span class="submodule-drag-handle text-muted px-1" title="Drag to reorder sub-module" aria-label="Drag to reorder sub-module">
                                                        <i class="bi bi-grip-vertical"></i>
                                                    </span>
                                                <?php endif; ?>
                                                <span class="badge bg-light text-secondary border sub-serial-badge fs-9" style="min-width: 34px;"><?= $thisParentSerial ?>.<?= $thisSubSerial ?></span>
                                                <span class="rounded bg-primary bg-opacity-10 text-primary p-1 px-2">
                                                    <i class="bi <?= htmlspecialchars($sm['icon'] ?: 'bi-file-earmark-text') ?>"></i>
                                                </span>
                                                <div>
                                                    <div class="fw-semibold text-dark"><?= htmlspecialchars($sm['name']) ?></div>
                                                    <?php if (!empty($sm['description'])): ?>
                                                        <div class="text-muted fs-9 text-truncate" style="max-width: 320px;"><?= htmlspecialchars($sm['description']) ?></div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($smHasForm && $smStatus === 'published'): ?>
                                                <span class="badge bg-success-subtle text-success border border-success border-opacity-25 fs-9">Published</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25 fs-9">Draft</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-primary border fs-9"><?= (int)$sm['fields_count'] ?> Fields</span>
                                        </td>
                                        <td>
                                            <a href="<?= base_url('assignments.php?mode=module&module_id=' . $sm['id']) ?>" class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 text-decoration-none fs-9">
                                                <i class="bi bi-buildings me-1"></i><?= (int)$sm['dept_count'] ?> Dept<?= (int)$sm['dept_count'] === 1 ? '' : 's' ?> (<?= (int)$sm['user_count'] ?> users)
                                            </a>
                                        </td>
                                        <td>
                                            <a href="<?= base_url('module-submissions.php?module_id=' . $sm['id']) ?>" class="badge bg-success-subtle text-success border border-success border-opacity-25 text-decoration-none fs-9">
                                                <?= (int)$sm['submission_count'] ?>
                                            </a>
                                        </td>
                                        <td class="text-end pe-4">
                                            <div class="d-inline-flex gap-1">
                                                <?php if ($isAdmin): ?>
                                                    <a href="<?= base_url('module-builder.php?module_id=' . $sm['id']) ?>" class="btn btn-sm btn-outline-primary" title="Manage Form">
                                                        <i class="bi bi-sliders me-1"></i>Form
                                                    </a>
                                                <?php endif; ?>
                                                <a href="<?= base_url('assignments.php?mode=module&module_id=' . $sm['id']) ?>" class="btn btn-sm btn-outline-dark" title="<?= $isAdmin ? 'Assign Departments' : 'View Departments' ?>">
                                                    <i class="bi bi-buildings me-1"></i>Depts
                                                </a>
                                                <a href="<?= base_url('module-submissions.php?module_id=' . $sm['id']) ?>" class="btn btn-sm btn-outline-success btn-icon-sm" data-bs-toggle="tooltip" data-bs-placement="top" title="View Submissions" aria-label="View Submissions">
                                                    <i class="bi bi-inbox-fill"></i>
                                                </a>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-success btn-icon-sm btn-open-export-modal"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#exportReportModal"
                                                        data-export-module-id="<?= (int)$sm['id'] ?>"
                                                        data-export-module-name="<?= htmlspecialchars($sm['name'], ENT_QUOTES) ?>"
                                                        title="Export Clean Sub-Module Report (DOCX)"
                                                        aria-label="Export Clean Sub-Module Report (DOCX)">
                                                    <i class="bi bi-file-earmark-word-fill"></i>
                                                </button>
                                                <?php if ($isAdmin): ?>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline-secondary btn-icon-sm btn-edit-module"
                                                            data-id="<?= (int)$sm['id'] ?>"
                                                            data-parent-id="<?= (int)$mod['id'] ?>"
                                                            data-has-children="0"
                                                            data-name="<?= htmlspecialchars($sm['name'], ENT_QUOTES) ?>"
                                                            data-description="<?= htmlspecialchars($sm['description'] ?? '', ENT_QUOTES) ?>"
                                                            data-icon="<?= htmlspecialchars($sm['icon'] ?: 'bi-file-earmark-text', ENT_QUOTES) ?>"
                                                            data-bs-toggle="tooltip"
                                                            data-bs-placement="top"
                                                            title="Edit Sub-Module"
                                                            aria-label="Edit Sub-Module">
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline-danger btn-icon-sm btn-delete-module"
                                                            data-id="<?= (int)$sm['id'] ?>"
                                                            data-name="<?= htmlspecialchars($sm['name'], ENT_QUOTES) ?>"
                                                            data-sub-count="0"
                                                            data-bs-toggle="tooltip"
                                                            data-bs-placement="top"
                                                            title="Delete Sub-Module"
                                                            aria-label="Delete Sub-Module">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                <?php endif; ?>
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
        <?php endforeach; ?>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Modal Add Module / Sub-Module -->
<div class="modal fade" id="addModuleModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('modules.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="add_module">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="addModuleModalTitle"><i class="bi bi-boxes me-2"></i>Create New Module / Sub-Module</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Parent Module</label>
                    <select class="form-select" name="parent_id" id="add-parent-id">
                        <option value="">None (Top-Level Module)</option>
                        <?php foreach ($topLevelModules as $tm): ?>
                            <option value="<?= (int)$tm['id'] ?>"><?= htmlspecialchars($tm['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Choose a parent (e.g., Research Achievements &amp; Papers) to create a sub-module inside it.</small>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Module / Sub-Module Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="name" placeholder="e.g. Research Publications" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" rows="2" placeholder="Brief summary of what this module or sub-module covers"></textarea>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Icon Class</label>
                        <input type="text" class="form-control font-monospace" name="icon" id="add-icon-input" value="bi-box-seam">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">After Creating</label>
                        <select class="form-select" name="after_create">
                            <option value="stay">Stay Here (Add More)</option>
                            <option value="assign">Assign Departments</option>
                            <option value="builder">Open Form Builder</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Create</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Edit Module / Sub-Module -->
<div class="modal fade" id="editModuleModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('modules.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_module">
            <input type="hidden" name="module_id" id="edit-module-id">
            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit Module / Sub-Module</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3" id="edit-parent-wrap">
                    <label class="form-label fw-semibold">Parent Module</label>
                    <select class="form-select" name="parent_id" id="edit-parent-id">
                        <option value="">None (Top-Level Module)</option>
                        <?php foreach ($topLevelModules as $tm): ?>
                            <option value="<?= (int)$tm['id'] ?>"><?= htmlspecialchars($tm['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Move an existing module under a parent to turn it into a sub-module.</small>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="name" id="edit-name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea class="form-control" name="description" id="edit-description" rows="3"></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Icon Class</label>
                    <input type="text" class="form-control font-monospace" name="icon" id="edit-icon">
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-save me-1"></i>Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Delete Module Confirmation -->
<div class="modal fade" id="deleteModuleModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('modules.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="delete_module">
            <input type="hidden" name="module_id" id="delete-module-id">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Delete Module</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-2">Are you sure you want to delete <strong id="delete-module-name"></strong>?</p>
                <p class="text-muted small mb-0" id="delete-module-note">All associated form fields, submissions, and department assignments for this item will be permanently removed.</p>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger fw-semibold"><i class="bi bi-trash me-1"></i>Delete</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const addModalEl = document.getElementById('addModuleModal');
    const editModalEl = document.getElementById('editModuleModal');
    const deleteModalEl = document.getElementById('deleteModuleModal');

    document.getElementById('btnOpenAddModule')?.addEventListener('click', function () {
        document.getElementById('add-parent-id').value = '';
        document.getElementById('add-icon-input').value = 'bi-box-seam';
        document.getElementById('addModuleModalTitle').innerHTML = '<i class="bi bi-boxes me-2"></i>Create New Module / Sub-Module';
    });

    document.querySelectorAll('.btn-add-submodule').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('add-parent-id').value = btn.dataset.parentId;
            document.getElementById('add-icon-input').value = 'bi-file-earmark-text';
            document.getElementById('addModuleModalTitle').innerHTML =
                '<i class="bi bi-layers me-2"></i>Add Sub-Module under ' + btn.dataset.parentName;
            bootstrap.Modal.getOrCreateInstance(addModalEl).show();
        });
    });

    document.querySelectorAll('.btn-edit-module').forEach(btn => {
        btn.addEventListener('click', function () {
            const id = btn.dataset.id;
            const hasChildren = btn.dataset.hasChildren === '1';
            document.getElementById('edit-module-id').value = id;
            document.getElementById('edit-name').value = btn.dataset.name;
            document.getElementById('edit-description').value = btn.dataset.description;
            document.getElementById('edit-icon').value = btn.dataset.icon;

            const parentSel = document.getElementById('edit-parent-id');
            const parentWrap = document.getElementById('edit-parent-wrap');
            Array.from(parentSel.options).forEach(opt => {
                opt.hidden = (opt.value !== '' && opt.value === id);
            });
            parentSel.value = (btn.dataset.parentId && btn.dataset.parentId !== '0') ? btn.dataset.parentId : '';
            parentWrap.style.display = hasChildren ? 'none' : '';

            bootstrap.Modal.getOrCreateInstance(editModalEl).show();
        });
    });

    document.querySelectorAll('.btn-delete-module').forEach(btn => {
        btn.addEventListener('click', function () {
            const subCount = parseInt(btn.dataset.subCount || '0', 10);
            document.getElementById('delete-module-id').value = btn.dataset.id;
            document.getElementById('delete-module-name').textContent = btn.dataset.name;
            document.getElementById('delete-module-note').textContent = subCount > 0
                ? 'Its ' + subCount + ' sub-module(s) will be kept as top-level modules, while this parent module\'s own form and assignments will be removed.'
                : 'All associated form fields, submissions, and department assignments for this item will be permanently removed.';
            bootstrap.Modal.getOrCreateInstance(deleteModalEl).show();
        });
    });

    // Sub-modules collapse open/close label sync & Expand/Collapse All controls
    document.querySelectorAll('.submods-collapse').forEach(panel => {
        const updateLabel = (expanded) => {
            const btn = document.querySelector(`[data-bs-target="#${panel.id}"]`);
            if (!btn) return;
            const label = btn.querySelector('.submods-toggle-label');
            if (label) {
                label.textContent = expanded ? 'Hide Sub-Modules' : 'Show Sub-Modules';
            }
        };
        panel.addEventListener('shown.bs.collapse', () => updateLabel(true));
        panel.addEventListener('hidden.bs.collapse', () => updateLabel(false));
    });

    document.getElementById('btnExpandAllSubmods')?.addEventListener('click', function () {
        document.querySelectorAll('.submods-collapse').forEach(panel => {
            bootstrap.Collapse.getOrCreateInstance(panel, { toggle: false }).show();
        });
    });

    document.getElementById('btnCollapseAllSubmods')?.addEventListener('click', function () {
        document.querySelectorAll('.submods-collapse').forEach(panel => {
            bootstrap.Collapse.getOrCreateInstance(panel, { toggle: false }).hide();
        });
    });

    // Initialize Bootstrap tooltips on icon-only action buttons and hide on click
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
        const tip = bootstrap.Tooltip.getOrCreateInstance(el, { trigger: 'hover focus' });
        el.addEventListener('click', () => tip.hide());
    });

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
                descEl.innerHTML = 'Download a clean report for <strong></strong> (includes any sub-modules in your drag-and-drop serial order, without internal workflow metadata).';
                descEl.querySelector('strong').textContent = modName;
            } else {
                modeInp.value = 'annual_report';
                modInp.value = '0';
                titleEl.textContent = 'Export Full Annual Report';
                descEl.textContent = 'Download a clean Annual Report containing all modules and sub-modules in your exact drag-and-drop serial order, without unnecessary workflow metadata.';
            }
        });
    }

    <?php if ($isAdmin): ?>
    // Drag & Drop Serial Reordering (SortableJS)
    const csrfToken = <?= json_encode($csrfToken) ?>;
    const apiModulesUrl = <?= json_encode(base_url('api/modules.php')) ?>;
    const statusBadge = document.getElementById('module-reorder-status');

    function setOrderStatus(state, text) {
        if (!statusBadge) return;
        if (state === 'saving') {
            statusBadge.className = 'badge bg-primary-subtle text-primary border border-primary border-opacity-25 fw-semibold py-2 px-2';
            statusBadge.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + text;
        } else if (state === 'saved') {
            statusBadge.className = 'badge bg-success-subtle text-success border border-success border-opacity-25 fw-semibold py-2 px-2';
            statusBadge.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i>' + text;
        } else if (state === 'error') {
            statusBadge.className = 'badge bg-danger-subtle text-danger border border-danger border-opacity-25 fw-semibold py-2 px-2';
            statusBadge.innerHTML = '<i class="bi bi-exclamation-triangle-fill me-1"></i>' + text;
        }
    }

    function refreshSerialBadges() {
        const parentCards = Array.from(document.querySelectorAll('#sortable-parent-modules > .parent-module-card'));
        parentCards.forEach((card, pIdx) => {
            const pNum = pIdx + 1;
            const pBadge = card.querySelector('.parent-serial-badge');
            if (pBadge) pBadge.textContent = String(pNum);
            const subRows = Array.from(card.querySelectorAll('tbody.sortable-submodules > tr.submodule-row'));
            subRows.forEach((row, sIdx) => {
                const sBadge = row.querySelector('.sub-serial-badge');
                if (sBadge) sBadge.textContent = pNum + '.' + (sIdx + 1);
            });
        });
    }

    async function persistOrder(payload) {
        setOrderStatus('saving', 'Saving order...');
        try {
            const res = await fetch(apiModulesUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ ...payload, csrf_token: csrfToken })
            });
            const data = await res.json();
            if (res.ok && data.status === 'success') {
                setOrderStatus('saved', 'Serial Order Saved');
            } else {
                setOrderStatus('error', data.message || 'Could not save order');
            }
        } catch (err) {
            setOrderStatus('error', 'Failed to save order');
        }
    }

    const parentContainer = document.getElementById('sortable-parent-modules');
    if (parentContainer && typeof Sortable !== 'undefined') {
        new Sortable(parentContainer, {
            animation: 180,
            handle: '.module-drag-handle',
            ghostClass: 'module-drag-ghost',
            onEnd: function () {
                refreshSerialBadges();
                const ids = Array.from(parentContainer.querySelectorAll(':scope > .parent-module-card'))
                    .map(el => parseInt(el.dataset.moduleId || '0', 10))
                    .filter(id => id > 0);
                if (ids.length) {
                    persistOrder({ action: 'reorder_modules', module_ids: ids });
                }
            }
        });
    }

    document.querySelectorAll('tbody.sortable-submodules').forEach(tbody => {
        if (typeof Sortable === 'undefined') return;
        new Sortable(tbody, {
            animation: 160,
            handle: '.submodule-drag-handle',
            ghostClass: 'module-drag-ghost',
            onEnd: function () {
                refreshSerialBadges();
                const parentId = parseInt(tbody.dataset.parentId || '0', 10);
                const ids = Array.from(tbody.querySelectorAll(':scope > tr.submodule-row'))
                    .map(el => parseInt(el.dataset.moduleId || '0', 10))
                    .filter(id => id > 0);
                if (parentId > 0 && ids.length) {
                    persistOrder({ action: 'reorder_submodules', parent_id: parentId, module_ids: ids });
                }
            }
        });
    });
    <?php endif; ?>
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
                    Download a clean Annual Report containing all modules and sub-modules in your exact drag-and-drop serial order, without unnecessary workflow metadata.
                </p>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Reporting Year</label>
                    <select class="form-select" name="year_id">
                        <?php if (!empty($exportYears)): ?>
                            <?php foreach ($exportYears as $ey): ?>
                                <option value="<?= (int)$ey['id'] ?>" <?= ($currentExportYear && (int)$currentExportYear['id'] === (int)$ey['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ey['year_label']) ?><?= ((int)$ey['is_current'] === 1) ? ' (Current)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <option value="0">All Reporting Years</option>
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

<?php if ($isAdmin): ?>
<!-- SortableJS for Drag & Drop Module Serial Reordering -->
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
