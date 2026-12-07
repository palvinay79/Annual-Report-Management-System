<?php
/**
 * Research Achievement AJAX / Form Submission Handler
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$user = get_current_user_data();
$db = getDb();

$category = trim($_POST['category'] ?? '');
$title = trim($_POST['title'] ?? '');
$facultyName = trim($_POST['faculty_name'] ?? $user['full_name']);
$coAuthors = trim($_POST['co_authors'] ?? '');
$publisher = trim($_POST['publisher_or_agency'] ?? '');
$amount = !empty($_POST['impact_factor_or_amount']) ? (float)$_POST['impact_factor_or_amount'] : null;
$identifier = trim($_POST['identifier_doi_isbn'] ?? '');
$statusStage = trim($_POST['status_or_stage'] ?? 'Published');
$achievementDate = trim($_POST['achievement_date'] ?? date('Y-m-d'));
$deptId = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : ($user['department_id'] ?? 1);

if (empty($title) || empty($category)) {
    redirect('research-achievements.php?error=Title+and+category+are+required');
}

// Ensure active submission record exists for this department
$stmtSub = $db->prepare("SELECT id FROM department_submissions WHERE department_id = :dept_id LIMIT 1");
$stmtSub->execute([':dept_id' => $deptId]);
$subId = $stmtSub->fetchColumn();

if (!$subId) {
    // Create draft submission container
    $stmtCreateSub = $db->prepare("
        INSERT INTO department_submissions (report_id, department_id, submitted_by, status, overview_text)
        VALUES (1, :dept_id, :user_id, 'draft', 'Departmental research achievements compiled.')
    ");
    $stmtCreateSub->execute([
        ':dept_id' => $deptId,
        ':user_id' => $user['id']
    ]);
    $subId = (int)$db->lastInsertId();
}

// Insert research achievement with prepared statements
$stmtInsert = $db->prepare("
    INSERT INTO research_achievements (
        submission_id, department_id, submitted_by, category, title, faculty_name,
        co_authors, publisher_or_agency, impact_factor_or_amount, identifier_doi_isbn,
        status_or_stage, achievement_date
    ) VALUES (
        :submission_id, :dept_id, :submitted_by, :category, :title, :faculty_name,
        :co_authors, :publisher, :amount, :identifier, :status_stage, :achievement_date
    )
");

$success = $stmtInsert->execute([
    ':submission_id' => $subId,
    ':dept_id' => $deptId,
    ':submitted_by' => $user['id'],
    ':category' => $category,
    ':title' => $title,
    ':faculty_name' => $facultyName,
    ':co_authors' => $coAuthors,
    ':publisher' => $publisher,
    ':amount' => $amount,
    ':identifier' => $identifier,
    ':status_stage' => $statusStage,
    ':achievement_date' => $achievementDate
]);

if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
    header('Content-Type: application/json');
    echo json_encode(['status' => $success ? 'success' : 'error']);
    exit;
}

redirect('research-achievements.php?msg=Achievement+added+successfully');
