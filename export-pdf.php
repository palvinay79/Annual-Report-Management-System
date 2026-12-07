<?php
/**
 * Publication Print & PDF Export Page
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
$user = get_current_user_data();
$db = getDb();

$reportId = !empty($_GET['report_id']) ? (int)$_GET['report_id'] : 1;

$stmtRep = $db->prepare("SELECT * FROM annual_reports WHERE id = :id");
$stmtRep->execute([':id' => $reportId]);
$report = $stmtRep->fetch();

$org = $db->query("SELECT * FROM organizations WHERE id = 1 LIMIT 1")->fetch();

$stmtSec = $db->prepare("
    SELECT s.*, c.content_html 
    FROM report_sections s
    LEFT JOIN section_contents c ON s.id = c.section_id
    WHERE s.report_id = :rep_id
    ORDER BY s.order_index ASC
");
$stmtSec->execute([':rep_id' => $reportId]);
$sections = $stmtSec->fetchAll();

$achievements = $db->query("
    SELECT r.*, d.name AS dept_name, d.code AS dept_code
    FROM research_achievements r
    JOIN departments d ON r.department_id = d.id
    ORDER BY r.category ASC, r.achievement_date DESC
")->fetchAll();

$stats = get_system_stats();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print Institutional Report - <?= htmlspecialchars($report['academic_year'] ?? '') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= base_url('assets/css/print-report.css') ?>">
    <style>
        @page {
            size: A4;
            margin: 20mm;
        }
        body {
            font-family: 'Times New Roman', Times, Georgia, serif;
            color: #111;
            line-height: 1.6;
        }
        .header-rule {
            border-bottom: 2px solid #1e3a8a;
            margin-bottom: 1.5rem;
        }
        .cover-box {
            min-height: 85vh;
            border: 3px double #1e3a8a;
            padding: 3rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
            text-align: center;
        }
    </style>
</head>
<body class="bg-light">

<!-- Print Controls (Hidden on print) -->
<div class="no-print bg-dark text-white py-3 sticky-top shadow">
    <div class="container d-flex justify-content-between align-items-center">
        <div>
            <h5 class="mb-0 fw-bold">Official Document Print / PDF Engine</h5>
            <small class="text-secondary"><?= htmlspecialchars($report['title'] ?? '') ?> &bull; AY <?= htmlspecialchars($report['academic_year'] ?? '') ?></small>
        </div>
        <div class="d-flex gap-2">
            <button onclick="window.print()" class="btn btn-success fw-semibold">
                <i class="bi bi-printer-fill me-1"></i> Print / Save as PDF
            </button>
            <a href="<?= base_url('report-preview.php?report_id=' . $reportId) ?>" class="btn btn-outline-light">
                Close
            </a>
        </div>
    </div>
</div>

<div class="container my-5 p-5 bg-white shadow-sm" style="max-width: 850px;">

    <!-- Cover Page -->
    <div class="cover-box mb-5">
        <div class="mb-4">
            <h1 class="fw-bold text-uppercase" style="color: #1e3a8a; letter-spacing: 2px;"><?= htmlspecialchars($org['name'] ?? '') ?></h1>
            <p class="fs-5 fst-italic text-secondary"><?= htmlspecialchars($org['tagline'] ?? '') ?></p>
        </div>

        <div class="my-5 py-4 border-top border-bottom border-dark">
            <h2 class="display-6 fw-bold mb-2"><?= htmlspecialchars($report['title'] ?? '') ?></h2>
            <h4 class="text-secondary fw-semibold">Academic Year <?= htmlspecialchars($report['academic_year'] ?? '') ?></h4>
            <?php if (!empty($report['theme'])): ?>
                <p class="fst-italic mt-3 fs-6">Focus Theme: "<?= htmlspecialchars($report['theme']) ?>"</p>
            <?php endif; ?>
        </div>

        <div class="mt-auto">
            <p class="mb-1 text-muted">Authorized for Institutional Release by:</p>
            <h6 class="fw-bold">Office of the Joint Director of Research & Academic Administration</h6>
            <p class="small text-muted mb-0">Compiled on <?= date('F d, Y') ?></p>
        </div>
    </div>

    <div class="page-break"></div>

    <!-- Executive Summary & Metrics -->
    <div class="mb-5">
        <h3 class="fw-bold header-rule pb-2" style="color: #1e3a8a;">
            Executive Performance Summary
        </h3>
        <p>This annual report documents the research endeavors, institutional progress, scholarly publications, patents, and external sponsored projects undertaken across all academic departments during the <strong><?= htmlspecialchars($report['academic_year'] ?? '') ?></strong> academic period.</p>

        <table class="table table-bordered my-4">
            <thead class="table-light">
                <tr>
                    <th>Key Indicator</th>
                    <th>Institutional Metric</th>
                    <th>Verification Authority</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Total Scopus / SCI Publications</td>
                    <td><strong><?= $stats['publications'] ?></strong> Articles</td>
                    <td>Chief Research Officer (CRO)</td>
                </tr>
                <tr>
                    <td>Intellectual Property (Patents Granted)</td>
                    <td><strong><?= $stats['patents'] ?></strong> Patents</td>
                    <td>IPR Cell & JDR</td>
                </tr>
                <tr>
                    <td>Total Sponsored Research Grants</td>
                    <td><strong><?= format_currency($stats['grants_total']) ?></strong></td>
                    <td>Finance & Research Council</td>
                </tr>
                <tr>
                    <td>Participating Academic Departments</td>
                    <td><strong><?= $stats['departments'] ?></strong> Departments</td>
                    <td>Head of Administration (HOA)</td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- Dynamic Sections -->
    <?php foreach ($sections as $sec): ?>
        <div class="mb-5">
            <h3 class="fw-bold header-rule pb-2" style="color: #1e3a8a;">
                Section <?= htmlspecialchars($sec['section_number']) ?>: <?= htmlspecialchars($sec['title']) ?>
            </h3>
            <div class="content-text fs-6">
                <?= $sec['content_html'] ?: '<p class="fst-italic text-muted">No content provided.</p>' ?>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="page-break"></div>

    <!-- Research Inventory Appendix -->
    <div class="mb-5">
        <h3 class="fw-bold header-rule pb-2" style="color: #1e3a8a;">
            Appendix: Peer-Reviewed Publications & Research Grants
        </h3>
        <table class="table table-bordered table-sm fs-7">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Type</th>
                    <th>Title & Principal Investigator</th>
                    <th>Dept</th>
                    <th>Journal / Funding Body</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php $i = 1; foreach ($achievements as $a): ?>
                    <tr>
                        <td><?= $i++ ?></td>
                        <td><?= ucfirst(str_replace('_', ' ', $a['category'])) ?></td>
                        <td>
                            <strong><?= htmlspecialchars($a['title']) ?></strong><br>
                            <span class="text-muted"><?= htmlspecialchars($a['faculty_name']) ?></span>
                        </td>
                        <td><?= htmlspecialchars($a['dept_code']) ?></td>
                        <td><?= htmlspecialchars($a['publisher_or_agency'] ?? '—') ?></td>
                        <td>
                            <?php if ($a['impact_factor_or_amount']): ?>
                                <?= $a['category'] === 'research_grant' ? format_currency($a['impact_factor_or_amount']) : 'IF: ' . $a['impact_factor_or_amount'] ?>
                            <?php else: ?>
                                <?= htmlspecialchars($a['identifier_doi_isbn'] ?? '—') ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- Official Authorization Signatures -->
    <div class="mt-5 pt-5 border-top">
        <div class="row text-center">
            <div class="col-4">
                <div class="border-top border-dark pt-2 fw-bold">Prof. Arvind Deshmukh</div>
                <div class="small text-muted">Joint Director of Research (JDR)</div>
            </div>
            <div class="col-4">
                <div class="border-top border-dark pt-2 fw-bold">Dr. Vikramaditya Roy</div>
                <div class="small text-muted">Chief Research Officer (CRO)</div>
            </div>
            <div class="col-4">
                <div class="border-top border-dark pt-2 fw-bold">Dr. Meenakshi Sundaram</div>
                <div class="small text-muted">Head of Administration (HOA)</div>
            </div>
        </div>
    </div>

</div>

</body>
</html>
