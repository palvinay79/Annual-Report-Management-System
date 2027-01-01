<?php
/**
 * Admin Dynamic Form Builder (JDR Admin Only)
 * Manage form settings, draft/publish status, drag-and-drop field ordering,
 * field creation, editing, visibility toggles, and live preview.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin();
$user = get_current_user_data();
$db = getDb();

$moduleId = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
if (!$moduleId) {
    redirect('modules.php?error=Invalid+module+selected');
}

// Fetch Module details (with optional parent module name)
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

// Get or initialize the Form record for this module
$form = get_or_create_module_form($db, $moduleId, (int)$user['id']);
if (!$form) {
    redirect('modules.php?error=Could+not+initialize+form+for+this+module');
}
$formId = (int)$form['id'];
$catalog = get_field_type_catalog();
$csrfToken = get_csrf_token();

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode('Security token expired. Please try again.'));
    }

    $action = trim($_POST['action'] ?? '');
    $now = date('Y-m-d H:i:s');

    // 1. Update Form Settings / Save Draft / Publish
    if ($action === 'save_form_settings') {
        $title = trim($_POST['form_title'] ?? '');
        $desc  = trim($_POST['form_description'] ?? '');
        $targetStatus = trim($_POST['form_status_action'] ?? 'draft');
        if ($title === '') {
            $title = $module['name'] . ' Form';
        }
        $newStatus = ($targetStatus === 'published') ? 'published' : 'draft';
        $pubAt = ($newStatus === 'published') ? ($form['published_at'] ?: $now) : $form['published_at'];

        $stmtUpForm = $db->prepare("
            UPDATE forms
            SET title = :title, description = :desc, status = :status, published_at = :pub_at, updated_at = :uat
            WHERE id = :fid
        ");
        $stmtUpForm->execute([
            ':title'  => $title,
            ':desc'   => $desc,
            ':status' => $newStatus,
            ':pub_at' => $pubAt,
            ':uat'    => $now,
            ':fid'    => $formId,
        ]);

        $msg = ($newStatus === 'published')
            ? 'Form published! Assigned users can now view and submit this form.'
            : 'Form saved as Draft.';
        redirect("module-builder.php?module_id={$moduleId}&msg=" . urlencode($msg));
    }

    // 2. Add New Field
    if ($action === 'add_field') {
        $fieldType  = trim($_POST['field_type'] ?? 'text');
        $fieldLabel = trim($_POST['field_label'] ?? '');
        $fieldNameIn = trim($_POST['field_name'] ?? '');
        $placeholder = trim($_POST['placeholder'] ?? '');
        $helpText    = trim($_POST['help_text'] ?? '');
        $optionsRaw  = trim($_POST['options'] ?? '');
        $defaultVal  = trim($_POST['default_value'] ?? '');
        $isRequired  = !empty($_POST['is_required']) ? 1 : 0;
        $isActive    = isset($_POST['is_active']) ? (int)!empty($_POST['is_active']) : 1;

        if (!isset($catalog[$fieldType])) {
            redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode('Invalid field type selected.'));
        }
        if ($fieldLabel === '') {
            redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode('Field label is required.'));
        }

        $meta = $catalog[$fieldType];
        if (!$meta['is_input']) {
            $isRequired = 0;
            $placeholder = '';
            $defaultVal = '';
        }
        if ($meta['has_options'] && empty(parse_field_options($optionsRaw))) {
            redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode('Please provide at least one option for ' . $meta['label'] . '.'));
        }

        $optionsClean = null;
        if ($fieldType === 'table') {
            $tblNorm = normalize_table_config_from_post($_POST);
            if (!$tblNorm['ok']) {
                redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode($tblNorm['error']));
            }
            $optionsClean = $tblNorm['json'];
            $placeholder = '';
            $defaultVal = '';
        } elseif ($meta['has_options']) {
            $optionsClean = normalize_options_storage($optionsRaw);
        }

        $fieldName = generate_unique_field_name($db, $formId, $fieldLabel, $fieldNameIn);

        $stmtMax = $db->prepare("SELECT COALESCE(MAX(field_order), 0) + 1 FROM form_fields WHERE form_id = :fid");
        $stmtMax->execute([':fid' => $formId]);
        $nextOrder = (int)$stmtMax->fetchColumn();

        $stmtIns = $db->prepare("
            INSERT INTO form_fields (
                form_id, field_type, field_label, field_name, placeholder, help_text,
                options, default_value, is_required, field_order, is_active, created_at, updated_at
            ) VALUES (
                :fid, :ftype, :flabel, :fname, :place, :help,
                :opts, :def, :req, :ord, :act, :cat, :uat
            )
        ");
        $stmtIns->execute([
            ':fid'    => $formId,
            ':ftype'  => $fieldType,
            ':flabel' => $fieldLabel,
            ':fname'  => $fieldName,
            ':place'  => $placeholder !== '' ? $placeholder : null,
            ':help'   => $helpText !== '' ? $helpText : null,
            ':opts'   => $optionsClean,
            ':def'    => $defaultVal !== '' ? $defaultVal : null,
            ':req'    => $isRequired,
            ':ord'    => $nextOrder,
            ':act'    => $isActive,
            ':cat'    => $now,
            ':uat'    => $now,
        ]);

        $db->prepare("UPDATE forms SET updated_at = :uat WHERE id = :fid")->execute([':uat' => $now, ':fid' => $formId]);

        redirect("module-builder.php?module_id={$moduleId}&msg=" . urlencode('Field "' . $fieldLabel . '" added to form.'));
    }

    // 3. Edit Existing Field
    if ($action === 'edit_field') {
        $fieldId    = (int)($_POST['field_id'] ?? 0);
        $fieldType  = trim($_POST['field_type'] ?? 'text');
        $fieldLabel = trim($_POST['field_label'] ?? '');
        $fieldNameIn = trim($_POST['field_name'] ?? '');
        $placeholder = trim($_POST['placeholder'] ?? '');
        $helpText    = trim($_POST['help_text'] ?? '');
        $optionsRaw  = trim($_POST['options'] ?? '');
        $defaultVal  = trim($_POST['default_value'] ?? '');
        $isRequired  = !empty($_POST['is_required']) ? 1 : 0;
        $isActive    = !empty($_POST['is_active']) ? 1 : 0;

        if (!$fieldId || !isset($catalog[$fieldType]) || $fieldLabel === '') {
            redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode('Invalid field update parameters.'));
        }

        $meta = $catalog[$fieldType];
        if (!$meta['is_input']) {
            $isRequired = 0;
            $placeholder = '';
            $defaultVal = '';
        }
        if ($meta['has_options'] && empty(parse_field_options($optionsRaw))) {
            redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode('Please provide at least one option for ' . $meta['label'] . '.'));
        }

        $optionsClean = null;
        if ($fieldType === 'table') {
            $tblNorm = normalize_table_config_from_post($_POST);
            if (!$tblNorm['ok']) {
                redirect("module-builder.php?module_id={$moduleId}&error=" . urlencode($tblNorm['error']));
            }
            $optionsClean = $tblNorm['json'];
            $placeholder = '';
            $defaultVal = '';
        } elseif ($meta['has_options']) {
            $optionsClean = normalize_options_storage($optionsRaw);
        }

        $fieldName = generate_unique_field_name($db, $formId, $fieldLabel, $fieldNameIn, $fieldId);

        $stmtUp = $db->prepare("
            UPDATE form_fields
            SET field_type = :ftype, field_label = :flabel, field_name = :fname,
                placeholder = :place, help_text = :help, options = :opts,
                default_value = :def, is_required = :req, is_active = :act, updated_at = :uat
            WHERE id = :id AND form_id = :fid
        ");
        $stmtUp->execute([
            ':ftype'  => $fieldType,
            ':flabel' => $fieldLabel,
            ':fname'  => $fieldName,
            ':place'  => $placeholder !== '' ? $placeholder : null,
            ':help'   => $helpText !== '' ? $helpText : null,
            ':opts'   => $optionsClean,
            ':def'    => $defaultVal !== '' ? $defaultVal : null,
            ':req'    => $isRequired,
            ':act'    => $isActive,
            ':uat'    => $now,
            ':id'     => $fieldId,
            ':fid'    => $formId,
        ]);

        $db->prepare("UPDATE forms SET updated_at = :uat WHERE id = :fid")->execute([':uat' => $now, ':fid' => $formId]);

        redirect("module-builder.php?module_id={$moduleId}&msg=" . urlencode('Field "' . $fieldLabel . '" updated.'));
    }

    // 4. Delete Field
    if ($action === 'delete_field') {
        $fieldId = (int)($_POST['field_id'] ?? 0);
        if ($fieldId > 0) {
            $db->prepare("DELETE FROM form_fields WHERE id = :id AND form_id = :fid")->execute([':id' => $fieldId, ':fid' => $formId]);
            $db->prepare("UPDATE forms SET updated_at = :uat WHERE id = :fid")->execute([':uat' => $now, ':fid' => $formId]);
        }
        redirect("module-builder.php?module_id={$moduleId}&msg=" . urlencode('Field deleted successfully.'));
    }
}

// Re-fetch form & fields
$form = get_or_create_module_form($db, $moduleId, (int)$user['id']);
$fields = get_form_fields($db, $formId, false);
$activeFields = array_values(array_filter($fields, fn($f) => (int)$f['is_active'] === 1));

$subCountStmt = $db->prepare("SELECT COUNT(*) FROM form_submissions WHERE module_id = :mid");
$subCountStmt->execute([':mid' => $moduleId]);
$submissionsCount = (int)$subCountStmt->fetchColumn();

$usrCountStmt = $db->prepare("
    SELECT COUNT(DISTINCT u.id)
    FROM users u
    JOIN departments d ON d.id = u.department_id AND d.is_active = 1
    JOIN department_module_assignments dma ON dma.department_id = d.id AND dma.module_id = :mid
");
$usrCountStmt->execute([':mid' => $moduleId]);
$assignedUsersCount = (int)$usrCountStmt->fetchColumn();

// Group catalog by category for the selector
$groupedCatalog = [];
foreach ($catalog as $typeKey => $meta) {
    $groupedCatalog[$meta['category']][$typeKey] = $meta;
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Header & Breadcrumb -->
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <a href="<?= base_url('modules.php') ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Back to Modules
                </a>
                <?php if (!empty($module['parent_module_name'])): ?>
                    <span class="text-muted fs-8">/</span>
                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                        <i class="bi bi-layers me-1"></i><?= htmlspecialchars($module['parent_module_name']) ?>
                    </span>
                <?php endif; ?>
                <?php if ($form['status'] === 'published'): ?>
                    <span class="badge bg-success"><i class="bi bi-broadcast me-1"></i>Published</span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark"><i class="bi bi-pencil-square me-1"></i>Draft Mode</span>
                <?php endif; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1 d-flex align-items-center">
                <i class="bi <?= htmlspecialchars($module['icon'] ?: 'bi-box-seam') ?> text-primary me-2"></i>
                <?= htmlspecialchars($module['name']) ?> &ndash; Manage Form
            </h2>
            <p class="text-muted mb-0">
                Add dynamic fields, configure options & validation, reorder with drag-and-drop, preview, and publish.
            </p>
        </div>

        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#previewFormModal">
                <i class="bi bi-eye-fill me-1"></i> Quick Preview
            </button>
            <a href="<?= base_url('module-view.php?module_id=' . $moduleId . '&preview=1') ?>" target="_blank" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-box-arrow-up-right me-1"></i> Full-Page Preview
            </a>
            <a href="<?= base_url('module-submissions.php?module_id=' . $moduleId) ?>" class="btn btn-outline-dark btn-sm position-relative">
                <i class="bi bi-inbox-fill me-1"></i> View Submissions
                <?php if ($submissionsCount > 0): ?>
                    <span class="badge bg-primary ms-1"><?= $submissionsCount ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= base_url('module-users.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm position-relative">
                <i class="bi bi-people-fill me-1"></i> View Users
                <span class="badge bg-primary-subtle text-primary ms-1"><?= $assignedUsersCount ?></span>
            </a>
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

    <!-- Form Settings & Publish Controls Bar -->
    <div class="card border-0 shadow-sm rounded-3 mb-4">
        <div class="card-body p-4">
            <form action="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="save_form_settings">

                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold small text-uppercase text-muted mb-1">Form Title</label>
                        <input type="text" class="form-control" name="form_title" value="<?= htmlspecialchars($form['title']) ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold small text-uppercase text-muted mb-1">Form Description / Header Note</label>
                        <input type="text" class="form-control" name="form_description" value="<?= htmlspecialchars($form['description'] ?? '') ?>" placeholder="Optional introductory guidance for users">
                    </div>
                    <div class="col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                        <button type="submit" name="form_status_action" value="draft" class="btn btn-outline-secondary fw-semibold">
                            <i class="bi bi-file-earmark-text me-1"></i> Save as Draft
                        </button>
                        <button type="submit" name="form_status_action" value="published" class="btn btn-success fw-semibold shadow-sm">
                            <i class="bi bi-check2-circle me-1"></i> <?= $form['status'] === 'published' ? 'Publish Updates' : 'Publish Form' ?>
                        </button>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-3 mt-3 pt-2 border-top small text-muted">
                    <span><i class="bi bi-layers me-1 text-primary"></i>Total Fields: <strong><?= count($fields) ?></strong> (<?= count($activeFields) ?> Active)</span>
                    <span><i class="bi bi-clock-history me-1"></i>Last Updated: <strong><?= format_datetime($form['updated_at']) ?></strong></span>
                    <?php if (!empty($form['published_at'])): ?>
                        <span><i class="bi bi-broadcast me-1 text-success"></i>Published: <strong><?= format_datetime($form['published_at']) ?></strong></span>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <div class="row g-4">
        <!-- Left Canvas: Configured Form Fields (Drag & Drop) -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark">
                            <i class="bi bi-layout-text-window-reverse text-primary me-2"></i>Form Canvas (<?= count($fields) ?> fields)
                        </h6>
                        <small class="text-muted">Drag and drop the grip icon <i class="bi bi-grip-vertical"></i> to reorder fields</small>
                    </div>
                    <span class="badge bg-light text-secondary border" id="reorder-status-badge">
                        <i class="bi bi-arrows-move me-1"></i>Drag & Drop Ready
                    </span>
                </div>
                <div class="card-body p-3">
                    <?php if (empty($fields)): ?>
                        <div class="text-center py-5 text-muted">
                            <i class="bi bi-ui-checks-grid fs-1 text-secondary opacity-50 d-block mb-3"></i>
                            <h6 class="fw-bold text-dark">No Fields Configured Yet</h6>
                            <p class="small text-muted mb-0">Use the <strong>Add Form Field</strong> panel on the right to add text inputs, dropdowns, radio buttons, file uploads, headings, or rich text editors.</p>
                        </div>
                    <?php else: ?>
                        <div id="sortable-fields-list">
                            <?php foreach ($fields as $idx => $f): ?>
                                <?php
                                    $ftype = $f['field_type'];
                                    $cfg = $catalog[$ftype] ?? ['badge' => 'bg-secondary text-white', 'label' => ucfirst($ftype), 'icon' => 'bi-box', 'has_options' => false, 'is_input' => true];
                                    $isTableField = ($ftype === 'table');
                                    $tblCfgCard = $isTableField ? parse_table_config($f['options'] ?? '') : null;
                                    $optsArr = $isTableField ? [] : parse_field_options($f['options'] ?? '');
                                    $isActiveField = ((int)$f['is_active'] === 1);
                                ?>
                                <div class="builder-field-card type-<?= htmlspecialchars($ftype) ?> <?= $isActiveField ? '' : 'opacity-50 bg-light' ?>" data-field-id="<?= (int)$f['id'] ?>">
                                    <div class="d-flex justify-content-between align-items-start gap-2">
                                        <div class="d-flex align-items-start gap-2 flex-grow-1">
                                            <!-- Drag Handle -->
                                            <button type="button" class="btn btn-sm btn-light border drag-handle px-1 py-2 text-muted" title="Drag to reorder">
                                                <i class="bi bi-grip-vertical fs-5"></i>
                                            </button>

                                            <div class="flex-grow-1">
                                                <div class="d-flex flex-wrap align-items-center gap-2">
                                                    <span class="badge bg-light text-secondary border font-monospace field-order-num">#<?= $idx + 1 ?></span>
                                                    <span class="badge <?= $cfg['badge'] ?> fs-9">
                                                        <i class="bi <?= $cfg['icon'] ?> me-1"></i><?= htmlspecialchars($cfg['label']) ?>
                                                    </span>
                                                    <?php if ((int)$f['is_required'] === 1): ?>
                                                        <span class="badge bg-danger-subtle text-danger border border-danger border-opacity-25 fs-9">Required</span>
                                                    <?php endif; ?>
                                                    <span class="badge visibility-badge <?= $isActiveField ? 'bg-success-subtle text-success border border-success border-opacity-25' : 'bg-secondary text-white' ?> fs-9">
                                                        <?= $isActiveField ? 'Active' : 'Inactive' ?>
                                                    </span>
                                                </div>

                                                <h6 class="fw-bold text-dark mt-2 mb-1">
                                                    <?= htmlspecialchars($f['field_label']) ?>
                                                </h6>

                                                <?php if (!empty($f['help_text'])): ?>
                                                    <div class="text-secondary small mb-1"><i class="bi bi-question-circle me-1 text-primary"></i><?= htmlspecialchars($f['help_text']) ?></div>
                                                <?php endif; ?>

                                                <div class="d-flex flex-wrap gap-3 text-muted fs-9 mt-1">
                                                    <span>Key: <code><?= htmlspecialchars($f['field_name']) ?></code></span>
                                                    <?php if (!empty($f['placeholder'])): ?>
                                                        <span>Placeholder: <em>"<?= htmlspecialchars($f['placeholder']) ?>"</em></span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($f['default_value'])): ?>
                                                        <span>Default: <code><?= htmlspecialchars($f['default_value']) ?></code></span>
                                                    <?php endif; ?>
                                                </div>

                                                <?php if ($isTableField && $tblCfgCard): ?>
                                                    <div class="mt-2 p-2 bg-light border rounded">
                                                        <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                                                            <span class="text-muted fs-9 fw-semibold me-1"><i class="bi bi-table me-1"></i>Columns:</span>
                                                            <?php if (!empty($tblCfgCard['show_serial'])): ?>
                                                                <span class="badge bg-secondary-subtle text-secondary border fs-9">#</span>
                                                            <?php endif; ?>
                                                            <?php foreach ($tblCfgCard['columns'] as $tc): ?>
                                                                <span class="badge bg-white text-dark border fs-9">
                                                                    <?= htmlspecialchars($tc['label']) ?><?= !empty($tc['required']) ? '<span class="text-danger">*</span>' : '' ?>
                                                                    <span class="text-muted fw-normal">(<?= htmlspecialchars($tc['type']) ?>)</span>
                                                                </span>
                                                            <?php endforeach; ?>
                                                        </div>
                                                        <div class="text-muted fs-9">
                                                            <?= (int)$tblCfgCard['default_rows'] ?> starter row<?= (int)$tblCfgCard['default_rows'] === 1 ? '' : 's' ?>
                                                            &bull; <?= !empty($tblCfgCard['allow_add_rows']) ? 'Users can add/remove rows' : 'Fixed row count' ?>
                                                        </div>
                                                    </div>
                                                <?php elseif (!empty($optsArr)): ?>
                                                    <div class="mt-2 d-flex flex-wrap gap-1">
                                                        <?php foreach ($optsArr as $opt): ?>
                                                            <span class="badge bg-white text-dark border fs-9"><?= htmlspecialchars($opt) ?></span>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>

                                        <!-- Field Action Buttons -->
                                        <div class="d-flex flex-column flex-sm-row align-items-center gap-1 flex-shrink-0">
                                            <button type="button"
                                                    class="btn btn-sm btn-outline-secondary btn-toggle-visibility"
                                                    data-field-id="<?= (int)$f['id'] ?>"
                                                    title="<?= $isActiveField ? 'Set Inactive (Hide from Form)' : 'Set Active (Show on Form)' ?>">
                                                <i class="bi <?= $isActiveField ? 'bi-eye-fill' : 'bi-eye-slash-fill' ?>"></i>
                                            </button>

                                            <button type="button"
                                                    class="btn btn-sm btn-outline-primary btn-edit-field"
                                                    data-field='<?= htmlspecialchars(json_encode($f, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8') ?>'
                                                    title="Edit Field">
                                                <i class="bi bi-pencil-fill"></i>
                                            </button>

                                            <form action="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" method="POST" class="d-inline" onsubmit="return confirm('Delete field &quot;<?= htmlspecialchars(addslashes($f['field_label'])) ?>&quot;? Any submitted values for this field will also be removed.');">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_field">
                                                <input type="hidden" name="field_id" value="<?= (int)$f['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Field">
                                                    <i class="bi bi-trash-fill"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Right Panel: Add Field Form -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm rounded-3 sticky-top" style="top: 76px; z-index: 10;">
                <div class="card-header bg-white py-3">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-plus-circle-fill text-primary me-2"></i>Add Form Field
                    </h5>
                    <p class="text-muted small mb-0">Configure label, type, validation, options, and visibility</p>
                </div>
                <div class="card-body p-4">
                    <form action="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" method="POST" id="add-field-form">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="add_field">

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Field Type <span class="text-danger">*</span></label>
                            <select class="form-select fw-semibold" name="field_type" id="add-field-type" required>
                                <?php foreach ($groupedCatalog as $catName => $items): ?>
                                    <optgroup label="<?= htmlspecialchars($catName) ?>">
                                        <?php foreach ($items as $key => $meta): ?>
                                            <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($meta['label']) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold" id="add-label-caption">Field Label <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="field_label" id="add-field-label" placeholder="e.g. Research Project Title" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold small text-muted">Field Name (Auto-generated key)</label>
                            <input type="text" class="form-control form-control-sm font-monospace" name="field_name" id="add-field-name" placeholder="auto_generated_from_label">
                            <div class="form-text fs-9">Automatically generated from label; must be unique within this form.</div>
                        </div>

                        <div class="mb-3" id="add-placeholder-group">
                            <label class="form-label fw-semibold">Placeholder</label>
                            <input type="text" class="form-control" name="placeholder" placeholder="Hint text displayed inside empty input">
                        </div>

                        <div class="mb-3" id="add-help-group">
                            <label class="form-label fw-semibold">Help Text</label>
                            <input type="text" class="form-control" name="help_text" placeholder="Guidance text displayed below the field">
                        </div>

                        <div class="mb-3 d-none" id="add-options-group">
                            <label class="form-label fw-semibold">Field Options <span class="text-danger">*</span></label>
                            <textarea class="form-control font-monospace small" name="options" id="add-field-options" rows="4" placeholder="Enter one option per line (or comma-separated):&#10;Option A&#10;Option B&#10;Option C"></textarea>
                            <div class="form-text fs-9">Used for Dropdown / Select, Radio Buttons, and Checkboxes.</div>
                        </div>

                        <div class="mb-3 d-none" id="add-table-config-group">
                            <input type="hidden" name="table_config_json" id="add-table-config-json" value="">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label fw-semibold mb-0"><i class="bi bi-table text-primary me-1"></i>Table Columns <span class="text-danger">*</span></label>
                                <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold" id="add-btn-add-col">
                                    <i class="bi bi-plus-lg me-1"></i>Add Column
                                </button>
                            </div>
                            <div id="add-table-cols-list" class="d-flex flex-column gap-2 mb-2"></div>
                            <div class="row g-2 mb-2">
                                <div class="col-4">
                                    <label class="form-label fs-9 fw-semibold text-muted mb-1" for="add-table-default-rows">Starter Rows</label>
                                    <input type="number" class="form-control form-control-sm" id="add-table-default-rows" min="1" max="20" value="3">
                                </div>
                                <div class="col-8 d-flex flex-column justify-content-end gap-1">
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="add-table-allow-add" checked>
                                        <label class="form-check-label fs-9 fw-semibold" for="add-table-allow-add">Allow users to add/remove rows</label>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="add-table-show-serial" checked>
                                        <label class="form-check-label fs-9 fw-semibold" for="add-table-show-serial">Show serial (#) column</label>
                                    </div>
                                </div>
                            </div>
                            <div class="p-2 bg-white border rounded">
                                <div class="fs-9 text-muted fw-semibold mb-1">Nodal Officer Header Preview:</div>
                                <div id="add-table-preview" class="table-responsive"></div>
                            </div>
                        </div>

                        <div class="mb-3" id="add-default-group">
                            <label class="form-label fw-semibold">Default Value</label>
                            <input type="text" class="form-control" name="default_value" id="add-field-default" placeholder="Optional pre-filled value">
                            <div class="form-text fs-9" id="add-default-hint"></div>
                        </div>

                        <div class="row g-2 mb-4" id="add-toggles-row">
                            <div class="col-6" id="add-required-group">
                                <div class="form-check form-switch p-2 border rounded bg-light ps-5">
                                    <input class="form-check-input" type="checkbox" role="switch" name="is_required" value="1" id="add-is-required">
                                    <label class="form-check-label fw-semibold small" for="add-is-required">Required Field</label>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-check form-switch p-2 border rounded bg-light ps-5">
                                    <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="add-is-active" checked>
                                    <label class="form-check-label fw-semibold small" for="add-is-active">Active (Visible)</label>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm">
                            <i class="bi bi-plus-lg me-1"></i> Add Field to Form
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Edit Field Modal -->
<div class="modal fade" id="editFieldModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form action="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_field">
            <input type="hidden" name="field_id" id="edit-field-id">

            <div class="modal-header bg-dark text-white">
                <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit Form Field</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Field Type <span class="text-danger">*</span></label>
                        <select class="form-select fw-semibold" name="field_type" id="edit-field-type" required>
                            <?php foreach ($groupedCatalog as $catName => $items): ?>
                                <optgroup label="<?= htmlspecialchars($catName) ?>">
                                    <?php foreach ($items as $key => $meta): ?>
                                        <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($meta['label']) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Field Name (Key)</label>
                        <input type="text" class="form-control font-monospace" name="field_name" id="edit-field-name" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold" id="edit-label-caption">Field Label <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="field_label" id="edit-field-label" required>
                    </div>
                    <div class="col-md-6" id="edit-placeholder-group">
                        <label class="form-label fw-semibold">Placeholder</label>
                        <input type="text" class="form-control" name="placeholder" id="edit-field-placeholder">
                    </div>
                    <div class="col-md-6" id="edit-help-group">
                        <label class="form-label fw-semibold">Help Text</label>
                        <input type="text" class="form-control" name="help_text" id="edit-field-help">
                    </div>
                    <div class="col-12 d-none" id="edit-options-group">
                        <label class="form-label fw-semibold">Field Options <span class="text-danger">*</span></label>
                        <textarea class="form-control font-monospace small" name="options" id="edit-field-options" rows="4"></textarea>
                        <div class="form-text fs-9">One option per line (or comma-separated).</div>
                    </div>
                    <div class="col-12 d-none" id="edit-table-config-group">
                        <input type="hidden" name="table_config_json" id="edit-table-config-json" value="">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label fw-semibold mb-0"><i class="bi bi-table text-primary me-1"></i>Table Columns <span class="text-danger">*</span></label>
                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold" id="edit-btn-add-col">
                                <i class="bi bi-plus-lg me-1"></i>Add Column
                            </button>
                        </div>
                        <div id="edit-table-cols-list" class="d-flex flex-column gap-2 mb-2"></div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-3">
                                <label class="form-label fs-9 fw-semibold text-muted mb-1" for="edit-table-default-rows">Starter Rows</label>
                                <input type="number" class="form-control form-control-sm" id="edit-table-default-rows" min="1" max="20" value="3">
                            </div>
                            <div class="col-md-9 d-flex flex-wrap align-items-end gap-3 pb-1">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="edit-table-allow-add" checked>
                                    <label class="form-check-label small fw-semibold" for="edit-table-allow-add">Allow users to add/remove rows</label>
                                </div>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="edit-table-show-serial" checked>
                                    <label class="form-check-label small fw-semibold" for="edit-table-show-serial">Show serial (#) column</label>
                                </div>
                            </div>
                        </div>
                        <div class="p-2 bg-light border rounded">
                            <div class="fs-9 text-muted fw-semibold mb-1">Nodal Officer Header Preview:</div>
                            <div id="edit-table-preview" class="table-responsive"></div>
                        </div>
                    </div>
                    <div class="col-12" id="edit-default-group">
                        <label class="form-label fw-semibold">Default Value</label>
                        <input type="text" class="form-control" name="default_value" id="edit-field-default">
                    </div>
                    <div class="col-md-6" id="edit-required-group">
                        <div class="form-check form-switch p-2 border rounded bg-light ps-5">
                            <input class="form-check-input" type="checkbox" role="switch" name="is_required" value="1" id="edit-is-required">
                            <label class="form-check-label fw-semibold" for="edit-is-required">Required Field</label>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-check form-switch p-2 border rounded bg-light ps-5">
                            <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="edit-is-active">
                            <label class="form-check-label fw-semibold" for="edit-is-active">Active (Visible to Users)</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Save Field Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Quick Form Preview Modal -->
<div class="modal fade" id="previewFormModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <div>
                    <h5 class="modal-title mb-0"><i class="bi bi-eye-fill me-2 text-info"></i>Form Preview: <?= htmlspecialchars($form['title']) ?></h5>
                    <small class="text-secondary">Shows only Active fields in configured order (Status: <?= strtoupper($form['status']) ?>)</small>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4 p-md-5 bg-light">
                <div class="card border-0 shadow-sm mx-auto" style="max-width: 820px;">
                    <div class="card-header bg-white py-3">
                        <h4 class="fw-bold mb-1"><?= htmlspecialchars($form['title']) ?></h4>
                        <?php if (!empty($form['description'])): ?>
                            <p class="text-muted mb-0 small"><?= htmlspecialchars($form['description']) ?></p>
                        <?php endif; ?>
                    </div>
                    <div class="card-body p-4">
                        <?php if (empty($activeFields)): ?>
                            <p class="text-center text-muted py-4 mb-0">No active fields to preview.</p>
                        <?php else: ?>
                            <?php foreach ($activeFields as $pf): ?>
                                <?php
                                    $pType = $pf['field_type'];
                                    $pReq = ((int)$pf['is_required'] === 1);
                                    $pOpts = parse_field_options($pf['options'] ?? '');
                                    $pDef = $pf['default_value'] ?? '';
                                ?>
                                <?php if ($pType === 'heading'): ?>
                                    <h4 class="rendered-heading"><?= htmlspecialchars($pf['field_label']) ?></h4>
                                <?php elseif ($pType === 'instructions'): ?>
                                    <div class="rendered-subheading"><i class="bi bi-info-circle me-1 text-primary"></i><?= nl2br(htmlspecialchars($pf['field_label'])) ?></div>
                                <?php else: ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold">
                                            <?= htmlspecialchars($pf['field_label']) ?>
                                            <?php if ($pReq): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <?php if ($pType === 'textarea' || $pType === 'richtext'): ?>
                                            <textarea class="form-control" rows="<?= $pType === 'richtext' ? 5 : 3 ?>" placeholder="<?= htmlspecialchars($pf['placeholder'] ?? '') ?>" disabled><?= htmlspecialchars($pDef) ?></textarea>
                                            <?php if ($pType === 'richtext'): ?><small class="text-primary">Rich Text Editor (TinyMCE) renders here on live form</small><?php endif; ?>
                                        <?php elseif ($pType === 'select'): ?>
                                            <select class="form-select" disabled>
                                                <option><?= htmlspecialchars($pf['placeholder'] ?: '-- Select an option --') ?></option>
                                                <?php foreach ($pOpts as $o): ?>
                                                    <option <?= $pDef === $o ? 'selected' : '' ?>><?= htmlspecialchars($o) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php elseif ($pType === 'radio'): ?>
                                            <div class="d-flex flex-column gap-1">
                                                <?php foreach ($pOpts as $o): ?>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="radio" disabled <?= $pDef === $o ? 'checked' : '' ?>>
                                                        <label class="form-check-label"><?= htmlspecialchars($o) ?></label>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php elseif ($pType === 'checkbox'): ?>
                                            <div class="d-flex flex-column gap-1">
                                                <?php foreach ($pOpts as $o): ?>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" disabled>
                                                        <label class="form-check-label"><?= htmlspecialchars($o) ?></label>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php elseif ($pType === 'yes_no'): ?>
                                            <div class="d-flex gap-3">
                                                <div class="form-check"><input class="form-check-input" type="radio" disabled <?= $pDef === 'Yes' ? 'checked' : '' ?>><label class="form-check-label">Yes</label></div>
                                                <div class="form-check"><input class="form-check-input" type="radio" disabled <?= $pDef === 'No' ? 'checked' : '' ?>><label class="form-check-label">No</label></div>
                                            </div>
                                        <?php elseif ($pType === 'file'): ?>
                                            <input type="file" class="form-control" disabled>
                                        <?php elseif ($pType === 'image'): ?>
                                            <input type="file" accept="image/*" class="form-control" disabled>
                                            <small class="text-muted"><i class="bi bi-image me-1"></i>Accepts JPG, PNG, GIF, WEBP with inline preview</small>
                                        <?php elseif ($pType === 'table'): ?>
                                            <?php $ptCfg = parse_table_config($pf['options'] ?? ''); ?>
                                            <div class="arms-data-table-wrap">
                                                <div class="table-responsive">
                                                    <table class="table table-bordered table-sm arms-data-table align-middle">
                                                        <thead>
                                                            <tr>
                                                                <?php if (!empty($ptCfg['show_serial'])): ?>
                                                                    <th style="width: 48px;" class="text-center">#</th>
                                                                <?php endif; ?>
                                                                <?php foreach ($ptCfg['columns'] as $tc): ?>
                                                                    <th><?= htmlspecialchars($tc['label']) ?><?= !empty($tc['required']) ? '<span class="text-danger ms-1">*</span>' : '' ?></th>
                                                                <?php endforeach; ?>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php for ($pr = 1; $pr <= max(1, (int)$ptCfg['default_rows']); $pr++): ?>
                                                                <tr>
                                                                    <?php if (!empty($ptCfg['show_serial'])): ?>
                                                                        <td class="text-center text-muted small"><?= $pr ?></td>
                                                                    <?php endif; ?>
                                                                    <?php foreach ($ptCfg['columns'] as $tc): ?>
                                                                        <td><input type="text" class="form-control form-control-sm" placeholder="<?= htmlspecialchars($tc['label']) ?>" disabled></td>
                                                                    <?php endforeach; ?>
                                                                </tr>
                                                            <?php endfor; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </div>
                                        <?php else: ?>
                                            <input type="<?= htmlspecialchars($pType) ?>" class="form-control" value="<?= htmlspecialchars($pDef) ?>" placeholder="<?= htmlspecialchars($pf['placeholder'] ?? '') ?>" disabled>
                                        <?php endif; ?>

                                        <?php if (!empty($pf['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($pf['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-white">
                <a href="<?= base_url('module-view.php?module_id=' . $moduleId . '&preview=1') ?>" target="_blank" class="btn btn-outline-primary">
                    <i class="bi bi-box-arrow-up-right me-1"></i> Open Interactive Full-Page Preview
                </a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close Preview</button>
            </div>
        </div>
    </div>
</div>

<!-- SortableJS for Drag & Drop Reordering -->
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const fieldCatalog = <?= json_encode($catalog) ?>;
    const formId = <?= (int)$formId ?>;
    const csrfToken = <?= json_encode($csrfToken) ?>;
    const apiBuilderUrl = <?= json_encode(base_url('api/form-builder.php')) ?>;

    const tableColTypes = <?= json_encode(get_table_column_types()) ?>;

    function escHtml(str) {
        return String(str || '').replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
        });
    }

    function slugifyColKey(label) {
        const s = String(label || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 45);
        return s || 'col';
    }

    function createTableDesigner(prefix) {
        const listEl = document.getElementById(prefix + '-table-cols-list');
        const addBtn = document.getElementById(prefix + '-btn-add-col');
        const defRowsEl = document.getElementById(prefix + '-table-default-rows');
        const allowAddEl = document.getElementById(prefix + '-table-allow-add');
        const showSerialEl = document.getElementById(prefix + '-table-show-serial');
        const previewEl = document.getElementById(prefix + '-table-preview');
        const jsonEl = document.getElementById(prefix + '-table-config-json');
        let cols = [];

        function buildConfig() {
            const used = {};
            const normalizedCols = [];
            cols.forEach(function (c, i) {
                const label = (c.label || '').trim();
                const base = slugifyColKey(c.key || label || ('col_' + (i + 1)));
                let key = base;
                let suf = 2;
                while (used[key]) { key = base + '_' + suf++; }
                used[key] = true;
                const opts = (c.type === 'select')
                    ? String(c.optionsText || '').split(/[\n,]+/).map(s => s.trim()).filter(Boolean)
                    : [];
                normalizedCols.push({
                    key: key,
                    label: label,
                    type: c.type || 'text',
                    options: opts,
                    required: !!c.required
                });
            });
            return {
                columns: normalizedCols,
                default_rows: Math.max(1, Math.min(20, Number(defRowsEl ? defRowsEl.value : 3) || 3)),
                allow_add_rows: !!(allowAddEl && allowAddEl.checked),
                show_serial: !!(showSerialEl && showSerialEl.checked)
            };
        }

        function syncOutputs() {
            const cfg = buildConfig();
            if (jsonEl) jsonEl.value = JSON.stringify(cfg);
            if (!previewEl) return;
            const visibleCols = cfg.columns.filter(c => c.label.length > 0);
            if (visibleCols.length === 0) {
                previewEl.innerHTML = '<div class="small text-muted fst-italic">Add at least one column header to preview.</div>';
                return;
            }
            let html = '<table class="table table-bordered table-sm arms-data-table mb-0"><thead><tr>';
            if (cfg.show_serial) html += '<th class="text-center" style="width:40px;">#</th>';
            visibleCols.forEach(c => {
                html += '<th>' + escHtml(c.label) + (c.required ? '<span class="text-danger">*</span>' : '') + '</th>';
            });
            html += '</tr></thead><tbody><tr>';
            if (cfg.show_serial) html += '<td class="text-center text-muted small">1</td>';
            visibleCols.forEach(c => {
                html += '<td class="text-muted fs-9 fst-italic">' + escHtml(tableColTypes[c.type] || 'Text') + '</td>';
            });
            html += '</tr></tbody></table>';
            previewEl.innerHTML = html;
        }

        function renderRows() {
            if (!listEl) return;
            listEl.innerHTML = '';
            cols.forEach(function (col, idx) {
                const row = document.createElement('div');
                row.className = 'table-col-builder-row';
                const typeOpts = Object.keys(tableColTypes).map(t =>
                    '<option value="' + escHtml(t) + '"' + (col.type === t ? ' selected' : '') + '>' + escHtml(tableColTypes[t]) + '</option>'
                ).join('');
                row.innerHTML =
                    '<div class="row g-1 align-items-center">' +
                        '<div class="col-5">' +
                            '<input type="text" class="form-control form-control-sm js-col-label" placeholder="Column name (e.g. Name)" value="' + escHtml(col.label) + '">' +
                        '</div>' +
                        '<div class="col-3">' +
                            '<select class="form-select form-select-sm js-col-type">' + typeOpts + '</select>' +
                        '</div>' +
                        '<div class="col-2 text-center">' +
                            '<label class="form-check-label fs-9 d-inline-flex align-items-center gap-1 mb-0" title="Required in filled rows">' +
                                '<input type="checkbox" class="form-check-input mt-0 js-col-req"' + (col.required ? ' checked' : '') + '>Req' +
                            '</label>' +
                        '</div>' +
                        '<div class="col-2 d-flex justify-content-end gap-0">' +
                            '<button type="button" class="btn btn-sm btn-outline-secondary border-0 p-1 js-col-up" title="Move up"' + (idx === 0 ? ' disabled' : '') + '><i class="bi bi-arrow-up"></i></button>' +
                            '<button type="button" class="btn btn-sm btn-outline-secondary border-0 p-1 js-col-down" title="Move down"' + (idx === cols.length - 1 ? ' disabled' : '') + '><i class="bi bi-arrow-down"></i></button>' +
                            '<button type="button" class="btn btn-sm btn-outline-danger border-0 p-1 js-col-del" title="Remove column"' + (cols.length <= 1 ? ' disabled' : '') + '><i class="bi bi-trash"></i></button>' +
                        '</div>' +
                    '</div>' +
                    '<div class="mt-1 js-col-opts-wrap' + (col.type === 'select' ? '' : ' d-none') + '">' +
                        '<input type="text" class="form-control form-control-sm js-col-opts" placeholder="Dropdown options (comma-separated, e.g. Option A, Option B)" value="' + escHtml(col.optionsText || '') + '">' +
                    '</div>';

                row.querySelector('.js-col-label').addEventListener('input', function () {
                    col.label = this.value;
                    if (!col.lockedKey) col.key = '';
                    syncOutputs();
                });
                row.querySelector('.js-col-type').addEventListener('change', function () {
                    col.type = this.value;
                    row.querySelector('.js-col-opts-wrap').classList.toggle('d-none', col.type !== 'select');
                    syncOutputs();
                });
                row.querySelector('.js-col-opts').addEventListener('input', function () {
                    col.optionsText = this.value;
                    syncOutputs();
                });
                row.querySelector('.js-col-req').addEventListener('change', function () {
                    col.required = this.checked;
                    syncOutputs();
                });
                row.querySelector('.js-col-up').addEventListener('click', function () {
                    if (idx === 0) return;
                    const tmp = cols[idx - 1]; cols[idx - 1] = cols[idx]; cols[idx] = tmp;
                    renderRows();
                    syncOutputs();
                });
                row.querySelector('.js-col-down').addEventListener('click', function () {
                    if (idx >= cols.length - 1) return;
                    const tmp = cols[idx + 1]; cols[idx + 1] = cols[idx]; cols[idx] = tmp;
                    renderRows();
                    syncOutputs();
                });
                row.querySelector('.js-col-del').addEventListener('click', function () {
                    if (cols.length <= 1) return;
                    cols.splice(idx, 1);
                    renderRows();
                    syncOutputs();
                });
                listEl.appendChild(row);
            });
            syncOutputs();
        }

        if (addBtn) {
            addBtn.addEventListener('click', function () {
                cols.push({ key: '', label: '', type: 'text', optionsText: '', required: false, lockedKey: false });
                renderRows();
                const inputs = listEl.querySelectorAll('.js-col-label');
                if (inputs.length) inputs[inputs.length - 1].focus();
            });
        }
        [defRowsEl, allowAddEl, showSerialEl].forEach(el => {
            if (el) el.addEventListener('change', syncOutputs);
            if (el) el.addEventListener('input', syncOutputs);
        });

        function loadConfig(rawOptions) {
            let parsed = null;
            if (rawOptions && typeof rawOptions === 'string' && rawOptions.trim().startsWith('{')) {
                try { parsed = JSON.parse(rawOptions); } catch (e) { parsed = null; }
            }
            if (parsed && Array.isArray(parsed.columns) && parsed.columns.length > 0) {
                cols = parsed.columns.map(c => ({
                    key: c.key || '',
                    label: c.label || '',
                    type: c.type || 'text',
                    optionsText: Array.isArray(c.options) ? c.options.join(', ') : (c.options || ''),
                    required: !!c.required,
                    lockedKey: !!c.key
                }));
                if (defRowsEl) defRowsEl.value = parsed.default_rows || 3;
                if (allowAddEl) allowAddEl.checked = parsed.allow_add_rows !== false;
                if (showSerialEl) showSerialEl.checked = parsed.show_serial !== false;
            } else {
                cols = [
                    { key: '', label: '', type: 'text', optionsText: '', required: false, lockedKey: false },
                    { key: '', label: '', type: 'text', optionsText: '', required: false, lockedKey: false }
                ];
                if (defRowsEl) defRowsEl.value = 3;
                if (allowAddEl) allowAddEl.checked = true;
                if (showSerialEl) showSerialEl.checked = true;
            }
            renderRows();
        }

        function validate() {
            const cfg = buildConfig();
            if (jsonEl) jsonEl.value = JSON.stringify(cfg);
            const validCols = cfg.columns.filter(c => c.label.length > 0);
            if (validCols.length === 0) {
                if (window.showToast) window.showToast('Please define at least one column header for the Data Table.', 'danger');
                return false;
            }
            for (const c of validCols) {
                if (c.type === 'select' && c.options.length === 0) {
                    if (window.showToast) window.showToast('Please add dropdown options for column "' + c.label + '".', 'danger');
                    return false;
                }
            }
            return true;
        }

        return { loadConfig: loadConfig, syncOutputs: syncOutputs, validate: validate };
    }

    const addTableDesigner = createTableDesigner('add');
    const editTableDesigner = createTableDesigner('edit');
    addTableDesigner.loadConfig(null);

    // Helper to toggle visibility of field configuration controls based on field type
    function configureFieldControls(prefix, typeVal) {
        const meta = fieldCatalog[typeVal] || { is_input: true, has_options: false, has_table_config: false, has_placeholder: true, has_default: true };
        const labelCaption = document.getElementById(prefix + '-label-caption');
        const placeholderGroup = document.getElementById(prefix + '-placeholder-group');
        const helpGroup = document.getElementById(prefix + '-help-group');
        const optionsGroup = document.getElementById(prefix + '-options-group');
        const tableConfigGroup = document.getElementById(prefix + '-table-config-group');
        const defaultGroup = document.getElementById(prefix + '-default-group');
        const requiredGroup = document.getElementById(prefix + '-required-group');
        const defaultHint = document.getElementById(prefix + '-default-hint');

        if (labelCaption) {
            if (typeVal === 'heading') {
                labelCaption.innerHTML = 'Section Heading Title <span class="text-danger">*</span>';
            } else if (typeVal === 'instructions') {
                labelCaption.innerHTML = 'Instructions / Description Text <span class="text-danger">*</span>';
            } else if (typeVal === 'table') {
                labelCaption.innerHTML = 'Table Title / Heading <span class="text-danger">*</span>';
            } else {
                labelCaption.innerHTML = 'Field Label <span class="text-danger">*</span>';
            }
        }

        if (placeholderGroup) placeholderGroup.classList.toggle('d-none', !meta.has_placeholder);
        if (helpGroup) helpGroup.classList.toggle('d-none', !meta.is_input);
        if (optionsGroup) {
            optionsGroup.classList.toggle('d-none', !meta.has_options);
            const optTextarea = optionsGroup.querySelector('textarea');
            if (optTextarea) optTextarea.required = !!meta.has_options;
        }
        if (tableConfigGroup) {
            tableConfigGroup.classList.toggle('d-none', !meta.has_table_config);
        }
        if (defaultGroup) defaultGroup.classList.toggle('d-none', !meta.has_default);
        if (requiredGroup) requiredGroup.classList.toggle('d-none', !meta.is_input);

        if (defaultHint) {
            if (typeVal === 'yes_no') {
                defaultHint.textContent = 'Enter "Yes" or "No"';
            } else if (typeVal === 'date') {
                defaultHint.textContent = 'Use YYYY-MM-DD format (e.g. 2025-05-01)';
            } else if (typeVal === 'checkbox') {
                defaultHint.textContent = 'Comma-separated default checked options';
            } else {
                defaultHint.textContent = '';
            }
        }
    }

    const addFieldForm = document.getElementById('add-field-form');
    if (addFieldForm) {
        addFieldForm.addEventListener('submit', function (ev) {
            if (document.getElementById('add-field-type')?.value === 'table' && !addTableDesigner.validate()) {
                ev.preventDefault();
            }
        });
    }
    const editFieldForm = document.querySelector('#editFieldModal form');
    if (editFieldForm) {
        editFieldForm.addEventListener('submit', function (ev) {
            if (document.getElementById('edit-field-type')?.value === 'table' && !editTableDesigner.validate()) {
                ev.preventDefault();
            }
        });
    }

    // Auto-generate field_name as admin types label
    const addLabel = document.getElementById('add-field-label');
    const addName = document.getElementById('add-field-name');
    let addNameManuallyEdited = false;

    if (addName) {
        addName.addEventListener('input', () => {
            addNameManuallyEdited = addName.value.trim().length > 0;
        });
    }
    if (addLabel && addName) {
        addLabel.addEventListener('input', () => {
            if (!addNameManuallyEdited) {
                const slug = addLabel.value
                    .toLowerCase()
                    .replace(/[^a-z0-9]+/g, '_')
                    .replace(/^_+|_+$/g, '')
                    .slice(0, 60);
                addName.value = slug;
            }
        });
    }

    // Wire Add Form Type selector
    const addTypeSelect = document.getElementById('add-field-type');
    if (addTypeSelect) {
        addTypeSelect.addEventListener('change', () => configureFieldControls('add', addTypeSelect.value));
        configureFieldControls('add', addTypeSelect.value);
    }

    // Wire Edit Field Modal
    const editTypeSelect = document.getElementById('edit-field-type');
    if (editTypeSelect) {
        editTypeSelect.addEventListener('change', () => configureFieldControls('edit', editTypeSelect.value));
    }

    const editModalEl = document.getElementById('editFieldModal');
    const editModal = editModalEl ? new bootstrap.Modal(editModalEl) : null;

    document.querySelectorAll('.btn-edit-field').forEach(btn => {
        btn.addEventListener('click', function () {
            const data = JSON.parse(this.dataset.field || '{}');
            document.getElementById('edit-field-id').value = data.id || '';
            document.getElementById('edit-field-type').value = data.field_type || 'text';
            document.getElementById('edit-field-name').value = data.field_name || '';
            document.getElementById('edit-field-label').value = data.field_label || '';
            document.getElementById('edit-field-placeholder').value = data.placeholder || '';
            document.getElementById('edit-field-help').value = data.help_text || '';
            document.getElementById('edit-field-options').value = data.options || '';
            document.getElementById('edit-field-default').value = data.default_value || '';
            document.getElementById('edit-is-required').checked = Number(data.is_required) === 1;
            document.getElementById('edit-is-active').checked = Number(data.is_active) === 1;

            if (data.field_type === 'table') {
                editTableDesigner.loadConfig(data.options || '');
            } else {
                editTableDesigner.loadConfig(null);
            }

            configureFieldControls('edit', data.field_type || 'text');
            if (editModal) editModal.show();
        });
    });

    // Wire Drag & Drop Reordering via SortableJS
    const sortableEl = document.getElementById('sortable-fields-list');
    const reorderStatus = document.getElementById('reorder-status-badge');
    if (sortableEl && typeof Sortable !== 'undefined') {
        new Sortable(sortableEl, {
            animation: 180,
            handle: '.drag-handle',
            ghostClass: 'bg-primary-subtle',
            onEnd: async function () {
                const cards = Array.from(sortableEl.querySelectorAll('.builder-field-card'));
                const fieldIds = cards.map((card, i) => {
                    const numBadge = card.querySelector('.field-order-num');
                    if (numBadge) numBadge.textContent = '#' + (i + 1);
                    return Number(card.dataset.fieldId);
                });

                if (reorderStatus) {
                    reorderStatus.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving order...';
                }

                try {
                    const res = await fetch(apiBuilderUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                        body: JSON.stringify({
                            action: 'reorder_fields',
                            form_id: formId,
                            field_ids: fieldIds,
                            csrf_token: csrfToken
                        })
                    });
                    const json = await res.json();
                    if (json.status === 'success') {
                        if (reorderStatus) reorderStatus.innerHTML = '<i class="bi bi-check-circle-fill text-success me-1"></i>Order Saved';
                        if (window.showToast) window.showToast('Field order updated.', 'success');
                    } else {
                        if (reorderStatus) reorderStatus.innerHTML = '<i class="bi bi-exclamation-triangle text-danger me-1"></i>Save Failed';
                        if (window.showToast) window.showToast(json.message || 'Could not save order', 'danger');
                    }
                } catch (err) {
                    if (reorderStatus) reorderStatus.innerHTML = '<i class="bi bi-exclamation-triangle text-danger me-1"></i>Network Error';
                }
            }
        });
    }

    // Wire Visibility Toggle Buttons
    document.querySelectorAll('.btn-toggle-visibility').forEach(btn => {
        btn.addEventListener('click', async function () {
            const fieldId = Number(this.dataset.fieldId);
            const card = this.closest('.builder-field-card');
            const badge = card ? card.querySelector('.visibility-badge') : null;
            const icon = this.querySelector('i');

            try {
                const res = await fetch(apiBuilderUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                    body: JSON.stringify({
                        action: 'toggle_visibility',
                        form_id: formId,
                        field_id: fieldId,
                        csrf_token: csrfToken
                    })
                });
                const json = await res.json();
                if (json.status === 'success') {
                    const active = Number(json.is_active) === 1;
                    if (card) {
                        card.classList.toggle('opacity-50', !active);
                        card.classList.toggle('bg-light', !active);
                    }
                    if (badge) {
                        badge.className = 'badge visibility-badge fs-9 ' + (active
                            ? 'bg-success-subtle text-success border border-success border-opacity-25'
                            : 'bg-secondary text-white');
                        badge.textContent = active ? 'Active' : 'Inactive';
                    }
                    if (icon) {
                        icon.className = 'bi ' + (active ? 'bi-eye-fill' : 'bi-eye-slash-fill');
                    }
                    if (window.showToast) window.showToast(json.message, 'success');
                }
            } catch (err) {
                if (window.showToast) window.showToast('Error updating field visibility.', 'danger');
            }
        });
    });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
