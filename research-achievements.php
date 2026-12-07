<?php
/**
 * Research Achievements Catalog & Input Form
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$db = getDb();

// Category filter
$catFilter = $_GET['cat'] ?? '';
$deptFilter = !empty($_GET['dept']) ? (int)$_GET['dept'] : 0;

$whereClauses = [];
$params = [];

if ($catFilter) {
    $whereClauses[] = "r.category = :cat";
    $params[':cat'] = $catFilter;
}
if ($deptFilter) {
    $whereClauses[] = "r.department_id = :dept";
    $params[':dept'] = $deptFilter;
}

$whereSql = !empty($whereClauses) ? "WHERE " . implode(' AND ', $whereClauses) : "";

$query = "
    SELECT r.*, d.name AS dept_name, d.code AS dept_code, u.full_name AS submitter_name
    FROM research_achievements r
    JOIN departments d ON r.department_id = d.id
    JOIN users u ON r.submitted_by = u.id
    {$whereSql}
    ORDER BY r.achievement_date DESC
";

$stmt = $db->prepare($query);
$stmt->execute($params);
$achievements = $stmt->fetchAll();

// Fetch department list for filters and modal
$departments = $db->query("SELECT * FROM departments WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Research & Academic Achievements</h2>
            <p class="text-muted mb-0">Record, categorize, and verify peer-reviewed publications, patents, sponsored grants, and honors.</p>
        </div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addAchievementModal">
                <i class="bi bi-plus-circle me-1"></i> Add Research Item
            </button>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_GET['error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Category Filter Tabs -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-3">
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <span class="fw-semibold text-secondary me-2"><i class="bi bi-funnel me-1"></i>Filter Category:</span>
                <a href="<?= base_url('research-achievements.php') ?>" class="btn btn-sm <?= empty($catFilter) ? 'btn-dark' : 'btn-outline-secondary' ?>">All Items</a>
                <a href="<?= base_url('research-achievements.php?cat=journal_publication') ?>" class="btn btn-sm <?= $catFilter === 'journal_publication' ? 'btn-primary' : 'btn-outline-primary' ?>">Journals</a>
                <a href="<?= base_url('research-achievements.php?cat=patent') ?>" class="btn btn-sm <?= $catFilter === 'patent' ? 'btn-success' : 'btn-outline-success' ?>">Patents</a>
                <a href="<?= base_url('research-achievements.php?cat=research_grant') ?>" class="btn btn-sm <?= $catFilter === 'research_grant' ? 'btn-warning text-dark' : 'btn-outline-warning text-dark' ?>">Grants</a>
                <a href="<?= base_url('research-achievements.php?cat=conference_paper') ?>" class="btn btn-sm <?= $catFilter === 'conference_paper' ? 'btn-info text-dark' : 'btn-outline-info text-dark' ?>">Conferences</a>
                <a href="<?= base_url('research-achievements.php?cat=academic_award') ?>" class="btn btn-sm <?= $catFilter === 'academic_award' ? 'btn-danger' : 'btn-outline-danger' ?>">Awards</a>
            </div>
        </div>
    </div>

    <!-- Achievements Table Card -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="bi bi-journal-check text-primary me-2"></i>Indexed Research Entries (<?= count($achievements) ?> items)
            </h6>
        </div>
        <div class="table-responsive">
            <table class="table table-arms align-middle mb-0">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Achievement Title & Authors</th>
                        <th>Department</th>
                        <th>Publisher / Agency</th>
                        <th>Identifier / DOI</th>
                        <th>Impact / Amount</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($achievements)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-4 text-muted">
                                <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                                No research items found matching the selected filter.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($achievements as $row): ?>
                            <tr>
                                <td><?= render_category_badge($row['category']) ?></td>
                                <td>
                                    <div class="fw-bold text-dark"><?= htmlspecialchars($row['title']) ?></div>
                                    <div class="text-muted small">
                                        <i class="bi bi-person me-1"></i><?= htmlspecialchars($row['faculty_name']) ?>
                                        <?php if ($row['co_authors']): ?>
                                            &bull; <span class="text-secondary"><?= htmlspecialchars($row['co_authors']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= htmlspecialchars($row['dept_code']) ?></span>
                                    <div class="fs-9 text-muted"><?= htmlspecialchars($row['dept_name']) ?></div>
                                </td>
                                <td><?= htmlspecialchars($row['publisher_or_agency'] ?? '—') ?></td>
                                <td>
                                    <?php if ($row['identifier_doi_isbn']): ?>
                                        <code class="text-primary fs-8"><?= htmlspecialchars($row['identifier_doi_isbn']) ?></code>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['category'] === 'research_grant'): ?>
                                        <span class="fw-bold text-success"><?= format_currency($row['impact_factor_or_amount']) ?></span>
                                    <?php elseif ($row['impact_factor_or_amount']): ?>
                                        <span class="badge bg-info-subtle text-dark border border-info border-opacity-25">IF: <?= htmlspecialchars($row['impact_factor_or_amount']) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-muted fs-8"><?= format_date($row['achievement_date']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal Add Research Achievement -->
<div class="modal fade" id="addAchievementModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form action="<?= base_url('api/save-achievement.php') ?>" method="POST" class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-plus-circle me-2"></i>Submit Research Achievement</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Category <span class="text-danger">*</span></label>
                        <select class="form-select" name="category" required>
                            <option value="journal_publication">Journal Publication (SCI / Scopus / Q1)</option>
                            <option value="patent">Patent (Filed / Published / Granted)</option>
                            <option value="research_grant">Sponsored Research Grant</option>
                            <option value="conference_paper">International Conference Proceeding</option>
                            <option value="academic_award">Academic Honors / Fellow Award</option>
                            <option value="mou_collaboration">MoU & Industrial Collaboration</option>
                        </select>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Department <span class="text-danger">*</span></label>
                        <select class="form-select" name="department_id" required>
                            <?php foreach ($departments as $d): ?>
                                <option value="<?= $d['id'] ?>" <?= ($user['department_id'] == $d['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="col-12">
                        <label class="form-label fw-semibold">Title of Article / Patent / Project <span class="text-danger">*</span></label>
                        <textarea class="form-control" name="title" rows="2" placeholder="Full title as indexed or registered" required></textarea>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Lead Faculty / Investigator <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="faculty_name" value="<?= htmlspecialchars($user['full_name']) ?>" required>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Co-Authors / Co-Investigators</label>
                        <input type="text" class="form-control" name="co_authors" placeholder="e.g. Dr. A. Kumar, Prof. B. Sengupta">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Publisher / Journal / Funding Body</label>
                        <input type="text" class="form-control" name="publisher_or_agency" placeholder="e.g. Nature, IEEE Trans, ISRO, DST">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label fw-semibold">Identifier (DOI / Patent No / Grant Ref)</label>
                        <input type="text" class="form-control" name="identifier_doi_isbn" placeholder="e.g. 10.1109/..., IN2024110...">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Impact Factor or Grant Amount (₹)</label>
                        <input type="number" step="0.01" class="form-control" name="impact_factor_or_amount" placeholder="e.g. 7.5 or 2500000">
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Status / Stage</label>
                        <select class="form-select" name="status_or_stage">
                            <option value="Published">Published / Granted</option>
                            <option value="Sanctioned">Sanctioned</option>
                            <option value="Accepted">Accepted / Under Review</option>
                        </select>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Date of Achievement</label>
                        <input type="date" class="form-control" name="achievement_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Submit Achievement</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
