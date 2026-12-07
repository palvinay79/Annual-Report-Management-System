<?php
/**
 * Annual Reports Management
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$db = getDb();

// Handle new report creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_report') {
    require_role([ROLE_JDR, ROLE_HOA]);
    
    $year = trim($_POST['academic_year'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $theme = trim($_POST['theme'] ?? '');
    $deadline = trim($_POST['submission_deadline'] ?? '');

    if (!empty($year) && !empty($title) && !empty($deadline)) {
        try {
            $stmt = $db->prepare("
                INSERT INTO annual_reports (academic_year, title, theme, submission_deadline, status, created_by)
                VALUES (:year, :title, :theme, :deadline, 'open_for_submissions', :created_by)
            ");
            $stmt->execute([
                ':year' => $year,
                ':title' => $title,
                ':theme' => $theme,
                ':deadline' => $deadline,
                ':created_by' => $user['id']
            ]);
            $reportId = (int)$db->lastInsertId();

            // Populate default dynamic sections
            $sections = [
                ['1.0', 'Executive Summary & Vision', 'Institutional milestones and rector message', 'HOA', 1],
                ['2.0', 'Research & Innovation Output', 'Patents, publications and research grants', 'JDR', 2],
                ['3.0', 'Departmental Academic Progress', 'Department achievements, faculty, and student progress', 'HOD', 3],
                ['4.0', 'Infrastructure & Capital Projects', 'Labs, libraries and infrastructure additions', 'HOA', 4]
            ];
            $stmtSec = $db->prepare("
                INSERT INTO report_sections (report_id, section_number, title, description, assigned_role, order_index)
                VALUES (:rep_id, :sec_num, :title, :desc, :role, :order)
            ");
            foreach ($sections as $s) {
                $stmtSec->execute([
                    ':rep_id' => $reportId,
                    ':sec_num' => $s[0],
                    ':title' => $s[1],
                    ':desc' => $s[2],
                    ':role' => $s[3],
                    ':order' => $s[4]
                ]);
            }

            redirect('annual-reports.php?msg=Annual+Report+cycle+initialized+successfully');
        } catch (Exception $e) {
            $error = "Error creating report: " . $e->getMessage();
        }
    } else {
        $error = "Please fill in all required fields.";
    }
}

// Fetch all reports
$reports = $db->query("
    SELECT r.*, u.full_name AS creator_name,
           (SELECT COUNT(*) FROM report_sections WHERE report_id = r.id) AS section_count,
           (SELECT COUNT(*) FROM department_submissions WHERE report_id = r.id AND status = 'jdr_approved') AS approved_depts
    FROM annual_reports r
    JOIN users u ON r.created_by = u.id
    ORDER BY r.academic_year DESC
")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Annual Institutional Reports</h2>
            <p class="text-muted mb-0">Manage academic year reporting cycles, deadlines, and publishing states.</p>
        </div>
        <?php if (in_array($user['role'], [ROLE_JDR, ROLE_HOA], true)): ?>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createReportModal">
                <i class="bi bi-plus-circle me-1"></i> Initialize New Report Cycle
            </button>
        <?php endif; ?>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <?php foreach ($reports as $rep): ?>
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center">
                            <span class="badge bg-primary fs-7 me-2">AY <?= htmlspecialchars($rep['academic_year']) ?></span>
                            <span class="badge bg-light text-dark border"><?= render_status_badge($rep['status']) ?></span>
                        </div>
                        <small class="text-muted"><i class="bi bi-calendar3 me-1"></i>Due: <?= format_date($rep['submission_deadline']) ?></small>
                    </div>
                    <div class="card-body p-4">
                        <h4 class="fw-bold text-dark mb-2"><?= htmlspecialchars($rep['title']) ?></h4>
                        <?php if ($rep['theme']): ?>
                            <p class="text-secondary fst-italic mb-3">
                                <i class="bi bi-quote"></i><?= htmlspecialchars($rep['theme']) ?>
                            </p>
                        <?php endif; ?>

                        <div class="row g-2 my-3 text-center">
                            <div class="col-6">
                                <div class="p-2 bg-light rounded border">
                                    <div class="fw-bold fs-5 text-primary"><?= $rep['section_count'] ?></div>
                                    <div class="text-muted fs-8">Dynamic Sections</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-2 bg-light rounded border">
                                    <div class="fw-bold fs-5 text-success"><?= $rep['approved_depts'] ?></div>
                                    <div class="text-muted fs-8">Approved Dossiers</div>
                                </div>
                            </div>
                        </div>

                        <div class="text-muted fs-8 mb-4">
                            <span>Created by: <strong><?= htmlspecialchars($rep['creator_name']) ?></strong></span>
                            <span class="ms-2">&bull; Date: <?= format_date($rep['created_at']) ?></span>
                        </div>

                        <div class="d-flex flex-wrap gap-2 pt-2 border-top">
                            <a href="<?= base_url('report-sections.php?report_id=' . $rep['id']) ?>" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-list-nested me-1"></i> Manage Sections
                            </a>
                            <a href="<?= base_url('department-submissions.php?report_id=' . $rep['id']) ?>" class="btn btn-outline-secondary btn-sm">
                                <i class="bi bi-diagram-3 me-1"></i> Submissions
                            </a>
                            <a href="<?= base_url('report-preview.php?report_id=' . $rep['id']) ?>" class="btn btn-primary btn-sm ms-auto">
                                <i class="bi bi-file-earmark-richtext me-1"></i> Assemble & Preview
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Modal Create Report -->
<div class="modal fade" id="createReportModal" tabindex="-1" aria-labelledby="createReportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form action="<?= base_url('annual-reports.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="action" value="create_report">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="createReportModalLabel"><i class="bi bi-plus-circle me-2"></i>Initialize New Annual Report Cycle</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Academic Year <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="academic_year" placeholder="e.g. 2025-2026" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Submission Deadline <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" name="submission_deadline" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold">Report Title <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="title" placeholder="e.g. Annual Institutional Progress & Research Report 2025–2026" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-semibold">Institutional Theme / Motto</label>
                        <input type="text" class="form-control" name="theme" placeholder="e.g. Sustainable Engineering & AI for Human Well-Being">
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Create Report Cycle</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
