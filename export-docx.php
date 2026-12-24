<?php
/**
 * DOCX Export Endpoint
 * Supports single submission DOCX, bulk selected submissions DOCX, and all module submissions DOCX.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/form_helpers.php';
require_once __DIR__ . '/includes/DocxGenerator.php';

require_login();
$user = get_current_user_data();
$db = getDb();

$submissionId  = !empty($_REQUEST['submission_id']) ? (int)$_REQUEST['submission_id'] : 0;
$moduleId      = !empty($_REQUEST['module_id']) ? (int)$_REQUEST['module_id'] : 0;
$submissionIds = $_REQUEST['submission_ids'] ?? [];
$exportAll     = !empty($_REQUEST['export_all']);
$mode          = trim((string)($_REQUEST['mode'] ?? ''));

/**
 * Helper: fetch submission bundles for a single module ID ordered by department name.
 */
$fetchModuleBundles = static function (PDO $db, int $mid, int $yearFilter, string $scope, int $deptFilter = 0): array {
    $where = ['s.module_id = :mid'];
    $params = [':mid' => $mid];

    if ($yearFilter > 0) {
        $where[] = 's.annual_year_id = :yid';
        $params[':yid'] = $yearFilter;
    }
    if ($deptFilter > 0) {
        $where[] = 'u.department_id = :did';
        $params[':did'] = $deptFilter;
    }
    if ($scope === 'approved') {
        $where[] = "s.status = 'jdr_approved'";
    } else {
        $where[] = "s.status != 'draft'";
    }

    $stmt = $db->prepare("
        SELECT s.id
        FROM form_submissions s
        JOIN users u ON s.user_id = u.id
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY COALESCE(d.name, '') ASC, s.id ASC
    ");
    $stmt->execute($params);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $out = [];
    foreach ($ids as $sid) {
        $bundle = get_submission_bundle($db, (int)$sid);
        if ($bundle) {
            $out[] = $bundle;
        }
    }
    return $out;
};

if ($mode === 'annual_report' || $mode === 'report') {
    require_admin_or_director();

    $yearFilter = isset($_REQUEST['year_id']) ? (int)$_REQUEST['year_id'] : 0;
    $deptFilter = !empty($_REQUEST['department_id']) ? (int)$_REQUEST['department_id'] : 0;
    $scope      = (($_REQUEST['scope'] ?? 'approved') === 'submitted') ? 'submitted' : 'approved';

    $yearLabel = '';
    if ($yearFilter > 0) {
        $stmtYr = $db->prepare("SELECT year_label FROM annual_years WHERE id = :id LIMIT 1");
        $stmtYr->execute([':id' => $yearFilter]);
        $yrVal = $stmtYr->fetchColumn();
        if ($yrVal !== false) {
            $yearLabel = (string)$yrVal;
        }
    }

    $sections = [];
    $singleModuleTitle = null;

    if ($mode === 'annual_report') {
        $topMods = $db->query("
            SELECT id, name, parent_id, display_order
            FROM modules
            WHERE parent_id IS NULL
            ORDER BY COALESCE(display_order, 0) ASC, name ASC, id ASC
        ")->fetchAll();

        $childStmt = $db->prepare("
            SELECT id, name, parent_id, display_order
            FROM modules
            WHERE parent_id = :pid
            ORDER BY COALESCE(display_order, 0) ASC, name ASC, id ASC
        ");

        $topSerial = 1;
        foreach ($topMods as $tm) {
            $tmBundles = $fetchModuleBundles($db, (int)$tm['id'], $yearFilter, $scope, $deptFilter);
            $childStmt->execute([':pid' => (int)$tm['id']]);
            $childMods = $childStmt->fetchAll();

            $subSections = [];
            $subSerial = 1;
            foreach ($childMods as $cm) {
                $cmBundles = $fetchModuleBundles($db, (int)$cm['id'], $yearFilter, $scope, $deptFilter);
                if (!empty($cmBundles)) {
                    $subSections[] = [
                        'serial'  => $topSerial . '.' . $subSerial,
                        'name'    => (string)$cm['name'],
                        'bundles' => $cmBundles,
                    ];
                    $subSerial++;
                }
            }

            if (!empty($tmBundles) || !empty($subSections)) {
                $sections[] = [
                    'serial'      => (string)$topSerial,
                    'name'        => (string)$tm['name'],
                    'bundles'     => $tmBundles,
                    'sub_modules' => $subSections,
                ];
                $topSerial++;
            }
        }

        if (empty($sections)) {
            $backUrl = (strpos($_SERVER['HTTP_REFERER'] ?? '', 'modules.php') !== false) ? 'modules.php' : 'module-submissions.php';
            $msg = ($scope === 'approved')
                ? 'No JDR-approved submissions found for this reporting year. Try selecting "All Submitted & Approved".'
                : 'No submitted reports found for this reporting year.';
            redirect($backUrl . '?error=' . urlencode($msg));
        }

        $safeYr = $yearLabel !== '' ? ('_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $yearLabel)) : '';
        $filename = 'Annual_Report' . $safeYr . '.docx';
    } else {
        if ($moduleId <= 0) {
            http_response_code(400);
            exit('Invalid module selected.');
        }

        $stmtMod = $db->prepare("SELECT id, name, parent_id, display_order FROM modules WHERE id = :id LIMIT 1");
        $stmtMod->execute([':id' => $moduleId]);
        $targetMod = $stmtMod->fetch();
        if (!$targetMod) {
            redirect('modules.php?error=' . urlencode('Module not found.'));
        }

        $singleModuleTitle = (string)$targetMod['name'];
        $modBundles = $fetchModuleBundles($db, (int)$targetMod['id'], $yearFilter, $scope, $deptFilter);

        $subSections = [];
        if (empty($targetMod['parent_id'])) {
            $childStmt = $db->prepare("
                SELECT id, name
                FROM modules
                WHERE parent_id = :pid
                ORDER BY COALESCE(display_order, 0) ASC, name ASC, id ASC
            ");
            $childStmt->execute([':pid' => (int)$targetMod['id']]);
            $childMods = $childStmt->fetchAll();
            $subSerial = 1;
            foreach ($childMods as $cm) {
                $cmBundles = $fetchModuleBundles($db, (int)$cm['id'], $yearFilter, $scope, $deptFilter);
                if (!empty($cmBundles)) {
                    $subSections[] = [
                        'serial'  => (string)$subSerial,
                        'name'    => (string)$cm['name'],
                        'bundles' => $cmBundles,
                    ];
                    $subSerial++;
                }
            }
        }

        if (empty($modBundles) && empty($subSections)) {
            $backUrl = (strpos($_SERVER['HTTP_REFERER'] ?? '', 'modules.php') !== false)
                ? 'modules.php'
                : ('module-submissions.php?module_id=' . $moduleId);
            $sep = strpos($backUrl, '?') !== false ? '&' : '?';
            $msg = ($scope === 'approved')
                ? 'No JDR-approved submissions found for "' . $targetMod['name'] . '". Try "All Submitted & Approved".'
                : 'No submitted reports found for "' . $targetMod['name'] . '".';
            redirect($backUrl . $sep . 'error=' . urlencode($msg));
        }

        $sections[] = [
            'serial'      => '1',
            'name'        => (string)$targetMod['name'],
            'bundles'     => $modBundles,
            'sub_modules' => $subSections,
        ];

        $safeName = trim(preg_replace('/[^a-zA-Z0-9_-]+/', '_', $targetMod['name']), '_') ?: 'Module_Report';
        $safeYr = $yearLabel !== '' ? ('_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $yearLabel)) : '';
        $filename = $safeName . $safeYr . '.docx';
    }

    try {
        $generator = new DocxGenerator(APP_NAME);
        $docxBinary = $generator->generateAnnualReport($sections, $yearLabel, $singleModuleTitle);

        if (ob_get_length()) {
            ob_end_clean();
        }

        header('Content-Description: File Transfer');
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($docxBinary));
        header('Cache-Control: private, must-revalidate');
        header('Pragma: public');

        echo $docxBinary;
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        exit('Failed to generate DOCX report: ' . htmlspecialchars($e->getMessage()));
    }
}

$bundles = [];
$docTitle = 'Submissions';
$filename = 'submission_export_' . date('Ymd_His') . '.docx';

if ($submissionId > 0) {
    // Single submission export
    $bundle = get_submission_bundle($db, $submissionId);
    if (!$bundle) {
        http_response_code(404);
        exit('Submission not found.');
    }

    $canExport = is_admin()
        || is_jdr()
        || ((int)$bundle['submission']['user_id'] === (int)$user['id'])
        || (is_hod() && (int)($user['department_id'] ?? 0) > 0 && (int)($user['department_id'] ?? 0) === (int)($bundle['submission']['user_department_id'] ?? 0));
    if (!$canExport) {
        http_response_code(403);
        exit('Access denied.');
    }

    $bundles[] = $bundle;
    $sub = $bundle['submission'];
    $docTitle = $sub['module_name'];
    $safeUser = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $sub['user_name']);
    $yearPart = !empty($sub['annual_year_label']) ? ('_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $sub['annual_year_label'])) : '';
    $filename = format_submission_code((int)$sub['id']) . $yearPart . '_' . trim($safeUser, '_') . '.docx';
} elseif (!empty($submissionIds) && is_array($submissionIds)) {
    // Bulk selected submissions export (Admin or Director)
    require_admin_or_director();
    $cleanIds = array_values(array_unique(array_filter(array_map('intval', $submissionIds), fn($id) => $id > 0)));
    if (empty($cleanIds)) {
        redirect('module-submissions.php' . ($moduleId ? '?module_id=' . $moduleId . '&error=' : '?error=') . urlencode('Please select at least one submission to export.'));
    }

    foreach ($cleanIds as $sid) {
        $bundle = get_submission_bundle($db, $sid);
        if ($bundle) {
            $bundles[] = $bundle;
        }
    }

    if (empty($bundles)) {
        redirect('module-submissions.php' . ($moduleId ? '?module_id=' . $moduleId . '&error=' : '?error=') . urlencode('No matching submissions found.'));
    }

    $docTitle = $bundles[0]['submission']['module_name'];
    $safeMod = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $bundles[0]['submission']['module_code'] ?? 'MODULE');
    $filename = $safeMod . '_Selected_Submissions_' . date('Ymd_His') . '.docx';
} elseif ($exportAll && $moduleId > 0) {
    // Export all submissions of a module (optionally filtered) (Admin or Director)
    require_admin_or_director();

    $stmtMod = $db->prepare("SELECT * FROM modules WHERE id = :id LIMIT 1");
    $stmtMod->execute([':id' => $moduleId]);
    $module = $stmtMod->fetch();
    if (!$module) {
        redirect('modules.php?error=Module+not+found');
    }

    $sql = "
        SELECT s.id
        FROM form_submissions s
        JOIN users u ON s.user_id = u.id
        WHERE s.module_id = :mid
    ";
    $params = [':mid' => $moduleId];

    $yearFilter = !empty($_REQUEST['year_id']) ? (int)$_REQUEST['year_id'] : 0;
    if ($yearFilter > 0) {
        $sql .= " AND s.annual_year_id = :yid";
        $params[':yid'] = $yearFilter;
    }

    $status = trim($_REQUEST['status'] ?? '');
    if (in_array($status, ['draft', 'pending_hod', 'returned_by_hod', 'forwarded_to_jdr', 'returned_by_jdr', 'jdr_approved', 'submitted', 'reopened'], true)) {
        $sql .= " AND s.status = :status";
        $params[':status'] = $status;
    }

    $search = trim($_REQUEST['q'] ?? '');
    if ($search !== '') {
        $sql .= " AND (u.full_name LIKE :q OR u.email LIKE :q)";
        $params[':q'] = '%' . $search . '%';
    }

    $sql .= " ORDER BY s.updated_at DESC, s.id DESC";
    $stmtIds = $db->prepare($sql);
    $stmtIds->execute($params);
    $ids = $stmtIds->fetchAll(PDO::FETCH_COLUMN);

    foreach ($ids as $sid) {
        $bundle = get_submission_bundle($db, (int)$sid);
        if ($bundle) {
            $bundles[] = $bundle;
        }
    }

    if (empty($bundles)) {
        redirect('module-submissions.php?module_id=' . $moduleId . '&error=' . urlencode('No submissions available to export for this module.'));
    }

    $docTitle = $module['name'];
    $safeMod = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $module['code']);
    $filename = $safeMod . '_All_Submissions_' . date('Ymd_His') . '.docx';
} else {
    http_response_code(400);
    exit('Invalid export request.');
}

try {
    $generator = new DocxGenerator(APP_NAME);
    $docxBinary = $generator->generateFromBundles($bundles, $docTitle);

    if (ob_get_length()) {
        ob_end_clean();
    }

    header('Content-Description: File Transfer');
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($docxBinary));
    header('Cache-Control: private, must-revalidate');
    header('Pragma: public');

    echo $docxBinary;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    exit('Failed to generate DOCX document: ' . htmlspecialchars($e->getMessage()));
}
