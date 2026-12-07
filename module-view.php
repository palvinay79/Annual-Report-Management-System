<?php
/**
 * Dynamic Module Form View & Submission Handler
 * Renders active fields configured by Admin, validates inputs server-side,
 * supports Save as Draft, Final Submit, File Uploads, and Read-Only Submitted View.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_login();
$user    = get_current_user_data();
$isAdmin = is_admin();
$db      = getDb();

$moduleId  = !empty($_GET['module_id']) ? (int)$_GET['module_id'] : 0;
$isPreview = !empty($_GET['preview']) && $isAdmin;

if (!$moduleId) {
    redirect('dashboard.php?error=No+module+selected');
}

// Fetch Module
$stmtMod = $db->prepare("SELECT * FROM modules WHERE id = :id LIMIT 1");
$stmtMod->execute([':id' => $moduleId]);
$module = $stmtMod->fetch();
if (!$module) {
    redirect('dashboard.php?error=Module+not+found');
}

// Verify User Access: JDR Admin can view any module; standard user must belong to a department assigned to this module
if (!$isAdmin) {
    if (!user_can_access_module($db, (int)$user['id'], $moduleId)) {
        redirect('dashboard.php?error=' . urlencode('You do not have access to this module. Modules are accessible only if assigned to your registered Department.'));
    }
}

// Fetch Form for this module
$stmtForm = $db->prepare("SELECT * FROM forms WHERE module_id = :mid LIMIT 1");
$stmtForm->execute([':mid' => $moduleId]);
$form = $stmtForm->fetch();

if (!$form && $isAdmin) {
    $form = get_or_create_module_form($db, $moduleId, (int)$user['id']);
}

$fields = $form ? get_form_fields($db, (int)$form['id'], true) : [];
$formIsPublished = ($form && $form['status'] === 'published');

// Fetch existing user submission (if any)
$userSubmission = null;
$savedValues    = [];
$savedFiles     = [];

if ($form) {
    $stmtSub = $db->prepare("SELECT * FROM form_submissions WHERE module_id = :mid AND user_id = :uid LIMIT 1");
    $stmtSub->execute([':mid' => $moduleId, ':uid' => $user['id']]);
    $userSubmission = $stmtSub->fetch();

    if ($userSubmission) {
        $stmtVals = $db->prepare("SELECT field_id, field_value FROM form_submission_values WHERE submission_id = :sid");
        $stmtVals->execute([':sid' => $userSubmission['id']]);
        foreach ($stmtVals->fetchAll() as $row) {
            $savedValues[(int)$row['field_id']] = $row['field_value'];
        }

        $stmtFiles = $db->prepare("SELECT * FROM form_submission_files WHERE submission_id = :sid ORDER BY id DESC");
        $stmtFiles->execute([':sid' => $userSubmission['id']]);
        foreach ($stmtFiles->fetchAll() as $frow) {
            $fid = (int)$frow['field_id'];
            if (!isset($savedFiles[$fid])) {
                $savedFiles[$fid] = $frow;
            }
        }
    }
}

$validationErrors = [];
$postedValues     = [];

// Handle Form Submission (Draft or Final Submit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_dynamic_form') {
    if ($isPreview) {
        redirect("module-view.php?module_id={$moduleId}&preview=1&msg=" . urlencode('Preview mode: submissions are disabled while previewing.'));
    }

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $validationErrors[] = 'Security session expired. Please refresh and submit again.';
    } elseif (!$form || !$formIsPublished) {
        $validationErrors[] = 'This form is not currently published for submissions.';
    } else {
        $submitMode = ($_POST['submit_mode'] ?? 'submit') === 'draft' ? 'draft' : 'submit';
        $postData   = $_POST['data'] ?? [];
        $result     = process_user_form_submission($db, $module, $form, $fields, (int)$user['id'], $submitMode, $postData, $_FILES);

        if ($result['ok']) {
            $successMsg = ($result['status'] === 'draft')
                ? 'Your progress has been saved as a Draft. You can resume editing anytime before final submission.'
                : 'Your form response has been submitted successfully!';
            redirect("module-view.php?module_id={$moduleId}&msg=" . urlencode($successMsg));
        } else {
            $validationErrors = $result['errors'];
            // Preserve user's entered values so they don't lose work on validation errors
            foreach ($fields as $f) {
                $fid = (int)$f['id'];
                if (isset($postData[$fid])) {
                    $postedValues[$fid] = is_array($postData[$fid])
                        ? json_encode($postData[$fid], JSON_UNESCAPED_UNICODE)
                        : (string)$postData[$fid];
                } elseif ($f['field_type'] === 'checkbox') {
                    $postedValues[$fid] = '[]';
                }
            }
        }
    }
}

// Determine whether form is currently editable for this user
$isLockedReadOnly = false;
if (!$isPreview && $userSubmission && $userSubmission['status'] === 'submitted' && (int)$userSubmission['is_editable'] === 0) {
    $isLockedReadOnly = true;
}

$csrfToken = get_csrf_token();
include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <!-- Top Bar -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-3 border-bottom">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <a href="<?= base_url('dashboard.php') ?>" class="text-decoration-none text-secondary fs-8 fw-semibold">
                    &larr; Back to Dashboard
                </a>
                <span class="text-muted fs-8">/</span>
                <span class="badge bg-light text-secondary border font-monospace">
                    <?= htmlspecialchars($module['code']) ?>
                </span>
                <?php if ($isPreview): ?>
                    <span class="badge bg-warning text-dark"><i class="bi bi-eye me-1"></i>Admin Preview Mode</span>
                <?php endif; ?>
            </div>
            <h2 class="fw-bold text-dark mb-1 d-flex align-items-center">
                <i class="bi <?= htmlspecialchars($module['icon'] ?: 'bi-box-seam') ?> text-primary me-2"></i>
                <?= htmlspecialchars($module['name']) ?>
            </h2>
            <p class="text-muted mb-0"><?= htmlspecialchars($module['description'] ?? 'Fill in the requested module information below.') ?></p>
        </div>

        <?php if ($isAdmin): ?>
            <div class="d-flex gap-2 mt-3 mt-md-0">
                <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-pencil-square me-1"></i> Manage Form
                </a>
                <a href="<?= base_url('module-submissions.php?module_id=' . $moduleId) ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-inbox me-1"></i> View Submissions
                </a>
            </div>
        <?php endif; ?>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($validationErrors)): ?>
        <div class="alert alert-danger shadow-sm mb-4" role="alert">
            <div class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill me-2"></i>Please correct the following errors:</div>
            <ul class="mb-0 ps-3 small">
                <?php foreach ($validationErrors as $err): ?>
                    <li><?= htmlspecialchars($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($userSubmission && !$isPreview): ?>
        <?php
            $stMeta = get_submission_status_meta($userSubmission['status']);
            $subCode = format_submission_code((int)$userSubmission['id']);
        ?>
        <div class="card border-0 shadow-sm mb-4 <?= $isLockedReadOnly ? 'border-start border-4 border-success' : ($userSubmission['status'] === 'reopened' ? 'border-start border-4 border-warning' : 'border-start border-4 border-secondary') ?>">
            <div class="card-body p-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-center gap-3">
                    <span class="badge <?= $stMeta['badge'] ?> fs-7 px-3 py-2">
                        <i class="bi <?= $stMeta['icon'] ?> me-1"></i><?= $stMeta['label'] ?>
                    </span>
                    <div>
                        <div class="fw-bold text-dark">
                            Submission ID: <span class="font-monospace text-primary"><?= $subCode ?></span>
                        </div>
                        <div class="text-muted small">
                            <?php if (!empty($userSubmission['submitted_at'])): ?>
                                Submitted on <strong><?= format_datetime($userSubmission['submitted_at']) ?></strong> &bull;
                            <?php endif; ?>
                            Last updated: <strong><?= format_datetime($userSubmission['updated_at']) ?></strong>
                        </div>
                    </div>
                </div>

                <div>
                    <?php if ($isLockedReadOnly): ?>
                        <span class="badge bg-light text-secondary border p-2">
                            <i class="bi bi-lock-fill me-1"></i>Locked (Contact Admin to reopen editing)
                        </span>
                    <?php elseif ($userSubmission['status'] === 'reopened'): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning p-2">
                            <i class="bi bi-unlock-fill me-1"></i>Reopened by Admin for Editing
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="row justify-content-center">
        <div class="col-lg-10 col-xl-9">
            <?php if (!$form || (!$formIsPublished && !$isPreview) || empty($fields)): ?>
                <div class="card border-0 shadow-sm rounded-3 text-center py-5">
                    <div class="card-body p-4">
                        <i class="bi bi-ui-checks fs-1 text-secondary opacity-50 d-block mb-3"></i>
                        <?php if (!$form || empty($fields)): ?>
                            <h5 class="fw-bold text-dark">No Form Configured Yet</h5>
                            <p class="text-muted mb-3">The Administrator has not added fields to this module's form yet.</p>
                        <?php else: ?>
                            <h5 class="fw-bold text-dark">Form Not Yet Published</h5>
                            <p class="text-muted mb-3">The form for this module is currently in Draft status and has not been published for submissions yet.</p>
                        <?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <a href="<?= base_url('module-builder.php?module_id=' . $moduleId) ?>" class="btn btn-primary btn-sm">
                                <i class="bi bi-pencil-square me-1"></i> Open Manage Form (Builder)
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif ($isLockedReadOnly): ?>
                <!-- ================= READ-ONLY SUBMITTED RESPONSE VIEW ================= -->
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div>
                            <h5 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($form['title']) ?></h5>
                            <?php if (!empty($form['description'])): ?>
                                <small class="text-muted"><?= htmlspecialchars($form['description']) ?></small>
                            <?php endif; ?>
                        </div>
                        <a href="<?= base_url('export-docx.php?submission_id=' . $userSubmission['id']) ?>" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-file-earmark-word-fill me-1"></i> Download My Copy (DOCX)
                        </a>
                    </div>
                    <div class="card-body p-4 p-md-5">
                        <?php foreach ($fields as $f): ?>
                            <?php
                                $fid = (int)$f['id'];
                                $ftype = $f['field_type'];
                                $val = $savedValues[$fid] ?? null;
                                $fileRow = $savedFiles[$fid] ?? null;
                            ?>
                            <?php if ($ftype === 'heading'): ?>
                                <h3 class="rendered-heading"><?= htmlspecialchars($f['field_label']) ?></h3>
                            <?php elseif ($ftype === 'instructions'): ?>
                                <div class="rendered-subheading">
                                    <i class="bi bi-info-circle me-1 text-primary"></i>
                                    <?= nl2br(htmlspecialchars($f['field_label'])) ?>
                                </div>
                            <?php else: ?>
                                <div class="mb-4 p-3 bg-light rounded-3 border">
                                    <div class="fw-bold text-dark mb-1"><?= htmlspecialchars($f['field_label']) ?></div>
                                    <?php if (!empty($f['help_text'])): ?>
                                        <div class="text-muted fs-8 mb-2"><?= htmlspecialchars($f['help_text']) ?></div>
                                    <?php endif; ?>

                                    <div class="mt-2">
                                        <?php if ($ftype === 'richtext'): ?>
                                            <div class="p-3 bg-white rounded border">
                                                <?= trim((string)$val) !== '' ? sanitize_rich_html($val) : '<span class="text-muted fst-italic">No response provided</span>' ?>
                                            </div>
                                        <?php elseif ($ftype === 'file'): ?>
                                            <?php if ($fileRow): ?>
                                                <a href="<?= base_url('download-file.php?id=' . $fileRow['id']) ?>" class="btn btn-sm btn-outline-primary bg-white">
                                                    <i class="bi bi-download me-1"></i>
                                                    <?= htmlspecialchars($fileRow['original_name']) ?>
                                                    <span class="text-muted ms-1">(<?= format_file_size((int)$fileRow['file_size']) ?>)</span>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted fst-italic">No file uploaded</span>
                                            <?php endif; ?>
                                        <?php elseif ($ftype === 'checkbox'): ?>
                                            <?php
                                                $arr = json_decode((string)$val, true);
                                                if (is_array($arr) && !empty($arr)):
                                            ?>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <?php foreach ($arr as $item): ?>
                                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25">
                                                            <i class="bi bi-check2 me-1"></i><?= htmlspecialchars($item) ?>
                                                        </span>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php else: ?>
                                                <span class="text-muted fst-italic">None selected</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <div class="text-dark fw-medium bg-white p-2 px-3 rounded border">
                                                <?= trim((string)$val) !== '' ? nl2br(htmlspecialchars((string)$val)) : '<span class="text-muted fst-italic">—</span>' ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>

            <?php else: ?>
                <!-- ================= INTERACTIVE DYNAMIC FORM ================= -->
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                        <div>
                            <h5 class="fw-bold mb-0 text-dark">
                                <i class="bi bi-ui-checks text-primary me-2"></i><?= htmlspecialchars($form['title']) ?>
                            </h5>
                            <?php if (!empty($form['description'])): ?>
                                <small class="text-muted"><?= htmlspecialchars($form['description']) ?></small>
                            <?php endif; ?>
                        </div>
                        <span class="badge bg-light text-secondary border">
                            <span class="text-danger">*</span> Indicates required field
                        </span>
                    </div>

                    <div class="card-body p-4 p-md-5">
                        <form action="<?= base_url('module-view.php?module_id=' . $moduleId . ($isPreview ? '&preview=1' : '')) ?>"
                              method="POST"
                              enctype="multipart/form-data"
                              id="dynamic-submission-form">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="submit_dynamic_form">
                            <input type="hidden" name="submit_mode" id="submit-mode-input" value="submit">

                            <?php foreach ($fields as $f): ?>
                                <?php
                                    $fid        = (int)$f['id'];
                                    $ftype      = $f['field_type'];
                                    $isRequired = ((int)$f['is_required'] === 1);
                                    $opts       = parse_field_options($f['options'] ?? '');

                                    // Determine field value priority: posted on validation failure -> saved DB value -> field default_value
                                    if (array_key_exists($fid, $postedValues)) {
                                        $val = $postedValues[$fid];
                                    } elseif (array_key_exists($fid, $savedValues)) {
                                        $val = $savedValues[$fid];
                                    } else {
                                        $val = $f['default_value'] ?? '';
                                    }
                                    $fileRow = $savedFiles[$fid] ?? null;
                                ?>

                                <?php if ($ftype === 'heading'): ?>
                                    <h3 class="rendered-heading"><?= htmlspecialchars($f['field_label']) ?></h3>

                                <?php elseif ($ftype === 'instructions'): ?>
                                    <div class="rendered-subheading">
                                        <i class="bi bi-info-circle me-1 text-primary"></i>
                                        <?= nl2br(htmlspecialchars($f['field_label'])) ?>
                                    </div>

                                <?php elseif ($ftype === 'richtext'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <textarea class="form-control tinymce-editor <?= $isRequired ? 'rich-required' : '' ?>"
                                                  name="data[<?= $fid ?>]"
                                                  rows="8"><?= htmlspecialchars((string)$val) ?></textarea>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'textarea'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="field_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <textarea class="form-control"
                                                  id="field_<?= $fid ?>"
                                                  name="data[<?= $fid ?>]"
                                                  rows="5"
                                                  placeholder="<?= htmlspecialchars($f['placeholder'] ?? '') ?>"
                                                  <?= $isRequired ? 'data-required="1" required' : '' ?>><?= htmlspecialchars((string)$val) ?></textarea>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif (in_array($ftype, ['text', 'number', 'email', 'date'], true)): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="field_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <input type="<?= htmlspecialchars($ftype) ?>"
                                               <?= $ftype === 'number' ? 'step="any"' : '' ?>
                                               class="form-control"
                                               id="field_<?= $fid ?>"
                                               name="data[<?= $fid ?>]"
                                               value="<?= htmlspecialchars((string)$val) ?>"
                                               placeholder="<?= htmlspecialchars($f['placeholder'] ?? '') ?>"
                                               <?= $isRequired ? 'data-required="1" required' : '' ?>>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'select'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="field_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <select class="form-select"
                                                id="field_<?= $fid ?>"
                                                name="data[<?= $fid ?>]"
                                                <?= $isRequired ? 'data-required="1" required' : '' ?>>
                                            <option value=""><?= htmlspecialchars($f['placeholder'] ?: '-- Select an option --') ?></option>
                                            <?php foreach ($opts as $opt): ?>
                                                <option value="<?= htmlspecialchars($opt) ?>" <?= ((string)$val === $opt) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($opt) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'radio'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark d-block">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <div class="p-3 bg-light rounded border">
                                            <?php foreach ($opts as $oIdx => $opt): ?>
                                                <div class="form-check <?= $oIdx < count($opts) - 1 ? 'mb-2' : '' ?>">
                                                    <input class="form-check-input"
                                                           type="radio"
                                                           name="data[<?= $fid ?>]"
                                                           id="radio_<?= $fid ?>_<?= $oIdx ?>"
                                                           value="<?= htmlspecialchars($opt) ?>"
                                                           <?= ((string)$val === $opt) ? 'checked' : '' ?>
                                                           <?= ($isRequired && $oIdx === 0) ? 'data-required="1" required' : '' ?>>
                                                    <label class="form-check-label" for="radio_<?= $fid ?>_<?= $oIdx ?>">
                                                        <?= htmlspecialchars($opt) ?>
                                                    </label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'checkbox'): ?>
                                    <?php
                                        $checkedArr = json_decode((string)$val, true);
                                        if (!is_array($checkedArr)) {
                                            $checkedArr = trim((string)$val) !== '' ? array_map('trim', explode(',', (string)$val)) : [];
                                        }
                                    ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark d-block">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <div class="p-3 bg-light rounded border <?= $isRequired ? 'checkbox-group-required' : '' ?>">
                                            <?php foreach ($opts as $oIdx => $opt): ?>
                                                <div class="form-check <?= $oIdx < count($opts) - 1 ? 'mb-2' : '' ?>">
                                                    <input class="form-check-input"
                                                           type="checkbox"
                                                           name="data[<?= $fid ?>][]"
                                                           id="chk_<?= $fid ?>_<?= $oIdx ?>"
                                                           value="<?= htmlspecialchars($opt) ?>"
                                                           <?= in_array($opt, $checkedArr, true) ? 'checked' : '' ?>>
                                                    <label class="form-check-label" for="chk_<?= $fid ?>_<?= $oIdx ?>">
                                                        <?= htmlspecialchars($opt) ?>
                                                    </label>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'yes_no'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark d-block">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <div class="d-flex gap-3">
                                            <div class="form-check border rounded px-4 py-2 bg-light">
                                                <input class="form-check-input" type="radio" name="data[<?= $fid ?>]" id="yn_yes_<?= $fid ?>" value="Yes"
                                                       <?= ((string)$val === 'Yes') ? 'checked' : '' ?>
                                                       <?= $isRequired ? 'data-required="1" required' : '' ?>>
                                                <label class="form-check-label fw-semibold" for="yn_yes_<?= $fid ?>">Yes</label>
                                            </div>
                                            <div class="form-check border rounded px-4 py-2 bg-light">
                                                <input class="form-check-input" type="radio" name="data[<?= $fid ?>]" id="yn_no_<?= $fid ?>" value="No"
                                                       <?= ((string)$val === 'No') ? 'checked' : '' ?>>
                                                <label class="form-check-label fw-semibold" for="yn_no_<?= $fid ?>">No</label>
                                            </div>
                                        </div>
                                        <?php if (!empty($f['help_text'])): ?>
                                            <div class="form-text text-muted"><?= htmlspecialchars($f['help_text']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                <?php elseif ($ftype === 'file'): ?>
                                    <div class="mb-4">
                                        <label class="form-label fw-semibold text-dark" for="file_<?= $fid ?>">
                                            <?= htmlspecialchars($f['field_label']) ?>
                                            <?php if ($isRequired && !$fileRow): ?><span class="text-danger">*</span><?php endif; ?>
                                        </label>
                                        <input type="file"
                                               class="form-control"
                                               id="file_<?= $fid ?>"
                                               name="file_<?= $fid ?>"
                                               <?= ($isRequired && !$fileRow) ? 'data-required="1" required' : '' ?>>
                                        <div class="form-text text-muted">
                                            Allowed: <?= implode(', ', ALLOWED_UPLOAD_EXTENSIONS) ?> (Max 10 MB)
                                            <?php if (!empty($f['help_text'])): ?>
                                                &bull; <?= htmlspecialchars($f['help_text']) ?>
                                            <?php endif; ?>
                                        </div>

                                        <?php if ($fileRow): ?>
                                            <div class="mt-2 p-2 px-3 bg-light border rounded d-flex flex-wrap justify-content-between align-items-center gap-2">
                                                <div class="small">
                                                    <i class="bi bi-file-earmark-check-fill text-success me-1"></i>
                                                    Uploaded:
                                                    <a href="<?= base_url('download-file.php?id=' . $fileRow['id']) ?>" class="fw-semibold text-decoration-none">
                                                        <?= htmlspecialchars($fileRow['original_name']) ?>
                                                    </a>
                                                    <span class="text-muted">(<?= format_file_size((int)$fileRow['file_size']) ?>)</span>
                                                </div>
                                                <div class="form-check form-check-inline mb-0">
                                                    <input class="form-check-input" type="checkbox" name="remove_file[<?= $fid ?>]" value="1" id="rem_file_<?= $fid ?>">
                                                    <label class="form-check-label small text-danger" for="rem_file_<?= $fid ?>">Remove file</label>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                            <?php endforeach; ?>

                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-4 border-top mt-4">
                                <a href="<?= base_url('dashboard.php') ?>" class="btn btn-outline-secondary">
                                    Cancel
                                </a>

                                <?php if ($isPreview): ?>
                                    <span class="badge bg-warning text-dark p-2 px-3">
                                        <i class="bi bi-eye me-1"></i>Preview Mode (Buttons disabled)
                                    </span>
                                <?php else: ?>
                                    <div class="d-flex gap-2">
                                        <button type="submit" id="btn-save-draft" class="btn btn-outline-primary px-3 py-2 fw-semibold">
                                            <i class="bi bi-save me-1"></i> Save as Draft
                                        </button>
                                        <button type="submit" id="btn-final-submit" class="btn btn-primary px-4 py-2 fw-semibold shadow-sm">
                                            <i class="bi bi-send-check-fill me-1"></i> Submit Response
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('dynamic-submission-form');
    const modeInput = document.getElementById('submit-mode-input');
    const btnDraft = document.getElementById('btn-save-draft');
    const btnSubmit = document.getElementById('btn-final-submit');

    if (btnDraft && form && modeInput) {
        btnDraft.addEventListener('click', function () {
            modeInput.value = 'draft';
            form.setAttribute('novalidate', 'novalidate');
        });
    }

    if (btnSubmit && form && modeInput) {
        btnSubmit.addEventListener('click', function (e) {
            modeInput.value = 'submit';
            form.removeAttribute('novalidate');

            if (typeof tinymce !== 'undefined') {
                tinymce.triggerSave();
            }

            // Validate required checkbox groups
            const chkGroups = form.querySelectorAll('.checkbox-group-required');
            for (const grp of chkGroups) {
                const checked = grp.querySelectorAll('input[type="checkbox"]:checked');
                if (checked.length === 0) {
                    e.preventDefault();
                    grp.classList.add('border-danger');
                    grp.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (window.showToast) window.showToast('Please select at least one option for required checkbox fields.', 'danger');
                    return;
                } else {
                    grp.classList.remove('border-danger');
                }
            }

            // Validate required rich text areas
            const richFields = form.querySelectorAll('textarea.rich-required');
            for (const rf of richFields) {
                const tmp = document.createElement('div');
                tmp.innerHTML = rf.value || '';
                const text = (tmp.textContent || tmp.innerText || '').trim();
                if (!text) {
                    e.preventDefault();
                    rf.closest('.mb-4')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (window.showToast) window.showToast('Please complete all required Rich Text fields before submitting.', 'danger');
                    return;
                }
            }

            if (form.checkValidity() && !confirm('Submit your final response? Once submitted, editing is locked unless reopened by the Administrator.')) {
                e.preventDefault();
            }
        });
    }
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
