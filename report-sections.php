<?php
/**
 * Dynamic Report Sections & WYSIWYG Content Editor
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$db = getDb();

$reportId = !empty($_GET['report_id']) ? (int)$_GET['report_id'] : 1;
$activeSectionId = !empty($_GET['section_id']) ? (int)$_GET['section_id'] : null;

// Handle adding a new section
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_section') {
    require_role([ROLE_JDR, ROLE_HOA]);
    
    $secNum = trim($_POST['section_number'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $role = trim($_POST['assigned_role'] ?? 'ALL');
    $order = (int)($_POST['order_index'] ?? 1);

    if (!empty($secNum) && !empty($title)) {
        $stmt = $db->prepare("
            INSERT INTO report_sections (report_id, section_number, title, description, assigned_role, order_index)
            VALUES (:rep_id, :sec_num, :title, :desc, :role, :order)
        ");
        $stmt->execute([
            ':rep_id' => $reportId,
            ':sec_num' => $secNum,
            ':title' => $title,
            ':desc' => $desc,
            ':role' => $role,
            ':order' => $order
        ]);
        redirect("report-sections.php?report_id={$reportId}&msg=Section+added+successfully");
    }
}

// Fetch all sections for report
$stmtSec = $db->prepare("
    SELECT s.*, 
           (SELECT COUNT(*) FROM section_contents WHERE section_id = s.id) AS has_content
    FROM report_sections s
    WHERE s.report_id = :rep_id
    ORDER BY s.order_index ASC, s.section_number ASC
");
$stmtSec->execute([':rep_id' => $reportId]);
$sections = $stmtSec->fetchAll();

// If no section chosen, default to the first one
if (!$activeSectionId && !empty($sections)) {
    $activeSectionId = (int)$sections[0]['id'];
}

// Fetch active section and its existing HTML content
$activeSection = null;
$sectionContent = '';
if ($activeSectionId) {
    $stmtAct = $db->prepare("SELECT * FROM report_sections WHERE id = :id");
    $stmtAct->execute([':id' => $activeSectionId]);
    $activeSection = $stmtAct->fetch();

    $stmtCont = $db->prepare("SELECT content_html FROM section_contents WHERE section_id = :id LIMIT 1");
    $stmtCont->execute([':id' => $activeSectionId]);
    $sectionContent = $stmtCont->fetchColumn() ?: '';
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Dynamic Report Sections</h2>
            <p class="text-muted mb-0">Define report outline structure and compose narrative content with rich text.</p>
        </div>
        <div class="d-flex gap-2">
            <?php if (in_array($user['role'], [ROLE_JDR, ROLE_HOA], true)): ?>
                <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addSectionModal">
                    <i class="bi bi-plus-lg me-1"></i> Add Section
                </button>
            <?php endif; ?>
            <a href="<?= base_url('report-preview.php?report_id=' . $reportId) ?>" class="btn btn-primary">
                <i class="bi bi-eye me-1"></i> Full Compilation Preview
            </a>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Sections Navigation List -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-list-columns-reverse text-primary me-2"></i>Report Outline Structure
                    </h6>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($sections as $sec): ?>
                        <?php $isActive = ((int)$sec['id'] === $activeSectionId); ?>
                        <a href="<?= base_url('report-sections.php?report_id=' . $reportId . '&section_id=' . $sec['id']) ?>" 
                           class="list-group-item list-group-item-action p-3 <?= $isActive ? 'active bg-primary border-primary' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="badge <?= $isActive ? 'bg-white text-primary' : 'bg-secondary' ?> fw-bold font-monospace">
                                    § <?= htmlspecialchars($sec['section_number']) ?>
                                </span>
                                <span class="badge <?= $isActive ? 'bg-dark text-white' : 'bg-light text-secondary border' ?>">
                                    Role: <?= htmlspecialchars($sec['assigned_role']) ?>
                                </span>
                            </div>
                            <h6 class="fw-bold mb-1 <?= $isActive ? 'text-white' : 'text-dark' ?>">
                                <?= htmlspecialchars($sec['title']) ?>
                            </h6>
                            <p class="small mb-1 <?= $isActive ? 'text-white-50' : 'text-muted' ?>">
                                <?= htmlspecialchars($sec['description'] ?? 'No description') ?>
                            </p>
                            <?php if ($sec['has_content']): ?>
                                <span class="badge bg-success-subtle text-success border border-success border-opacity-25 fs-9">
                                    <i class="bi bi-check-all me-1"></i>Drafted
                                </span>
                            <?php else: ?>
                                <span class="badge bg-warning-subtle text-warning border border-warning border-opacity-25 fs-9">
                                    <i class="bi bi-pencil me-1"></i>Pending Content
                                </span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Section Editor (TinyMCE) -->
        <div class="col-lg-8">
            <?php if ($activeSection): ?>
                <div class="card border-0 shadow-sm rounded-3">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div>
                            <span class="badge bg-primary me-2 font-monospace">Section <?= htmlspecialchars($activeSection['section_number']) ?></span>
                            <strong class="fs-6"><?= htmlspecialchars($activeSection['title']) ?></strong>
                        </div>
                        <span class="badge bg-light text-secondary border">Role: <?= htmlspecialchars($activeSection['assigned_role']) ?></span>
                    </div>
                    <div class="card-body p-4">
                        <form action="<?= base_url('api/save-section.php') ?>" method="POST">
                            <input type="hidden" name="section_id" value="<?= $activeSection['id'] ?>">

                            <div class="mb-3">
                                <label class="form-label fw-semibold text-secondary">Narrative & Synthesis (Rich Text)</label>
                                <textarea name="content_html" class="form-control tinymce-editor" rows="14">
                                    <?php if (!empty($sectionContent)): ?>
                                        <?= htmlspecialchars($sectionContent) ?>
                                    <?php else: ?>
                                        <p>Insert institutional narrative, leadership statements, policy directives, or academic summaries for this chapter...</p>
                                    <?php endif; ?>
                                </textarea>
                            </div>

                            <div class="d-flex justify-content-between align-items-center pt-3 border-top">
                                <span class="text-muted small"><i class="bi bi-info-circle me-1"></i>Formatting supports headings, tables, bullet lists, and links.</span>
                                <button type="submit" class="btn btn-primary px-4 fw-semibold shadow-sm">
                                    <i class="bi bi-cloud-arrow-up-fill me-1"></i> Save Section Narrative
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <div class="alert alert-info">No sections defined yet. Click "Add Section" to create one.</div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Modal Add Section -->
<div class="modal fade" id="addSectionModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('report-sections.php?report_id=' . $reportId) ?>" method="POST" class="modal-content">
            <input type="hidden" name="action" value="add_section">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-plus-circle me-2"></i>Add Dynamic Report Section</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Section Number <span class="text-danger">*</span></label>
                    <input type="text" class="form-control font-monospace" name="section_number" placeholder="e.g. 6.0 or 2.1" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Section Title <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="title" placeholder="e.g. Technology Transfer & Commercialization" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Short Description / Guidelines</label>
                    <textarea class="form-control" name="description" rows="2" placeholder="Brief instruction for contributors"></textarea>
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label fw-semibold">Assigned Role</label>
                        <select class="form-select" name="assigned_role">
                            <option value="ALL">ALL (General)</option>
                            <option value="JDR">JDR (Joint Director)</option>
                            <option value="HOA">HOA (Administration)</option>
                            <option value="CRO">CRO (Chief Research Officer)</option>
                            <option value="HOD">HOD (Department Head)</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold">Order Index</label>
                        <input type="number" class="form-control" name="order_index" value="6" min="1">
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Create Section</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
