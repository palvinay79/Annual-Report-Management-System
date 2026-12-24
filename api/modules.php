<?php
/**
 * Admin Modules Reorder AJAX API
 * Handles drag-and-drop serial reordering of top-level modules and sub-modules with Admin + CSRF checks.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json');

if (!is_logged_in() || !is_admin()) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized: Administrator access required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
$payload = is_array($jsonBody) ? $jsonBody : $_POST;

$csrfToken = $payload['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!verify_csrf_token($csrfToken)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid or expired CSRF token. Please refresh the page.']);
    exit;
}

$db = getDb();
$action = trim((string)($payload['action'] ?? ''));

try {
    if ($action === 'reorder_modules') {
        $moduleIds = $payload['module_ids'] ?? [];
        if (!is_array($moduleIds) || empty($moduleIds)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid module order data.']);
            exit;
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $moduleIds), static fn($id) => $id > 0)));
        if (empty($cleanIds)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'No valid module IDs supplied.']);
            exit;
        }

        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE modules SET display_order = :ord WHERE id = :id AND parent_id IS NULL");
        $order = 1;
        foreach ($cleanIds as $mid) {
            $stmt->execute([
                ':ord' => $order++,
                ':id'  => $mid,
            ]);
        }
        $db->commit();

        echo json_encode(['status' => 'success', 'message' => 'Module serial order saved.']);
        exit;
    }

    if ($action === 'reorder_submodules') {
        $parentId = (int)($payload['parent_id'] ?? 0);
        $moduleIds = $payload['module_ids'] ?? [];
        if ($parentId <= 0 || !is_array($moduleIds) || empty($moduleIds)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid sub-module order data.']);
            exit;
        }

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $moduleIds), static fn($id) => $id > 0)));
        if (empty($cleanIds)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'No valid sub-module IDs supplied.']);
            exit;
        }

        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE modules SET display_order = :ord WHERE id = :id AND parent_id = :pid");
        $order = 1;
        foreach ($cleanIds as $mid) {
            $stmt->execute([
                ':ord' => $order++,
                ':id'  => $mid,
                ':pid' => $parentId,
            ]);
        }
        $db->commit();

        echo json_encode(['status' => 'success', 'message' => 'Sub-module serial order saved.']);
        exit;
    }

    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Unsupported action.']);
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server error: ' . $e->getMessage()]);
}
