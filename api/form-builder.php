<?php
/**
 * Admin Form Builder AJAX API
 * Handles drag-and-drop field reordering and field visibility toggles with CSRF + Admin checks.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/form_helpers.php';

header('Content-Type: application/json');

if (!is_logged_in() || !is_admin()) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized: JDR Administrator access required.']);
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
    if ($action === 'reorder_fields') {
        $formId = (int)($payload['form_id'] ?? 0);
        $fieldIds = $payload['field_ids'] ?? [];
        if (!$formId || !is_array($fieldIds) || empty($fieldIds)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid form or field order data.']);
            exit;
        }

        $now = date('Y-m-d H:i:s');
        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE form_fields SET field_order = :ord, updated_at = :uat WHERE id = :id AND form_id = :fid");
        $order = 1;
        foreach ($fieldIds as $fid) {
            $fidInt = (int)$fid;
            if ($fidInt > 0) {
                $stmt->execute([
                    ':ord' => $order++,
                    ':uat' => $now,
                    ':id'  => $fidInt,
                    ':fid' => $formId,
                ]);
            }
        }
        $db->prepare("UPDATE forms SET updated_at = :uat WHERE id = :fid")->execute([':uat' => $now, ':fid' => $formId]);
        $db->commit();

        echo json_encode(['status' => 'success', 'message' => 'Field order saved.']);
        exit;
    }

    if ($action === 'toggle_visibility') {
        $formId  = (int)($payload['form_id'] ?? 0);
        $fieldId = (int)($payload['field_id'] ?? 0);
        if (!$formId || !$fieldId) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Missing field identifier.']);
            exit;
        }

        $stmtGet = $db->prepare("SELECT is_active FROM form_fields WHERE id = :id AND form_id = :fid LIMIT 1");
        $stmtGet->execute([':id' => $fieldId, ':fid' => $formId]);
        $cur = $stmtGet->fetchColumn();
        if ($cur === false) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Field not found.']);
            exit;
        }

        $newState = ((int)$cur === 1) ? 0 : 1;
        $now = date('Y-m-d H:i:s');
        $db->prepare("UPDATE form_fields SET is_active = :st, updated_at = :uat WHERE id = :id AND form_id = :fid")
           ->execute([':st' => $newState, ':uat' => $now, ':id' => $fieldId, ':fid' => $formId]);
        $db->prepare("UPDATE forms SET updated_at = :uat WHERE id = :fid")->execute([':uat' => $now, ':fid' => $formId]);

        echo json_encode([
            'status'    => 'success',
            'is_active' => $newState,
            'message'   => $newState ? 'Field set to Active.' : 'Field set to Inactive (hidden from users).'
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Unsupported action.']);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server error: ' . $e->getMessage()]);
}
