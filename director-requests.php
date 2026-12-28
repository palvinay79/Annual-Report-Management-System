<?php
/**
 * Late Submission Approval Requests
 * - Director: Reviews pending requests and can Approve (optionally setting an extended deadline date) or Reject with remarks.
 * - System Admin: Full read-only visibility into all requests and decisions.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_admin_or_director();
$db = getDb();
$currentUser = get_current_user_data();
$isDirector = is_director();
$isAdmin    = is_admin();
$csrfToken  = get_csrf_token();

$statusFilter = trim($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'pending', 'approved', 'rejected'], true)) {
    $statusFilter = 'all';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isDirector) {
        redirect('director-requests.php?error=' . urlencode('Only the Director can approve or reject late submission requests.'));
    }
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        redirect('director-requests.php?error=' . urlencode('Security validation failed. Please refresh and try again.'));
    }

    $action  = trim($_POST['action'] ?? '');
    $reqId   = (int)($_POST['request_id'] ?? 0);
    $remarks = trim($_POST['director_remarks'] ?? '');
    $extDate = trim($_POST['extended_until'] ?? '');
    $now     = date('Y-m-d H:i:s');

    if ($reqId <= 0) {
        redirect('director-requests.php?error=' . urlencode('Invalid request ID.'));
    }

    $stmtChk = $db->prepare("SELECT * FROM late_submission_requests WHERE id = :id LIMIT 1");
    $stmtChk->execute([':id' => $reqId]);
    $reqRow = $stmtChk->fetch();
    if (!$reqRow) {
        redirect('director-requests.php?error=' . urlencode('Late submission request not found.'));
    }

    if ($action === 'approve_request') {
        if ($extDate !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $extDate);
            if (!$dt || $dt->format('Y-m-d') !== $extDate) {
                redirect('director-requests.php?error=' . urlencode('Please enter a valid extended deadline date or leave it blank.'));
            }
        }
        $db->prepare("
            UPDATE late_submission_requests
            SET status = 'approved',
                extended_until = :ext,
                director_id = :did,
                director_remarks = :rem,
                reviewed_at = :rat
            WHERE id = :id
        ")->execute([
            ':ext' => $extDate !== '' ? $extDate : null,
            ':did' => (int)$currentUser['id'],
            ':rem' => $remarks !== '' ? $remarks : null,
            ':rat' => $now,
            ':id'  => $reqId,
        ]);

        // If a submission row exists as returned/draft, ensure is_editable = 1 (also for dept officers if requester is HOD)
        $db->prepare("
            UPDATE form_submissions
            SET is_editable = 1
            WHERE user_id = :uid AND module_id = :mid AND annual_year_id = :yid
              AND status IN ('draft', 'returned_by_hod', 'returned_by_jdr', 'reopened')
        ")->execute([
            ':uid' => (int)$reqRow['user_id'],
            ':mid' => (int)$reqRow['module_id'],
            ':yid' => (int)$reqRow['annual_year_id'],
        ]);

        if (!empty($reqRow['department_id'])) {
            $stmtRole = $db->prepare("SELECT role FROM users WHERE id = :uid LIMIT 1");
            $stmtRole->execute([':uid' => (int)$reqRow['user_id']]);
            if ($stmtRole->fetchColumn() === ROLE_HOD) {
                $db->prepare("
                    UPDATE form_submissions
                    SET is_editable = 1
                    WHERE module_id = :mid AND annual_year_id = :yid
                      AND status IN ('draft', 'returned_by_hod', 'returned_by_jdr', 'reopened')
                      AND user_id IN (SELECT id FROM users WHERE department_id = :did)
                ")->execute([
                    ':mid' => (int)$reqRow['module_id'],
                    ':yid' => (int)$reqRow['annual_year_id'],
                    ':did' => (int)$reqRow['department_id'],
                ]);
            }
        }

        $extraMsg = $extDate !== '' ? (' Extended deadline: ' . format_date($extDate) . '.') : '';
        redirect('director-requests.php?status=' . urlencode($statusFilter) . '&msg=' . urlencode('Request approved! The officer can now edit and submit the module.' . $extraMsg));
    }

    if ($action === 'reject_request') {
        if ($remarks === '') {
            redirect('director-requests.php?error=' . urlencode('Please provide remarks explaining why this request was rejected.'));
        }
        $db->prepare("
            UPDATE late_submission_requests
            SET status = 'rejected',
                director_id = :did,
                director_remarks = :rem,
                reviewed_at = :rat
            WHERE id = :id
        ")->execute([
            ':did' => (int)$currentUser['id'],
            ':rem' => $remarks,
            ':rat' => $now,
            ':id'  => $reqId,
        ]);
        redirect('director-requests.php?status=' . urlencode($statusFilter) . '&msg=' . urlencode('Request rejected. The module remains locked for this officer.'));
    }
}

$countAll      = (int)$db->query("SELECT COUNT(*) FROM late_submission_requests")->fetchColumn();
$countPending  = (int)$db->query("SELECT COUNT(*) FROM late_submission_requests WHERE status = 'pending'")->fetchColumn();
$countApproved = (int)$db->query("SELECT COUNT(*) FROM late_submission_requests WHERE status = 'approved'")->fetchColumn();
$countRejected = (int)$db->query("SELECT COUNT(*) FROM late_submission_requests WHERE status = 'rejected'")->fetchColumn();

$whereSql = ($statusFilter !== 'all') ? "WHERE lsr.status = :st" : "";
$stmt = $db->prepare("
    SELECT lsr.*,
           u.full_name AS user_name, u.email AS user_email, u.role AS user_role,
           d.name AS dept_name,
           m.name AS module_name, pm.name AS parent_module_name,
           ay.year_label AS annual_year_label,
           dir.full_name AS director_name
    FROM late_submission_requests lsr
    JOIN users u ON u.id = lsr.user_id
    LEFT JOIN departments d ON d.id = lsr.department_id
    JOIN modules m ON m.id = lsr.module_id
    LEFT JOIN modules pm ON pm.id = m.parent_id
    LEFT JOIN annual_years ay ON ay.id = lsr.annual_year_id
    LEFT JOIN users dir ON dir.id = lsr.director_id
    {$whereSql}
    ORDER BY
        CASE lsr.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END ASC,
        lsr.created_at DESC
");
if ($statusFilter !== 'all') {
    $stmt->execute([':st' => $statusFilter]);
} else {
    $stmt->execute();
}
$requests = $stmt->fetchAll();
$deadline = get_submission_deadline();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom gap-2">
        <div>
            <h2 class="fw-bold mb-1">Late Submission Approval Requests</h2>
            <p class="text-muted mb-0">
                Review requests from Nodal Officers and HOD / Incharge users who missed the report submission deadline.
                <?php if ($deadline): ?>
                    Current deadline: <strong><?= htmlspecialchars(format_date($deadline)) ?></strong>.
                <?php endif; ?>
            </p>
        </div>
        <div class="d-flex gap-2">
            <?php if ($isAdmin): ?>
                <span class="badge bg-light text-secondary border px-3 py-2 align-self-center">
                    <i class="bi bi-eye me-1"></i>View-Only (Director Approves)
                </span>
            <?php endif; ?>
            <a href="<?= base_url('pending-submissions.php') ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-list-check me-1"></i>Where Pending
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

    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex flex-wrap gap-2 justify-content-between align-items-center">
            <div class="d-flex flex-wrap gap-2">
                <a href="<?= base_url('director-requests.php?status=all') ?>" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-dark' : 'btn-light border' ?>">
                    All <span class="badge bg-secondary ms-1"><?= $countAll ?></span>
                </a>
                <a href="<?= base_url('director-requests.php?status=pending') ?>" class="btn btn-sm <?= $statusFilter === 'pending' ? 'btn-warning' : 'btn-light border' ?>">
                    Pending <span class="badge <?= $countPending > 0 ? 'bg-danger text-white' : 'bg-secondary' ?> ms-1"><?= $countPending ?></span>
                </a>
                <a href="<?= base_url('director-requests.php?status=approved') ?>" class="btn btn-sm <?= $statusFilter === 'approved' ? 'btn-success' : 'btn-light border' ?>">
                    Approved <span class="badge bg-secondary ms-1"><?= $countApproved ?></span>
                </a>
                <a href="<?= base_url('director-requests.php?status=rejected') ?>" class="btn btn-sm <?= $statusFilter === 'rejected' ? 'btn-danger' : 'btn-light border' ?>">
                    Rejected <span class="badge bg-secondary ms-1"><?= $countRejected ?></span>
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>Officer &amp; Dept</th>
                        <th>Module &amp; Year</th>
                        <th style="min-width: 240px;">Reason for Missing Deadline</th>
                        <th>Requested</th>
                        <th>Status &amp; Decision</th>
                        <?php if ($isDirector): ?>
                            <th class="text-end">Action</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr>
                            <td colspan="<?= $isDirector ? 6 : 5 ?>" class="text-center py-5 text-muted">
                                <i class="bi bi-envelope-check fs-1 d-block mb-2 opacity-50"></i>
                                No late submission requests match the selected filter.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($requests as $r): ?>
                            <tr class="<?= $r['status'] === 'pending' ? 'table-warning bg-opacity-25' : '' ?>">
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($r['user_name']) ?></div>
                                    <div class="text-muted fs-9"><?= htmlspecialchars(get_role_label($r['user_role'])) ?> &bull; <?= htmlspecialchars($r['dept_name'] ?: 'Unassigned') ?></div>
                                    <div class="text-muted fs-9"><?= htmlspecialchars($r['user_email']) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($r['parent_module_name'])): ?>
                                        <div class="text-primary fs-9 fw-semibold"><?= htmlspecialchars($r['parent_module_name']) ?></div>
                                    <?php endif; ?>
                                    <div class="fw-semibold text-dark small"><?= htmlspecialchars($r['module_name']) ?></div>
                                    <?php if (!empty($r['annual_year_label'])): ?>
                                        <span class="badge bg-light text-secondary border fs-9 mt-1"><?= htmlspecialchars($r['annual_year_label']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-dark">
                                    <?= nl2br(htmlspecialchars($r['reason'])) ?>
                                </td>
                                <td class="small text-muted">
                                    <?= htmlspecialchars(format_datetime($r['created_at'])) ?>
                                </td>
                                <td>
                                    <?php if ($r['status'] === 'pending'): ?>
                                        <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Pending Review</span>
                                    <?php elseif ($r['status'] === 'approved'): ?>
                                        <span class="badge bg-success"><i class="bi bi-check-circle-fill me-1"></i>Approved</span>
                                        <?php if (!empty($r['extended_until'])): ?>
                                            <div class="fs-9 text-success mt-1 fw-semibold">Extended until: <?= htmlspecialchars(format_date($r['extended_until'])) ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge bg-danger"><i class="bi bi-x-circle-fill me-1"></i>Rejected</span>
                                    <?php endif; ?>
                                    <?php if (!empty($r['director_remarks'])): ?>
                                        <div class="fs-9 text-muted mt-1"><em>"<?= htmlspecialchars($r['director_remarks']) ?>"</em></div>
                                    <?php endif; ?>
                                    <?php if (!empty($r['reviewed_at'])): ?>
                                        <div class="fs-9 text-muted mt-1">By <?= htmlspecialchars($r['director_name'] ?: 'Director') ?> on <?= htmlspecialchars(format_date($r['reviewed_at'])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <?php if ($isDirector): ?>
                                    <td class="text-end">
                                        <?php if ($r['status'] === 'pending'): ?>
                                            <div class="d-inline-flex gap-1">
                                                <button type="button"
                                                        class="btn btn-sm btn-success fw-semibold btn-approve-lsr"
                                                        data-id="<?= (int)$r['id'] ?>"
                                                        data-user="<?= htmlspecialchars($r['user_name'], ENT_QUOTES) ?>"
                                                        data-module="<?= htmlspecialchars($r['module_name'], ENT_QUOTES) ?>">
                                                    <i class="bi bi-check-lg me-1"></i>Approve
                                                </button>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-danger btn-reject-lsr"
                                                        data-id="<?= (int)$r['id'] ?>"
                                                        data-user="<?= htmlspecialchars($r['user_name'], ENT_QUOTES) ?>"
                                                        data-module="<?= htmlspecialchars($r['module_name'], ENT_QUOTES) ?>">
                                                    <i class="bi bi-x-lg"></i>
                                                </button>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted fs-9">Reviewed</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($isDirector): ?>
<!-- Approve Modal -->
<div class="modal fade" id="approveRequestModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('director-requests.php?status=' . urlencode($statusFilter)) ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="approve_request">
            <input type="hidden" name="request_id" id="approve-req-id">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="bi bi-check-circle-fill me-2"></i>Approve Late Submission</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="small mb-3">
                    Unlock editing &amp; submission for <strong id="approve-req-user"></strong> on module <strong id="approve-req-module"></strong>?
                </p>
                <div class="mb-3">
                    <label for="approve-ext-date" class="form-label fw-semibold">Extended Until (Optional)</label>
                    <input type="date" class="form-control" name="extended_until" id="approve-ext-date">
                    <div class="form-text">Leave blank to keep unlocked until they submit, or set a final extension date.</div>
                </div>
                <div class="mb-0">
                    <label for="approve-remarks" class="form-label fw-semibold">Director Remarks (Optional)</label>
                    <textarea class="form-control" name="director_remarks" id="approve-remarks" rows="2" placeholder="Optional instructions or note for the officer..."></textarea>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success fw-semibold"><i class="bi bi-check2-circle me-1"></i>Approve &amp; Unlock</button>
            </div>
        </form>
    </div>
</div>

<!-- Reject Modal -->
<div class="modal fade" id="rejectRequestModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= base_url('director-requests.php?status=' . urlencode($statusFilter)) ?>" method="POST" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="reject_request">
            <input type="hidden" name="request_id" id="reject-req-id">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title"><i class="bi bi-x-circle-fill me-2"></i>Reject Late Submission Request</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <p class="small mb-3">
                    Decline request from <strong id="reject-req-user"></strong> for module <strong id="reject-req-module"></strong>?
                </p>
                <div class="mb-0">
                    <label for="reject-remarks" class="form-label fw-semibold">Reason / Remarks <span class="text-danger">*</span></label>
                    <textarea class="form-control" name="director_remarks" id="reject-remarks" rows="3" placeholder="Explain why this request is rejected..." required></textarea>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger fw-semibold"><i class="bi bi-x-lg me-1"></i>Reject Request</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const appModal = new bootstrap.Modal(document.getElementById('approveRequestModal'));
    document.querySelectorAll('.btn-approve-lsr').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('approve-req-id').value = this.dataset.id;
            document.getElementById('approve-req-user').textContent = this.dataset.user;
            document.getElementById('approve-req-module').textContent = this.dataset.module;
            document.getElementById('approve-ext-date').value = '';
            document.getElementById('approve-remarks').value = '';
            appModal.show();
        });
    });

    const rejModal = new bootstrap.Modal(document.getElementById('rejectRequestModal'));
    document.querySelectorAll('.btn-reject-lsr').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('reject-req-id').value = this.dataset.id;
            document.getElementById('reject-req-user').textContent = this.dataset.user;
            document.getElementById('reject-req-module').textContent = this.dataset.module;
            document.getElementById('reject-remarks').value = '';
            rejModal.show();
        });
    });
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
