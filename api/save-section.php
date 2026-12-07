<?php
/**
 * Save Section Content Handler (WYSIWYG TinyMCE)
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();

$user = get_current_user_data();
$db = getDb();

$sectionId = !empty($_POST['section_id']) ? (int)$_POST['section_id'] : 0;
$content = $_POST['content_html'] ?? '';

if (!$sectionId) {
    redirect('report-sections.php?error=Invalid+section');
}

// Check if section content already exists
$stmt = $db->prepare("SELECT id FROM section_contents WHERE section_id = :section_id LIMIT 1");
$stmt->execute([':section_id' => $sectionId]);
$contentId = $stmt->fetchColumn();

if ($contentId) {
    $stmtUp = $db->prepare("
        UPDATE section_contents 
        SET content_html = :content, author_id = :author_id, updated_at = datetime('now')
        WHERE id = :id
    ");
    $stmtUp->execute([
        ':content' => $content,
        ':author_id' => $user['id'],
        ':id' => $contentId
    ]);
} else {
    $stmtIns = $db->prepare("
        INSERT INTO section_contents (section_id, department_id, author_id, content_html, status, updated_at)
        VALUES (:section_id, :dept_id, :author_id, :content, 'final', datetime('now'))
    ");
    $stmtIns->execute([
        ':section_id' => $sectionId,
        ':dept_id' => $user['department_id'],
        ':author_id' => $user['id'],
        ':content' => $content
    ]);
}

redirect('report-sections.php?msg=Section+content+saved+successfully');
