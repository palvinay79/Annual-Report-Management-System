<?php
/**
 * Institutional Approval Workflow & Audit Engine
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$role = $user['role'];
$db = getDb();

$subId = !empty($_GET['sub_id']) ? (int)$_GET['sub_id'] : 0;

// Fetch all submissions for the review table
$submissions = $db->query("
    SELECT s.*, d.name AS dept_name, d.code AS dept_code, u.full_name AS submitter_name,
           (SELECT COUNT(*) FROM research_achievements WHERE submission_id = s.id) AS items_count
    FROM department_submissions s
    JOIN departments d ON s.department_id = d.id
    JOIN users u ON s.submitted_by = u.id
    ORDER BY s.last_updated_at DESC
")->fetchAll();

// If no specific submission chosen, default to the first one if available
if (!$subId && !empty($submissions)) {
    $subId = (int)$submissions[0]['id'];
}

// Fetch active submission details
$activeSub = null;
$achievements = [];
$logs = [];

if ($subId) {
    $stmtSub = $db->prepare("
        SELECT s.*, d.name AS dept_name, d.code AS dept_code, u.full_name AS submitter_name, u.email AS submitter_email
        FROM department_submissions s
        JOIN departments d ON s.department_id = d.id
        JOIN users u ON s.submitted_by = u.id
        WHERE s.id = :id
    ");
    $stmtSub->execute([':id' => $subId]);
    $activeSub = $stmtSub->fetch();

    if ($activeSub) {
        $stmtAch = $db->prepare("SELECT * FROM research_achievements WHERE submission_id = :sub_id ORDER BY category ASC");
        $stmtAch->execute([':sub_id' => $subId]);
        $achievements = $stmtAch->fetchAll();

        $stmtLogs = $db->prepare("
            SELECT l.*, u.full_name AS actor_name
            FROM approval_logs l
            JOIN users u ON l.actor_id = u.id
            WHERE l.submission_id = :sub_id
            ORDER BY l.created_at DESC
        ");
        $stmtLogs->execute([':sub_id' => $subId]);
        $logs = $stmtLogs->fetchAll();
    }
}

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Approval & Governance Workflow</h2>
            <p class="text-muted mb-0">Multi-stage academic verification pipeline: Faculty &rarr; HOD &rarr; CRO &rarr; JDR &rarr; HOA.</p>
        </div>
        <div>
            <span class="badge bg-dark px-3 py-2 fs-7">
                Acting as: <strong class="text-info"><?= $role ?></strong> (<?= htmlspecialchars(ROLE_NAMES[$role] ?? $role) ?>)
            </span>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Submissions Queue Column -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-stack text-primary me-2"></i>Department Dossiers Queue
                    </h6>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($submissions as $s): ?>
                        <?php $isActive = ((int)$s['id'] === $subId); ?>
                        <a href="<?= base_url('approvals.php?sub_id=' . $s['id']) ?>" 
                           class="list-group-item list-group-item-action p-3 <?= $isActive ? 'active bg-primary border-primary' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="badge <?= $isActive ? 'bg-white text-primary' : 'bg-dark' ?>">
                                    <?= htmlspecialchars($s['dept_code']) ?>
                                </span>
                                <small class="<?= $isActive ? 'text-white-50' : 'text-muted' ?>">
                                    <?= (int)$s['items_count'] ?> items
                                </small>
                            </div>
                            <h6 class="fw-bold mb-1 <?= $isActive ? 'text-white' : 'text-dark' ?>">
                                <?= htmlspecialchars($s['dept_name']) ?>
                            </h6>
                            <div class="mt-2">
                                <?= render_status_badge($s['status']) ?>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Submission Detail & Verification Action Column -->
        <div class="col-lg-8">
            <?php if ($activeSub): ?>
                <div class="card border-0 shadow-sm rounded-3 mb-4">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div>
                            <span class="badge bg-primary me-2"><?= htmlspecialchars($activeSub['dept_code']) ?></span>
                            <strong class="fs-5"><?= htmlspecialchars($activeSub['dept_name']) ?> Dossier</strong>
                        </div>
                        <div>
                            <?= render_status_badge($activeSub['status']) ?>
                        </div>
                    </div>
                    <div class="card-body p-4">
                        <!-- Overview narrative -->
                        <div class="p-3 bg-light rounded-3 mb-4 border">
                            <h6 class="fw-bold text-dark mb-1">Departmental Research Narrative:</h6>
                            <p class="text-secondary mb-0"><?= nl2br(htmlspecialchars($activeSub['overview_text'] ?? 'No narrative submitted.')) ?></p>
                        </div>

                        <!-- Included Research Outputs -->
                        <h6 class="fw-bold text-dark mb-3">
                            <i class="bi bi-journal-check text-primary me-2"></i>Submitted Academic Achievements (<?= count($achievements) ?> items)
                        </h6>
                        <div class="table-responsive mb-4">
                            <table class="table table-bordered table-sm align-middle fs-8">
                                <thead class="table-light">
                                    <tr>
                                        <th>Category</th>
                                        <th>Title & Lead Faculty</th>
                                        <th>Agency / Journal</th>
                                        <th>Impact / Amount</th>
                                        <th>Identifier</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($achievements as $ach): ?>
                                        <tr>
                                            <td><?= render_category_badge($ach['category']) ?></td>
                                            <td>
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($ach['title']) ?></div>
                                                <div class="text-muted"><?= htmlspecialchars($ach['faculty_name']) ?></div>
                                            </td>
                                            <td><?= htmlspecialchars($ach['publisher_or_agency'] ?? '—') ?></td>
                                            <td>
                                                <?php if ($ach['category'] === 'research_grant'): ?>
                                                    <span class="text-success fw-bold"><?= format_currency($ach['impact_factor_or_amount']) ?></span>
                                                <?php elseif ($ach['impact_factor_or_amount']): ?>
                                                    IF: <?= htmlspecialchars($ach['impact_factor_or_amount']) ?>
                                                <?php else: ?>
                                                    —
                                                <?php endif; ?>
                                            </td>
                                            <td><code><?= htmlspecialchars($ach['identifier_doi_isbn'] ?? '—') ?></code></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <!-- Action Approval Box -->
                        <div class="p-4 bg-primary bg-opacity-10 border border-primary border-opacity-25 rounded-3 mb-4">
                            <h5 class="fw-bold text-dark mb-2"><i class="bi bi-check2-circle text-primary me-2"></i>Executive Approval Action</h5>
                            <p class="text-secondary small mb-3">
                                Select an endorsement action below with review comments. Each action is recorded into the institutional audit log.
                            </p>

                            <form action="<?= base_url('api/update-status.php') ?>" method="POST">
                                <input type="hidden" name="submission_id" value="<?= $activeSub['id'] ?>">

                                <div class="mb-3">
                                    <label class="form-label fw-semibold text-dark small">Reviewer Remarks / Audit Notes</label>
                                    <textarea class="form-control" name="remarks" rows="2" placeholder="e.g. Verified Scopus indexing and external funding letter. Endorsed for institutional report."></textarea>
                                </div>

                                <div class="d-flex flex-wrap gap-2">
                                    <?php if (in_array($role, [ROLE_HOD, ROLE_JDR, ROLE_HOA], true)): ?>
                                        <button type="submit" name="action" value="hod_endorse" class="btn btn-outline-primary btn-sm fw-semibold">
                                            <i class="bi bi-check2 me-1"></i> Endorse as HOD
                                        </button>
                                    <?php endif; ?>

                                    <?php if (in_array($role, [ROLE_CRO, ROLE_JDR, ROLE_HOA], true)): ?>
                                        <button type="submit" name="action" value="cro_verify" class="btn btn-warning btn-sm text-dark fw-semibold">
                                            <i class="bi bi-shield-check me-1"></i> Verify as CRO (Auditor)
                                        </button>
                                    <?php endif; ?>

                                    <?php if (in_array($role, [ROLE_JDR, ROLE_HOA], true)): ?>
                                        <button type="submit" name="action" value="jdr_approve" class="btn btn-success btn-sm fw-semibold">
                                            <i class="bi bi-patch-check-fill me-1"></i> Approve as JDR (Joint Director)
                                        </button>
                                    <?php endif; ?>

                                    <?php if ($role === ROLE_HOA): ?>
                                        <button type="submit" name="action" value="hoa_publish" class="btn btn-dark btn-sm fw-semibold">
                                            <i class="bi bi-printer-fill me-1"></i> Publish & Archive (HOA)
                                        </button>
                                    <?php endif; ?>

                                    <button type="submit" name="action" value="request_revision" class="btn btn-outline-danger btn-sm ms-auto">
                                        <i class="bi bi-arrow-repeat me-1"></i> Request Revision
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- Audit History for this submission -->
                        <h6 class="fw-bold text-dark mb-3"><i class="bi bi-clock-history me-2"></i>Dossier Verification Trail</h6>
                        <div class="workflow-timeline">
                            <?php foreach ($logs as $l): ?>
                                <div class="timeline-step">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="badge bg-primary-subtle text-primary border border-primary border-opacity-25 fs-8">
                                            <?= htmlspecialchars($l['role_at_action']) ?> &bull; <?= htmlspecialchars($l['action']) ?>
                                        </span>
                                        <small class="text-muted"><?= format_date($l['created_at']) ?></small>
                                    </div>
                                    <div class="fw-semibold text-dark fs-7 mt-1"><?= htmlspecialchars($l['actor_name']) ?></div>
                                    <div class="text-muted fs-8"><?= htmlspecialchars($l['remarks']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="alert alert-info">No submission selected. Please select a department from the queue.</div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
