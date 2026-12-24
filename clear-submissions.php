<?php
/**
 * TEMPORARY TESTING TOOL: Clear Form Submissions (Admin Only)
 * Deletes submitted form records, responses, and attachment files so Nodal Officers
 * can submit fresh test entries on their assigned modules.
 * Users, departments, modules, form definitions, assignments, and annual years remain untouched.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_admin();
$db = getDb();
$csrfToken = get_csrf_token();

/**
 * Safely deletes physical uploaded files inside BASE_PATH/uploads/ only.
 */
function delete_submission_files_safely(array $filePaths): int {
    $uploadsRoot = realpath(BASE_PATH . '/uploads');
    if ($uploadsRoot === false) {
        return 0;
    }
    $prefix = rtrim($uploadsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $deleted = 0;

    foreach ($filePaths as $relOrAbs) {
        $raw = trim((string)$relOrAbs);
        if ($raw === '') {
            continue;
        }
        $candidate = (strpos($raw, '/') === 0 || preg_match('/^[A-Za-z]:\\\\/', $raw))
            ? $raw
            : (BASE_PATH . '/' . ltrim($raw, '/'));
        $real = realpath($candidate);
        if ($real !== false && strpos($real, $prefix) === 0 && is_file($real)) {
            if (basename($real) !== '.htaccess' && @unlink($real)) {
                $deleted++;
            }
        }
    }
    return $deleted;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('clear-submissions.php?error=' . urlencode('Security token expired. Please refresh and try again.'));
    }

    $action = trim((string)$_POST['action']);

    try {
        if ($action === 'clear_all') {
            $filePaths = $db->query("SELECT file_path FROM form_submission_files")->fetchAll(PDO::FETCH_COLUMN);

            $db->beginTransaction();
            $subCount = (int)$db->query("SELECT COUNT(*) FROM form_submissions")->fetchColumn();
            $db->exec("DELETE FROM form_submission_files");
            $db->exec("DELETE FROM form_submission_values");
            $db->exec("DELETE FROM form_submissions");

            // Also reset legacy module_submissions if present (non-fatal)
            try {
                $db->exec("DELETE FROM module_submissions");
            } catch (Throwable $e) {
                // ignore if table absent
            }

            // Reset Admin unseen submission markers so new test submissions notify Admin again
            $db->exec("DELETE FROM app_settings WHERE setting_key LIKE 'admin_seen_submissions_u%'");
            $db->commit();

            $removedFiles = delete_submission_files_safely($filePaths);

            $msg = "Cleared {$subCount} form submission(s)" . ($removedFiles > 0 ? " and {$removedFiles} uploaded file(s)" : "") . ". Nodal Officers can now submit fresh forms on their assigned modules.";
            redirect('clear-submissions.php?msg=' . urlencode($msg));
        }

        if ($action === 'clear_filtered') {
            $yearId   = !empty($_POST['year_id']) ? (int)$_POST['year_id'] : 0;
            $moduleId = !empty($_POST['module_id']) ? (int)$_POST['module_id'] : 0;

            if ($yearId <= 0 && $moduleId <= 0) {
                redirect('clear-submissions.php?error=' . urlencode('Please select a specific reporting year or module to clear, or use "Clear All Submissions".'));
            }

            $where = [];
            $params = [];
            if ($yearId > 0) {
                $where[] = 'annual_year_id = :yid';
                $params[':yid'] = $yearId;
            }
            if ($moduleId > 0) {
                $where[] = 'module_id = :mid';
                $params[':mid'] = $moduleId;
            }
            $whereSql = implode(' AND ', $where);

            $stmtIds = $db->prepare("SELECT id FROM form_submissions WHERE {$whereSql}");
            $stmtIds->execute($params);
            $subIds = array_map('intval', $stmtIds->fetchAll(PDO::FETCH_COLUMN));

            if (empty($subIds)) {
                redirect('clear-submissions.php?msg=' . urlencode('No matching submissions were found to clear.'));
            }

            $placeholders = implode(',', array_fill(0, count($subIds), '?'));

            $stmtFiles = $db->prepare("SELECT file_path FROM form_submission_files WHERE submission_id IN ({$placeholders})");
            $stmtFiles->execute($subIds);
            $filePaths = $stmtFiles->fetchAll(PDO::FETCH_COLUMN);

            $db->beginTransaction();
            $db->prepare("DELETE FROM form_submission_files WHERE submission_id IN ({$placeholders})")->execute($subIds);
            $db->prepare("DELETE FROM form_submission_values WHERE submission_id IN ({$placeholders})")->execute($subIds);
            $db->prepare("DELETE FROM form_submissions WHERE id IN ({$placeholders})")->execute($subIds);
            $db->exec("DELETE FROM app_settings WHERE setting_key LIKE 'admin_seen_submissions_u%'");
            $db->commit();

            $removedFiles = delete_submission_files_safely($filePaths);
            $cnt = count($subIds);
            $msg = "Cleared {$cnt} matching form submission(s)" . ($removedFiles > 0 ? " and {$removedFiles} uploaded file(s)" : "") . ". Nodal Officers can now submit again.";
            redirect('clear-submissions.php?msg=' . urlencode($msg));
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        redirect('clear-submissions.php?error=' . urlencode('Failed to clear submissions: ' . $e->getMessage()));
    }
}

// Summary counts
$totalSubs   = (int)$db->query("SELECT COUNT(*) FROM form_submissions")->fetchColumn();
$totalValues = (int)$db->query("SELECT COUNT(*) FROM form_submission_values")->fetchColumn();
$totalFiles  = (int)$db->query("SELECT COUNT(*) FROM form_submission_files")->fetchColumn();

$yearStats = $db->query("
    SELECT ay.id, ay.year_label, ay.is_current, COUNT(s.id) AS sub_count
    FROM annual_years ay
    LEFT JOIN form_submissions s ON s.annual_year_id = ay.id
    GROUP BY ay.id, ay.year_label, ay.is_current
    ORDER BY ay.is_current DESC, ay.year_label DESC
")->fetchAll();

$allYears   = get_all_annual_years(false);
$allModules = get_modules_with_parent(false);

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <h2 class="fw-bold mb-0">Clear Form Submissions</h2>
                <span class="badge bg-warning text-dark border border-warning-subtle">Temporary Tool</span>
            </div>
            <p class="text-muted mb-0">Reset submitted test data so Nodal Officers can submit fresh forms on their assigned modules.</p>
        </div>
        <a href="<?= base_url('module-submissions.php') ?>" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Back to Form Submissions
        </a>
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

    <div class="alert alert-warning border-warning-subtle d-flex align-items-start gap-3 shadow-sm mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-4 text-warning-emphasis flex-shrink-0 mt-1"></i>
        <div>
            <div class="fw-bold text-dark">Temporary Testing Utility</div>
            <div class="small text-dark opacity-75">
                Clearing submissions permanently removes form entries, saved responses, and uploaded submission files.
                <strong>Users, departments, modules &amp; sub-modules, serial order, form builders, assignments, and annual years are kept untouched.</strong>
                After clearing, Nodal Officers can immediately submit fresh entries on their assigned modules.
            </div>
        </div>
    </div>

    <!-- Live Counters -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small fw-semibold">Form Submissions</div>
                        <div class="fs-3 fw-bold text-dark"><?= $totalSubs ?></div>
                    </div>
                    <span class="rounded bg-danger bg-opacity-10 text-danger p-3 fs-4 lh-1">
                        <i class="bi bi-inbox-fill"></i>
                    </span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small fw-semibold">Saved Field Responses</div>
                        <div class="fs-3 fw-bold text-dark"><?= $totalValues ?></div>
                    </div>
                    <span class="rounded bg-primary bg-opacity-10 text-primary p-3 fs-4 lh-1">
                        <i class="bi bi-card-text"></i>
                    </span>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex align-items-center justify-content-between">
                    <div>
                        <div class="text-muted small fw-semibold">Uploaded Attachments</div>
                        <div class="fs-3 fw-bold text-dark"><?= $totalFiles ?></div>
                    </div>
                    <span class="rounded bg-info bg-opacity-10 text-info p-3 fs-4 lh-1">
                        <i class="bi bi-paperclip"></i>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <!-- Clear ALL Submissions -->
        <div class="col-lg-6">
            <div class="card border-danger border-opacity-25 shadow-sm rounded-3 h-100">
                <div class="card-header bg-danger bg-opacity-10 py-3">
                    <h5 class="fw-bold text-danger mb-0">
                        <i class="bi bi-trash3-fill me-2"></i>Clear All Form Submissions
                    </h5>
                </div>
                <div class="card-body p-4 d-flex flex-column">
                    <p class="text-muted mb-3">
                        Removes all <strong><?= $totalSubs ?></strong> submission(s) (drafts, in-review, returned, and approved) across every module and reporting year.
                    </p>
                    <?php if (!empty($yearStats)): ?>
                        <div class="table-responsive mb-4">
                            <table class="table table-sm table-bordered align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Reporting Year</th>
                                        <th class="text-end">Submissions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($yearStats as $ys): ?>
                                        <tr>
                                            <td>
                                                <?= htmlspecialchars($ys['year_label']) ?>
                                                <?php if ((int)$ys['is_current'] === 1): ?>
                                                    <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 ms-1 fs-9">Current</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end fw-semibold"><?= (int)$ys['sub_count'] ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <div class="mt-auto">
                        <button type="button"
                                class="btn btn-danger fw-semibold w-100"
                                data-bs-toggle="modal"
                                data-bs-target="#confirmClearAllModal"
                                <?= $totalSubs === 0 ? 'disabled' : '' ?>>
                            <i class="bi bi-trash3-fill me-1"></i>
                            <?= $totalSubs === 0 ? 'No Submissions to Clear' : 'Clear All Form Submissions (' . $totalSubs . ')' ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Clear Selected Year / Module Only -->
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="fw-bold text-dark mb-0">
                        <i class="bi bi-funnel-fill text-secondary me-2"></i>Clear Specific Year or Module
                    </h5>
                </div>
                <form action="<?= base_url('clear-submissions.php') ?>" method="POST" id="clearFilteredForm" class="card-body p-4 d-flex flex-column">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="clear_filtered">

                    <p class="text-muted small mb-3">
                        Optionally clear submissions for just one reporting year and/or one module or sub-module.
                    </p>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Reporting Year</label>
                        <select class="form-select" name="year_id" id="filterClearYear">
                            <option value="0">All Reporting Years</option>
                            <?php foreach ($allYears as $ay): ?>
                                <option value="<?= (int)$ay['id'] ?>">
                                    <?= htmlspecialchars($ay['year_label']) ?><?= ((int)$ay['is_current'] === 1) ? ' (Current)' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-semibold">Module / Sub-Module</label>
                        <select class="form-select" name="module_id" id="filterClearModule">
                            <option value="0">All Modules</option>
                            <?php foreach ($allModules as $am): ?>
                                <option value="<?= (int)$am['id'] ?>">
                                    <?= !empty($am['parent_module_name']) ? '&#8627; ' . htmlspecialchars($am['name']) . ' (' . htmlspecialchars($am['parent_module_name']) . ')' : htmlspecialchars($am['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mt-auto">
                        <button type="button"
                                class="btn btn-outline-danger fw-semibold w-100"
                                id="btnOpenClearFilteredModal"
                                <?= $totalSubs === 0 ? 'disabled' : '' ?>>
                            <i class="bi bi-eraser-fill me-1"></i>Clear Selected Submissions
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Confirm Clear All Modal -->
<div class="modal fade" id="confirmClearAllModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('clear-submissions.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="clear_all">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Clear All Submissions</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-2">Are you sure you want to permanently delete all <strong><?= $totalSubs ?></strong> form submission(s), saved responses, and uploaded submission files?</p>
                <p class="text-muted small mb-0">Once cleared, Nodal Officers will be able to submit fresh forms again on all of their assigned modules. Modules, forms, departments, and users will remain intact.</p>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger fw-semibold">
                    <i class="bi bi-trash3-fill me-1"></i>Yes, Clear All
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Confirm Clear Filtered Modal -->
<div class="modal fade" id="confirmClearFilteredModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Confirm Clear Selected</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-2" id="confirmClearFilteredText">Clear matching submissions?</p>
                <p class="text-muted small mb-0">This action cannot be undone. Affected Nodal Officers will be able to submit fresh forms again.</p>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger fw-semibold" id="btnConfirmClearFilteredSubmit">
                    <i class="bi bi-eraser-fill me-1"></i>Yes, Clear Selected
                </button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const filteredForm = document.getElementById('clearFilteredForm');
    const openBtn = document.getElementById('btnOpenClearFilteredModal');
    const confirmModalEl = document.getElementById('confirmClearFilteredModal');
    const confirmSubmitBtn = document.getElementById('btnConfirmClearFilteredSubmit');
    const confirmText = document.getElementById('confirmClearFilteredText');

    openBtn?.addEventListener('click', function () {
        const yrSel = document.getElementById('filterClearYear');
        const modSel = document.getElementById('filterClearModule');
        const yrId = parseInt(yrSel.value || '0', 10);
        const modId = parseInt(modSel.value || '0', 10);

        if (yrId <= 0 && modId <= 0) {
            confirmText.textContent = 'Please select a specific reporting year or module first, or use "Clear All Form Submissions" on the left.';
            confirmSubmitBtn.disabled = true;
        } else {
            const yrLabel = yrSel.options[yrSel.selectedIndex].text.trim();
            const modLabel = modSel.options[modSel.selectedIndex].text.trim();
            confirmText.textContent = 'Delete all submissions matching Year: "' + yrLabel + '" and Module: "' + modLabel + '"?';
            confirmSubmitBtn.disabled = false;
        }
        bootstrap.Modal.getOrCreateInstance(confirmModalEl).show();
    });

    confirmSubmitBtn?.addEventListener('click', function () {
        if (filteredForm) {
            filteredForm.submit();
        }
    });
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
