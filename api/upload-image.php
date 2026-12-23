<?php
/**
 * Secure Image Upload Endpoint for TinyMCE Rich Text Editor
 * Accepts authenticated POST requests with valid CSRF token.
 * Strictly validates raster images (JPG, PNG, GIF, WEBP) up to 5 MB.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/form_helpers.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in to upload images.']);
    exit;
}

$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
if (!verify_csrf_token($csrfToken)) {
    http_response_code(403);
    echo json_encode(['error' => 'Security token expired. Please refresh the page and try again.']);
    exit;
}

$file = $_FILES['file'] ?? ($_FILES['image'] ?? null);
if (!$file || !is_array($file)) {
    http_response_code(400);
    echo json_encode(['error' => 'No image file received.']);
    exit;
}

if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['error' => 'Image upload failed (code ' . (int)($file['error'] ?? -1) . ').']);
    exit;
}

$maxBytes = 5 * 1024 * 1024; // 5 MB
$size = (int)($file['size'] ?? 0);
if ($size <= 0 || $size > $maxBytes) {
    http_response_code(400);
    echo json_encode(['error' => 'Image must be between 1 byte and 5 MB.']);
    exit;
}

$origName = basename((string)($file['name'] ?? 'image'));
$ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
$allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
if (!in_array($ext, $allowedExts, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Only JPG, PNG, GIF, and WEBP images are allowed.']);
    exit;
}

$tmpPath = (string)($file['tmp_name'] ?? '');
if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && !is_file($tmpPath))) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid uploaded image path.']);
    exit;
}

// Verify actual MIME type and valid image dimensions (blocks SVG/HTML/PHP polyglots)
$allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
$mime = '';
if (function_exists('finfo_open')) {
    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $mime = strtolower((string)@finfo_file($finfo, $tmpPath));
        @finfo_close($finfo);
    }
}
if (!in_array($mime, $allowedMimes, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Uploaded file is not a valid raster image.']);
    exit;
}

$imgInfo = @getimagesize($tmpPath);
if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
    http_response_code(400);
    echo json_encode(['error' => 'Uploaded file could not be verified as an image.']);
    exit;
}

// Normalize extension from verified MIME
$mimeExtMap = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
];
$safeExt = $mimeExtMap[$mime] ?? $ext;

// Ensure /uploads/.htaccess and /uploads/editor/ directory exist
ensure_uploads_security();
$editorDir = UPLOADS_DIR . '/editor';
if (!is_dir($editorDir)) {
    @mkdir($editorDir, 0755, true);
}

$storedName = 'img_' . date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $safeExt;
$relPath = 'uploads/editor/' . $storedName;
$destPath = BASE_PATH . '/' . $relPath;

if (!@move_uploaded_file($tmpPath, $destPath)) {
    if (!@copy($tmpPath, $destPath)) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save uploaded image on server.']);
        exit;
    }
}

echo json_encode([
    'location' => base_url($relPath),
]);
