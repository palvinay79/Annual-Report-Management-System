<?php
/**
 * Department Dossiers & Submissions Overview
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$db = getDb();

$reportId = !empty($_GET['report_id']) ? (int)$_GET['report_id'] : 1;

// Fetch all active departments along with their submission status for this report
$departments = $db->query("
    SELECT d.*, 
           u.full_name AS hod_name,
           s.id AS submission_id,
           s.status AS submission_status,
           s.overview_text,
           s.last_updated_at,
           (SELECT COUNT(*) FROM research_achievements WHERE department_id = d.id) AS achievement_count,
           (SELECT SUM(impact_factor_or_amount) FROM research_achievements WHERE department_id = d.id AND category = 'research_grant') AS grant_total
    FROM departments d
    LEFT JOIN users u ON d.hod_user_id = u.id
    LEFT JOIN department_submissions s ON s.department_id = d.id AND s.report_id = {$reportId}
    WHERE d.is_active = 1
    ORDER BY d.name ASC
")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Departmental Submissions & Dossiers</h2>
            <p class="text-muted mb-0">Track department readiness, review achievements, and audit submissions for the 2024–2025 Annual Report.</p>
        </div>
        <div>
            <a href="<?= base_url('approvals.php') ?>" class="btn btn-outline-primary">
                <i class="bi bi-shield-check me-1"></i> Open Approval Matrix
            </a>
        </div>
    </div>

    <div class="row g-4">
        <?php foreach ($departments as $dept): ?>
            <?php 
                $subStatus = $dept['submission_status'] ?? STATUS_DRAFT; 
            ?>
            <div class="col-md-6 col-xl-6">
                <div class="card border-0 shadow-sm rounded-3 h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center">
                            <span class="badge bg-primary fs-7 me-2 font-monospace"><?= htmlspecialchars($dept['code']) ?></span>
                            <h5 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($dept['name']) ?></h5>
                        </div>
                        <?= render_status_badge($subStatus) ?>
                    </div>
                    <div class="card-body p-4">
                        <div class="d-flex justify-content-between align-items-center mb-3 text-muted fs-8">
                            <div><i class="bi bi-person-fill text-secondary me-1"></i>Head of Department: <strong><?= htmlspecialchars($dept['hod_name'] ?? 'Unassigned') ?></strong></div>
                            <div><i class="bi bi-envelope text-secondary me-1"></i><?= htmlspecialchars($dept['contact_email'] ?? '—') ?></div>
                        </div>

                        <?php if ($dept['overview_text']): ?>
                            <div class="p-3 bg-light rounded-3 mb-3 border">
                                <div class="text-uppercase text-secondary fw-semibold fs-9 mb-1">Department Executive Overview</div>
                                <div class="text-dark fs-7 fst-italic">"<?= htmlspecialchars($dept['overview_text']) ?>"</div>
                            </div>
                        <?php endif; ?>

                        <div class="row g-2 mb-3 text-center">
                            <div class="col-6">
                                <div class="p-2 border rounded bg-light">
                                    <div class="fs-4 fw-bold text-primary"><?= (int)$dept['achievement_count'] ?></div>
                                    <div class="text-muted fs-8">Research Outputs</div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-2 border rounded bg-light">
                                    <div class="fs-5 fw-bold text-success"><?= format_currency($dept['grant_total']) ?></div>
                                    <div class="text-muted fs-8">Sponsored Funding</div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-between align-items-center pt-3 border-top mt-auto">
                            <span class="text-muted fs-8">
                                <i class="bi bi-clock me-1"></i>Updated: <?= format_date($dept['last_updated_at'] ?? date('Y-m-d')) ?>
                            </span>
                            <div class="d-flex gap-2">
                                <a href="<?= base_url('research-achievements.php?dept=' . $dept['id']) ?>" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-list-check me-1"></i> Items
                                </a>
                                <?php if ($dept['submission_id']): ?>
                                    <a href="<?= base_url('approvals.php?sub_id=' . $dept['submission_id']) ?>" class="btn btn-sm btn-primary">
                                        <i class="bi bi-eye me-1"></i> Audit & Approve
                                    </a>
                                <?php else: ?>
                                    <span class="badge bg-secondary-subtle text-muted p-2">Pending Initial Submission</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
