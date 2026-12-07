<?php
/**
 * Assembled Annual Report Live Preview
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$db = getDb();

$reportId = !empty($_GET['report_id']) ? (int)$_GET['report_id'] : 1;

// Fetch Report & Organization info
$stmtRep = $db->prepare("SELECT * FROM annual_reports WHERE id = :id");
$stmtRep->execute([':id' => $reportId]);
$report = $stmtRep->fetch();

$org = $db->query("SELECT * FROM organizations WHERE id = 1 LIMIT 1")->fetch();

// Fetch all sections with written content
$stmtSec = $db->prepare("
    SELECT s.*, c.content_html, u.full_name AS author_name, c.updated_at AS content_updated
    FROM report_sections s
    LEFT JOIN section_contents c ON s.id = c.section_id
    LEFT JOIN users u ON c.author_id = u.id
    WHERE s.report_id = :rep_id
    ORDER BY s.order_index ASC
");
$stmtSec->execute([':rep_id' => $reportId]);
$sections = $stmtSec->fetchAll();

// Fetch approved departmental dossiers and achievements
$depts = $db->query("
    SELECT d.*, s.status, s.overview_text
    FROM departments d
    JOIN department_submissions s ON d.id = s.department_id AND s.report_id = {$reportId}
    WHERE s.status IN ('hod_approved', 'cro_verified', 'jdr_approved')
    ORDER BY d.name ASC
")->fetchAll();

$achievements = $db->query("
    SELECT r.*, d.name AS dept_name, d.code AS dept_code
    FROM research_achievements r
    JOIN departments d ON r.department_id = d.id
    ORDER BY r.category ASC, r.achievement_date DESC
")->fetchAll();

$stats = get_system_stats();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid mb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom no-print">
        <div>
            <h2 class="fw-bold mb-1">Annual Report Assembly & Preview</h2>
            <p class="text-muted mb-0">Compiled view of institutional narrative chapters, quality-verified research dossiers, and metrics.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="<?= base_url('report-sections.php?report_id=' . $reportId) ?>" class="btn btn-outline-secondary">
                <i class="bi bi-pencil me-1"></i> Edit Sections
            </a>
            <a href="<?= base_url('export-pdf.php?report_id=' . $reportId) ?>" target="_blank" class="btn btn-primary shadow-sm">
                <i class="bi bi-printer-fill me-1"></i> Open Print / PDF Export
            </a>
        </div>
    </div>

    <!-- Document Canvas Preview Container -->
    <div class="report-preview-container bg-white border rounded shadow-sm p-4 p-md-5 mx-auto" style="max-width: 900px;">
        
        <!-- Document Cover Page -->
        <div class="text-center py-5 border-bottom mb-5">
            <div class="mb-3">
                <span class="bg-primary text-white rounded p-3 d-inline-block fs-1 shadow-sm">
                    <i class="bi bi-book-half"></i>
                </span>
            </div>
            <h1 class="display-6 fw-bold text-dark mb-2"><?= htmlspecialchars($org['name'] ?? APP_NAME) ?></h1>
            <p class="text-muted fs-6 mb-4"><?= htmlspecialchars($org['tagline'] ?? '') ?></p>
            
            <div class="py-3 px-4 bg-light rounded d-inline-block border my-3">
                <h3 class="fw-bold text-primary mb-1"><?= htmlspecialchars($report['title'] ?? 'Annual Institutional Report') ?></h3>
                <div class="text-secondary fw-semibold">Academic Year <?= htmlspecialchars($report['academic_year'] ?? '2024–2025') ?></div>
            </div>

            <?php if (!empty($report['theme'])): ?>
                <div class="text-muted fst-italic mt-3 fs-7">
                    Special Focus Theme: <strong>"<?= htmlspecialchars($report['theme']) ?>"</strong>
                </div>
            <?php endif; ?>

            <div class="mt-4 pt-3 text-secondary small">
                <span>Date Compiled: <?= date('F d, Y') ?></span> &bull; 
                <span>Status: <strong class="text-uppercase"><?= htmlspecialchars($report['status'] ?? 'Draft') ?></strong></span>
            </div>
        </div>

        <!-- Table of Contents -->
        <div class="mb-5 p-4 bg-light rounded border">
            <h5 class="fw-bold text-dark border-bottom pb-2 mb-3">Table of Contents</h5>
            <div class="row">
                <div class="col-md-6">
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($sections as $s): ?>
                            <li class="py-1 d-flex justify-content-between border-bottom border-light">
                                <a href="#sec-<?= $s['id'] ?>" class="text-decoration-none text-dark fw-semibold">
                                    § <?= htmlspecialchars($s['section_number']) ?> &ndash; <?= htmlspecialchars($s['title']) ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div class="col-md-6">
                    <ul class="list-unstyled mb-0">
                        <li class="py-1 fw-bold text-secondary">Departmental Appendices:</li>
                        <?php foreach ($depts as $d): ?>
                            <li class="py-1 text-muted ps-3">
                                &bull; <?= htmlspecialchars($d['name']) ?> (<?= htmlspecialchars($d['code']) ?>)
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Institutional Research Performance Matrix -->
        <div class="mb-5">
            <h4 class="fw-bold text-dark border-bottom pb-2 mb-4">
                Institutional Academic & Research Performance Matrix
            </h4>
            <div class="row g-3 text-center mb-4">
                <div class="col-sm-3">
                    <div class="p-3 border rounded">
                        <div class="fs-3 fw-bold text-primary"><?= $stats['publications'] ?></div>
                        <div class="text-muted small">Journal & Conf. Papers</div>
                    </div>
                </div>
                <div class="col-sm-3">
                    <div class="p-3 border rounded">
                        <div class="fs-3 fw-bold text-success"><?= $stats['patents'] ?></div>
                        <div class="text-muted small">Patents Granted</div>
                    </div>
                </div>
                <div class="col-sm-3">
                    <div class="p-3 border rounded">
                        <div class="fs-4 fw-bold text-warning"><?= format_currency($stats['grants_total']) ?></div>
                        <div class="text-muted small">Sponsored Research</div>
                    </div>
                </div>
                <div class="col-sm-3">
                    <div class="p-3 border rounded">
                        <div class="fs-3 fw-bold text-dark"><?= count($depts) ?></div>
                        <div class="text-muted small">Audited Departments</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Dynamic Sections Narrative -->
        <?php foreach ($sections as $sec): ?>
            <section id="sec-<?= $sec['id'] ?>" class="mb-5">
                <div class="d-flex align-items-center mb-3 border-bottom pb-2">
                    <span class="badge bg-primary fs-7 me-2 font-monospace">Section <?= htmlspecialchars($sec['section_number']) ?></span>
                    <h4 class="fw-bold text-dark mb-0"><?= htmlspecialchars($sec['title']) ?></h4>
                </div>

                <div class="report-content-body text-dark lh-base fs-7">
                    <?php if (!empty($sec['content_html'])): ?>
                        <?= $sec['content_html'] ?>
                    <?php else: ?>
                        <div class="alert alert-light border text-muted small fst-italic">
                            Narrative content for this section is being finalized by <?= htmlspecialchars($sec['assigned_role']) ?>.
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <!-- Compiled Research Outputs Table -->
        <div class="mb-5">
            <h4 class="fw-bold text-dark border-bottom pb-2 mb-3">
                Peer-Reviewed Research Publications & IPR Inventory
            </h4>
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle fs-8">
                    <thead class="table-light">
                        <tr>
                            <th>Category</th>
                            <th>Title & Authors</th>
                            <th>Dept</th>
                            <th>Journal / Agency</th>
                            <th>Identifier</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($achievements as $ach): ?>
                            <tr>
                                <td><?= render_category_badge($ach['category']) ?></td>
                                <td>
                                    <div class="fw-bold"><?= htmlspecialchars($ach['title']) ?></div>
                                    <div class="text-muted small"><?= htmlspecialchars($ach['faculty_name']) ?></div>
                                </td>
                                <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($ach['dept_code']) ?></span></td>
                                <td><?= htmlspecialchars($ach['publisher_or_agency'] ?? '—') ?></td>
                                <td><code><?= htmlspecialchars($ach['identifier_doi_isbn'] ?? '—') ?></code></td>
                                <td class="text-muted"><?= format_date($ach['achievement_date']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Institutional Sign-Off Block -->
        <div class="mt-5 pt-4 border-top">
            <div class="row text-center g-4">
                <div class="col-4">
                    <div class="border-top border-dark pt-2 fw-semibold fs-8">Prof. Arvind Deshmukh</div>
                    <div class="text-muted fs-9">Joint Director of Research (JDR)</div>
                </div>
                <div class="col-4">
                    <div class="border-top border-dark pt-2 fw-semibold fs-8">Dr. Vikramaditya Roy</div>
                    <div class="text-muted fs-9">Chief Research Officer (CRO)</div>
                </div>
                <div class="col-4">
                    <div class="border-top border-dark pt-2 fw-semibold fs-8">Dr. Meenakshi Sundaram</div>
                    <div class="text-muted fs-9">Head of Administration (HOA)</div>
                </div>
            </div>
        </div>

    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
