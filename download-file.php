<?php
/**
 * Secure Uploaded File Download Endpoint
 * Enforces authentication and ownership/admin permissions before streaming files.
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/form_helpers.php';

require_login();
$user = get_current_user_data();
$db = getDb();

$fileId = !empty($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$fileId) {
    http_response_code(400);
    exit('Invalid file ID.');
}

$stmt = $db->prepare("
    SELECT fsf.*, fs.user_id, fs.module_id, u.department_id AS owner_department_id
    FROM form_submission_files fsf
    JOIN form_submissions fs ON fsf.submission_id = fs.id
    JOIN users u ON u.id = fs.user_id
    WHERE fsf.id = :fid
    LIMIT 1
");
$stmt->execute([':fid' => $fileId]);
$file = $stmt->fetch();

if (!$file) {
    http_response_code(404);
    exit('File record not found.');
}

// Authorization: Admin, JDR Incharge, same-department HOD/Incharge, or owning user
$isOwner   = ((int)$file['user_id'] === (int)$user['id']);
$isSameHod = (is_hod() && !empty($user['department_id']) && (int)$user['department_id'] === (int)$file['owner_department_id']);
if (!is_admin() && !is_jdr() && !$isSameHod && !$isOwner) {
    http_response_code(403);
    exit('Access denied: You do not have permission to download this file.');
}

$absPath = BASE_PATH . '/' . ltrim($file['file_path'], '/');
if (!is_file($absPath) || !is_readable($absPath)) {
    http_response_code(404);
    exit('File is missing from server storage.');
}

$safeName = preg_replace('/[^a-zA-Z0-9._ -]/', '_', $file['original_name']);
$mime = $file['mime_type'] ?: 'application/octet-stream';
$allowInline = (!empty($_GET['inline']) && in_array(strtolower($mime), ALLOWED_IMAGE_MIMES, true));

header('Content-Description: File Transfer');
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . ($allowInline ? 'inline' : 'attachment') . '; filename="' . $safeName . '"');
header('Content-Length: ' . filesize($absPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, must-revalidate');

readfile($absPath);
exit;
