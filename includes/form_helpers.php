<?php
/**
 * Reusable Dynamic Form Builder & Submission Helpers
 * Supports all 13 field types, server-side validation, XSS protection, and secure file uploads.
 */

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';

define('MAX_UPLOAD_FILE_BYTES', 10 * 1024 * 1024); // 10 MB

const ALLOWED_UPLOAD_EXTENSIONS = [
    'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    'txt', 'csv', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'zip'
];

const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

const ALLOWED_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

function is_image_file_row(?array $fileRow): bool {
    if (!$fileRow) return false;
    $mime = strtolower(trim((string)($fileRow['mime_type'] ?? '')));
    if (in_array($mime, ALLOWED_IMAGE_MIMES, true)) {
        return true;
    }
    $ext = strtolower(pathinfo((string)($fileRow['original_name'] ?? ''), PATHINFO_EXTENSION));
    return in_array($ext, ALLOWED_IMAGE_EXTENSIONS, true);
}

/**
 * Full catalog of the 13 supported dynamic form field types.
 */
function get_field_type_catalog(): array {
    return [
        'text' => [
            'label'           => 'Single Line Text',
            'icon'            => 'bi-fonts',
            'badge'           => 'bg-success-subtle text-success border border-success border-opacity-25',
            'category'        => 'Basic Inputs',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => true,
            'has_default'     => true,
        ],
        'textarea' => [
            'label'           => 'Multi-line Textarea',
            'icon'            => 'bi-card-text',
            'badge'           => 'bg-info-subtle text-info-emphasis border border-info border-opacity-25',
            'category'        => 'Basic Inputs',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => true,
            'has_default'     => true,
        ],
        'number' => [
            'label'           => 'Number',
            'icon'            => 'bi-123',
            'badge'           => 'bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25',
            'category'        => 'Basic Inputs',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => true,
            'has_default'     => true,
        ],
        'email' => [
            'label'           => 'Email',
            'icon'            => 'bi-envelope-at',
            'badge'           => 'bg-primary-subtle text-primary border border-primary border-opacity-25',
            'category'        => 'Basic Inputs',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => true,
            'has_default'     => true,
        ],
        'date' => [
            'label'           => 'Date',
            'icon'            => 'bi-calendar-date',
            'badge'           => 'bg-indigo-subtle text-primary-emphasis border border-primary border-opacity-25',
            'category'        => 'Basic Inputs',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => false,
            'has_default'     => true,
        ],
        'select' => [
            'label'           => 'Dropdown / Select',
            'icon'            => 'bi-menu-button-wide',
            'badge'           => 'bg-danger-subtle text-danger border border-danger border-opacity-25',
            'category'        => 'Choice Fields',
            'is_input'        => true,
            'has_options'     => true,
            'has_placeholder' => true,
            'has_default'     => true,
        ],
        'radio' => [
            'label'           => 'Radio Buttons',
            'icon'            => 'bi-ui-radios',
            'badge'           => 'bg-danger-subtle text-danger-emphasis border border-danger border-opacity-25',
            'category'        => 'Choice Fields',
            'is_input'        => true,
            'has_options'     => true,
            'has_placeholder' => false,
            'has_default'     => true,
        ],
        'checkbox' => [
            'label'           => 'Checkboxes',
            'icon'            => 'bi-check2-square',
            'badge'           => 'bg-success-subtle text-success-emphasis border border-success border-opacity-25',
            'category'        => 'Choice Fields',
            'is_input'        => true,
            'has_options'     => true,
            'has_placeholder' => false,
            'has_default'     => true,
        ],
        'yes_no' => [
            'label'           => 'Yes / No',
            'icon'            => 'bi-toggle-on',
            'badge'           => 'bg-info-subtle text-info-emphasis border border-info border-opacity-25',
            'category'        => 'Choice Fields',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => false,
            'has_default'     => true,
        ],
        'file' => [
            'label'           => 'File Upload',
            'icon'            => 'bi-paperclip',
            'badge'           => 'bg-dark-subtle text-dark border border-dark border-opacity-25',
            'category'        => 'Rich & Media',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => false,
            'has_default'     => false,
        ],
        'image' => [
            'label'           => 'Image Upload',
            'icon'            => 'bi-image',
            'badge'           => 'bg-info-subtle text-info-emphasis border border-info border-opacity-25',
            'category'        => 'Rich & Media',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => false,
            'has_default'     => false,
        ],
        'richtext' => [
            'label'           => 'Rich Text Editor',
            'icon'            => 'bi-textarea-t',
            'badge'           => 'bg-primary text-white',
            'category'        => 'Rich & Media',
            'is_input'        => true,
            'has_options'     => false,
            'has_placeholder' => true,
            'has_default'     => true,
        ],
        'table' => [
            'label'            => 'Data Table (Rows & Columns)',
            'icon'             => 'bi-table',
            'badge'            => 'bg-primary-subtle text-primary border border-primary border-opacity-25',
            'category'         => 'Structured Data',
            'is_input'         => true,
            'has_options'      => false,
            'has_table_config' => true,
            'has_placeholder'  => false,
            'has_default'      => false,
        ],
        'heading' => [
            'label'           => 'Section Heading',
            'icon'            => 'bi-type-h1',
            'badge'           => 'bg-primary text-white',
            'category'        => 'Layout Elements',
            'is_input'        => false,
            'has_options'     => false,
            'has_placeholder' => false,
            'has_default'     => false,
        ],
        'instructions' => [
            'label'           => 'Instructions / Description',
            'icon'            => 'bi-info-square',
            'badge'           => 'bg-secondary text-white',
            'category'        => 'Layout Elements',
            'is_input'        => false,
            'has_options'     => false,
            'has_placeholder' => false,
            'has_default'     => false,
        ],
    ];
}

/**
 * Fetches existing form for a module, or creates a default draft form if none exists.
 */
function get_or_create_module_form(PDO $db, int $moduleId, ?int $adminUserId = null): ?array {
    $stmt = $db->prepare("SELECT * FROM forms WHERE module_id = :mid LIMIT 1");
    $stmt->execute([':mid' => $moduleId]);
    $form = $stmt->fetch();
    if ($form) {
        return $form;
    }

    $stmtMod = $db->prepare("SELECT * FROM modules WHERE id = :mid LIMIT 1");
    $stmtMod->execute([':mid' => $moduleId]);
    $module = $stmtMod->fetch();
    if (!$module) {
        return null;
    }

    $now = date('Y-m-d H:i:s');
    $stmtIns = $db->prepare("
        INSERT INTO forms (module_id, title, description, status, created_by, created_at, updated_at)
        VALUES (:mid, :title, :desc, 'draft', :uid, :cat, :uat)
    ");
    $stmtIns->execute([
        ':mid'   => $moduleId,
        ':title' => $module['name'] . ' Form',
        ':desc'  => $module['description'] ?? '',
        ':uid'   => $adminUserId,
        ':cat'   => $now,
        ':uat'   => $now,
    ]);

    $stmt->execute([':mid' => $moduleId]);
    return $stmt->fetch() ?: null;
}

/**
 * Returns form fields ordered by field_order ASC, id ASC.
 */
function get_form_fields(PDO $db, int $formId, bool $activeOnly = false): array {
    $sql = "SELECT * FROM form_fields WHERE form_id = :fid";
    if ($activeOnly) {
        $sql .= " AND is_active = 1";
    }
    $sql .= " ORDER BY field_order ASC, id ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute([':fid' => $formId]);
    return $stmt->fetchAll();
}

/**
 * Parses stored options (JSON array, newline-separated, or comma-separated) into a clean array of strings.
 */
function parse_field_options(?string $raw): array {
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [];
    }

    // Try JSON array first
    if ($raw[0] === '[') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map(fn($v) => trim((string)$v), $decoded), fn($v) => $v !== ''));
        }
    }

    // Check newline separation
    if (strpos($raw, "\n") !== false || strpos($raw, "\r") !== false) {
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        return array_values(array_filter(array_map('trim', $lines), fn($v) => $v !== ''));
    }

    // Comma separation fallback
    $parts = explode(',', $raw);
    return array_values(array_filter(array_map('trim', $parts), fn($v) => $v !== ''));
}

/**
 * Normalizes user-entered options (newline or comma separated) into clean newline-separated text for DB storage.
 */
function normalize_options_storage(string $raw): string {
    $items = parse_field_options($raw);
    return implode("\n", $items);
}

/**
 * Supported column input types inside a Data Table field.
 */
function get_table_column_types(): array {
    return [
        'text'     => 'Text',
        'textarea' => 'Multi-line',
        'number'   => 'Number',
        'date'     => 'Date',
        'email'    => 'Email',
        'select'   => 'Dropdown',
    ];
}

/**
 * Parses a Data Table field configuration stored as JSON inside form_fields.options.
 * Returns normalized ['columns' => [...], 'default_rows' => int, 'allow_add_rows' => bool, 'show_serial' => bool].
 */
function parse_table_config(?string $raw): array {
    $defaultConfig = [
        'columns'        => [],
        'default_rows'   => 3,
        'allow_add_rows' => true,
        'show_serial'    => true,
    ];
    $raw = trim((string)$raw);
    if ($raw === '') {
        return $defaultConfig;
    }

    $allowedTypes = array_keys(get_table_column_types());
    $decoded = json_decode($raw, true);

    if (is_array($decoded) && isset($decoded['columns']) && is_array($decoded['columns'])) {
        $cols = [];
        $usedKeys = [];
        foreach ($decoded['columns'] as $c) {
            if (!is_array($c)) continue;
            $label = trim((string)($c['label'] ?? ''));
            if ($label === '') continue;

            $baseKey = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', trim((string)($c['key'] ?? $label))));
            $baseKey = trim($baseKey, '_');
            if ($baseKey === '' || is_numeric($baseKey[0])) {
                $baseKey = 'col_' . ($baseKey !== '' ? $baseKey : (count($cols) + 1));
            }
            $baseKey = substr($baseKey, 0, 50);
            $key = $baseKey;
            $suffix = 2;
            while (isset($usedKeys[$key])) {
                $key = $baseKey . '_' . $suffix;
                $suffix++;
            }
            $usedKeys[$key] = true;

            $type = strtolower(trim((string)($c['type'] ?? 'text')));
            if (!in_array($type, $allowedTypes, true)) {
                $type = 'text';
            }

            $opts = [];
            if ($type === 'select') {
                $rawOpts = $c['options'] ?? [];
                if (is_array($rawOpts)) {
                    $opts = array_values(array_filter(array_map(fn($v) => trim((string)$v), $rawOpts), fn($v) => $v !== ''));
                } else {
                    $opts = parse_field_options((string)$rawOpts);
                }
            }

            $cols[] = [
                'key'      => $key,
                'label'    => $label,
                'type'     => $type,
                'options'  => $opts,
                'required' => !empty($c['required']),
            ];
        }

        $defRows = (int)($decoded['default_rows'] ?? 3);
        $defRows = max(1, min(20, $defRows));

        return [
            'columns'        => $cols,
            'default_rows'   => $defRows,
            'allow_add_rows' => !array_key_exists('allow_add_rows', $decoded) || !empty($decoded['allow_add_rows']),
            'show_serial'    => !array_key_exists('show_serial', $decoded) || !empty($decoded['show_serial']),
        ];
    }

    // Fallback: treat newline/comma-separated labels as plain text columns
    $labels = parse_field_options($raw);
    $usedKeys = [];
    foreach ($labels as $idx => $lbl) {
        $baseKey = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $lbl));
        $baseKey = trim($baseKey, '_') ?: ('col_' . ($idx + 1));
        $key = $baseKey;
        $suffix = 2;
        while (isset($usedKeys[$key])) {
            $key = $baseKey . '_' . $suffix++;
        }
        $usedKeys[$key] = true;
        $defaultConfig['columns'][] = [
            'key'      => $key,
            'label'    => $lbl,
            'type'     => 'text',
            'options'  => [],
            'required' => false,
        ];
    }
    return $defaultConfig;
}

/**
 * Validates and normalizes table builder settings submitted from module-builder.php.
 * Returns ['ok' => bool, 'config' => array, 'json' => string, 'error' => string].
 */
function normalize_table_config_from_post(array $postData): array {
    $rawJson = trim((string)($postData['table_config_json'] ?? ''));
    if ($rawJson !== '') {
        $parsed = parse_table_config($rawJson);
    } else {
        $labels   = $postData['table_col_label'] ?? [];
        $keys     = $postData['table_col_key'] ?? [];
        $types    = $postData['table_col_type'] ?? [];
        $options  = $postData['table_col_options'] ?? [];
        $reqs     = $postData['table_col_required'] ?? [];
        $colsRaw  = [];
        if (is_array($labels)) {
            foreach ($labels as $i => $lbl) {
                $lblStr = trim((string)$lbl);
                if ($lblStr === '') continue;
                $colsRaw[] = [
                    'key'      => is_array($keys) ? ($keys[$i] ?? '') : '',
                    'label'    => $lblStr,
                    'type'     => is_array($types) ? ($types[$i] ?? 'text') : 'text',
                    'options'  => is_array($options) ? ($options[$i] ?? '') : '',
                    'required' => is_array($reqs) && !empty($reqs[$i]),
                ];
            }
        }
        $parsed = parse_table_config(json_encode([
            'columns'        => $colsRaw,
            'default_rows'   => (int)($postData['table_default_rows'] ?? 3),
            'allow_add_rows' => !empty($postData['table_allow_add_rows']),
            'show_serial'    => !empty($postData['table_show_serial']),
        ], JSON_UNESCAPED_UNICODE));
    }

    if (empty($parsed['columns'])) {
        return [
            'ok'     => false,
            'config' => $parsed,
            'json'   => '',
            'error'  => 'Please define at least one column for the Data Table.',
        ];
    }

    foreach ($parsed['columns'] as $col) {
        if ($col['type'] === 'select' && empty($col['options'])) {
            return [
                'ok'     => false,
                'config' => $parsed,
                'json'   => '',
                'error'  => 'Please provide at least one dropdown option for column "' . $col['label'] . '".',
            ];
        }
    }

    return [
        'ok'     => true,
        'config' => $parsed,
        'json'   => json_encode($parsed, JSON_UNESCAPED_UNICODE),
        'error'  => '',
    ];
}

/**
 * Decodes stored JSON table rows into a clean list of row arrays keyed by column key.
 */
function parse_table_rows_value($rawValue, array $columns = []): array {
    if (is_array($rawValue)) {
        $rows = $rawValue;
    } else {
        $str = trim((string)$rawValue);
        if ($str === '') {
            return [];
        }
        $rows = json_decode($str, true);
        if (!is_array($rows)) {
            return [];
        }
    }

    $clean = [];
    foreach ($rows as $rowKey => $row) {
        if ($rowKey === '__IDX__' || !is_array($row)) continue;
        $mapped = [];
        if (!empty($columns)) {
            foreach ($columns as $col) {
                $ck = $col['key'];
                $mapped[$ck] = isset($row[$ck]) ? (is_array($row[$ck]) ? '' : trim((string)$row[$ck])) : '';
            }
        } else {
            foreach ($row as $k => $v) {
                $mapped[(string)$k] = is_array($v) ? '' : trim((string)$v);
            }
        }
        $clean[] = $mapped;
    }
    return $clean;
}

/**
 * Renders a submitted Data Table field as a clean bordered responsive HTML table.
 */
function render_table_submission_html(array $field, $rawValue): string {
    $cfg = parse_table_config($field['options'] ?? '');
    $cols = $cfg['columns'];
    $rows = parse_table_rows_value($rawValue, $cols);

    // Filter out totally blank rows for display
    $rows = array_values(array_filter($rows, static function (array $r): bool {
        foreach ($r as $v) {
            if (trim((string)$v) !== '') return true;
        }
        return false;
    }));

    if (empty($cols)) {
        return '<span class="text-muted fst-italic">No table columns configured.</span>';
    }
    if (empty($rows)) {
        return '<span class="text-muted fst-italic">No table entries provided</span>';
    }

    $html = '<div class="arms-data-table-wrap"><div class="table-responsive"><table class="table table-bordered table-sm arms-data-table arms-data-table-readonly align-middle">';
    $html .= '<thead><tr>';
    if (!empty($cfg['show_serial'])) {
        $html .= '<th style="width: 52px;" class="text-center">#</th>';
    }
    foreach ($cols as $col) {
        $html .= '<th>' . htmlspecialchars($col['label']) . '</th>';
    }
    $html .= '</tr></thead><tbody>';

    foreach ($rows as $idx => $row) {
        $html .= '<tr>';
        if (!empty($cfg['show_serial'])) {
            $html .= '<td class="text-center text-muted fw-semibold small">' . ($idx + 1) . '</td>';
        }
        foreach ($cols as $col) {
            $val = trim((string)($row[$col['key']] ?? ''));
            $html .= '<td class="small text-dark">' . ($val !== '' ? nl2br(htmlspecialchars($val)) : '<span class="text-muted">&mdash;</span>') . '</td>';
        }
        $html .= '</tr>';
    }

    $html .= '</tbody></table></div></div>';
    return $html;
}

/**
 * Auto-generates a clean, snake_case field_name unique within a form.
 */
function generate_unique_field_name(PDO $db, int $formId, string $label, ?string $customName = null, ?int $excludeFieldId = null): string {
    $base = trim((string)$customName);
    if ($base === '') {
        $base = $label;
    }

    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $base));
    $slug = trim($slug, '_');
    if ($slug === '' || is_numeric($slug[0])) {
        $slug = 'field_' . $slug;
    }
    $slug = substr($slug, 0, 75);

    $candidate = $slug;
    $suffix = 2;

    while (true) {
        if ($excludeFieldId) {
            $stmt = $db->prepare("SELECT id FROM form_fields WHERE form_id = :fid AND field_name = :fname AND id != :eid LIMIT 1");
            $stmt->execute([':fid' => $formId, ':fname' => $candidate, ':eid' => $excludeFieldId]);
        } else {
            $stmt = $db->prepare("SELECT id FROM form_fields WHERE form_id = :fid AND field_name = :fname LIMIT 1");
            $stmt->execute([':fid' => $formId, ':fname' => $candidate]);
        }

        if (!$stmt->fetchColumn()) {
            return $candidate;
        }
        $candidate = $slug . '_' . $suffix;
        $suffix++;
    }
}

/**
 * Server-side HTML sanitization for Rich Text Editor output to prevent XSS.
 */
function sanitize_rich_html(?string $html): string {
    $html = (string)$html;
    if (trim($html) === '') {
        return '';
    }

    // Remove script, style, iframe, object, embed, form, svg, math tags with their inner contents
    $html = preg_replace('#<(script|style|iframe|object|embed|applet|form|svg|math)\b[^>]*>.*?</\1>#is', '', $html);

    // Strip disallowed tags, keep safe editorial HTML including uploaded images & captions
    $allowedTags = '<p><br><b><strong><i><em><u><s><sub><sup><h1><h2><h3><h4><h5><h6><ul><ol><li><blockquote><pre><code><a><img><figure><figcaption><table><thead><tbody><tfoot><tr><th><td><hr><span><div>';
    $html = strip_tags($html, $allowedTags);

    // Remove dangerous inline event handlers (onclick, onerror, onload, etc.)
    $html = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);

    // Neutralize javascript: / vbscript: / data: URIs in href/src
    $html = preg_replace('/(href|src)\s*=\s*(["\'])\s*(?:javascript|vbscript|data):.*?\2/i', '$1=$2#$2', $html);

    // Strictly sanitize <img> attributes (only safe src/alt/title/width/height/class)
    $html = preg_replace_callback('/<img\b([^>]*)>/i', static function (array $m): string {
        $attrsStr = $m[1];
        $safe = [];
        if (preg_match('/\bsrc\s*=\s*(["\'])([^"\']*)\1/i', $attrsStr, $sm)) {
            $src = trim(html_entity_decode($sm[2], ENT_QUOTES, 'UTF-8'));
            $isHttp = (bool)preg_match('#^https?://#i', $src);
            $isLocalUpload = (bool)preg_match('#^/?(?:[a-z0-9_-]+/)*uploads/editor/[a-zA-Z0-9._-]+$#i', $src);
            if ($isHttp || $isLocalUpload) {
                $safe[] = 'src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"';
            } else {
                return ''; // Drop unsafe or unknown image src
            }
        } else {
            return '';
        }
        if (preg_match('/\balt\s*=\s*(["\'])([^"\']*)\1/i', $attrsStr, $am)) {
            $safe[] = 'alt="' . htmlspecialchars(html_entity_decode($am[2], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '"';
        }
        if (preg_match('/\btitle\s*=\s*(["\'])([^"\']*)\1/i', $attrsStr, $tm)) {
            $safe[] = 'title="' . htmlspecialchars(html_entity_decode($tm[2], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '"';
        }
        if (preg_match('/\bwidth\s*=\s*(["\']?)(\d{1,4})\1/i', $attrsStr, $wm)) {
            $safe[] = 'width="' . (int)$wm[2] . '"';
        }
        if (preg_match('/\bheight\s*=\s*(["\']?)(\d{1,4})\1/i', $attrsStr, $hm)) {
            $safe[] = 'height="' . (int)$hm[2] . '"';
        }
        $safe[] = 'loading="lazy"';
        return '<img ' . implode(' ', $safe) . '>';
    }, $html);

    return trim($html);
}

function format_submission_code(int $id): string {
    return 'SUB-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

function format_file_size(int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}

function get_submission_status_meta(string $status): array {
    switch ($status) {
        case 'jdr_approved':
            return [
                'label' => 'Approved by JDR',
                'badge' => 'bg-success-subtle text-success border border-success border-opacity-25',
                'icon'  => 'bi-patch-check-fill'
            ];
        case 'returned_by_jdr':
            return [
                'label' => 'Returned by JDR',
                'badge' => 'bg-danger-subtle text-danger border border-danger border-opacity-25',
                'icon'  => 'bi-arrow-return-left'
            ];
        case 'forwarded_to_jdr':
            return [
                'label' => 'Pending JDR Approval',
                'badge' => 'bg-primary-subtle text-primary border border-primary border-opacity-25',
                'icon'  => 'bi-send-check-fill'
            ];
        case 'pending_hod':
            return [
                'label' => 'Pending HOD / Incharge',
                'badge' => 'bg-info-subtle text-info-emphasis border border-info border-opacity-25',
                'icon'  => 'bi-hourglass-split'
            ];
        case 'returned_by_hod':
            return [
                'label' => 'Returned by HOD / Incharge',
                'badge' => 'bg-danger-subtle text-danger border border-danger border-opacity-25',
                'icon'  => 'bi-arrow-return-left'
            ];
        case 'submitted':
            return [
                'label' => 'Pending HOD / Incharge',
                'badge' => 'bg-info-subtle text-info-emphasis border border-info border-opacity-25',
                'icon'  => 'bi-hourglass-split'
            ];
        case 'reopened':
            return [
                'label' => 'Reopened by Admin',
                'badge' => 'bg-warning-subtle text-warning-emphasis border border-warning border-opacity-25',
                'icon'  => 'bi-unlock-fill'
            ];
        case 'draft':
        default:
            return [
                'label' => 'Draft',
                'badge' => 'bg-secondary-subtle text-secondary border border-secondary border-opacity-25',
                'icon'  => 'bi-pencil-square'
            ];
    }
}

/**
 * Ensures /uploads/submissions directory exists and blocks direct PHP execution via .htaccess.
 */
function ensure_uploads_security(): string {
    $subDir = UPLOADS_DIR . '/submissions';
    if (!is_dir($subDir)) {
        @mkdir($subDir, 0755, true);
    }

    $htaccess = UPLOADS_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        $rules = "Options -Indexes -ExecCGI\n"
               . "<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n"
               . "<IfModule mod_php8.c>\n    php_flag engine off\n</IfModule>\n"
               . "<FilesMatch \"\\.(php|phtml|php3|php4|php5|php7|php8|phps|cgi|pl|py|sh|exe)$\">\n"
               . "    Require all denied\n"
               . "</FilesMatch>\n";
        @file_put_contents($htaccess, $rules);
    }

    return $subDir;
}

/**
 * Validates an uploaded $_FILES entry for safety, extension, MIME, and size.
 * Returns ['ok' => bool, 'error' => string|null, 'ext' => string, 'mime' => string, 'original_name' => string, 'size' => int]
 */
function validate_uploaded_file(array $file, bool $imagesOnly = false): array {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'no_file' => true, 'error' => null];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errMessages = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds the server upload size limit.',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds the maximum form size limit.',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload folder on server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write uploaded file to disk.',
        ];
        return ['ok' => false, 'error' => $errMessages[$file['error']] ?? 'Unknown file upload error.'];
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        return ['ok' => false, 'error' => 'Uploaded file is empty.'];
    }
    if ($size > MAX_UPLOAD_FILE_BYTES) {
        return ['ok' => false, 'error' => 'File size exceeds maximum allowed limit of 10 MB.'];
    }

    $originalName = basename((string)($file['name'] ?? 'upload'));
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedExts = $imagesOnly ? ALLOWED_IMAGE_EXTENSIONS : ALLOWED_UPLOAD_EXTENSIONS;
    if (!in_array($ext, $allowedExts, true)) {
        return ['ok' => false, 'error' => 'Unsupported file type (.' . htmlspecialchars($ext) . '). Allowed: ' . implode(', ', $allowedExts)];
    }

    $tmpPath = $file['tmp_name'] ?? '';
    if (!is_uploaded_file($tmpPath) && !file_exists($tmpPath)) {
        return ['ok' => false, 'error' => 'Invalid temporary upload path.'];
    }

    $mime = 'application/octet-stream';
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = @finfo_file($finfo, $tmpPath);
            if ($detected) {
                $mime = $detected;
            }
            @finfo_close($finfo);
        }
    }

    // Block dangerous executable/script MIME types regardless of extension
    $blockedMimes = [
        'text/x-php', 'application/x-php', 'application/x-httpd-php',
        'text/html', 'application/javascript', 'text/javascript',
        'application/x-executable', 'application/x-sh', 'application/x-msdownload'
    ];
    if (in_array(strtolower($mime), $blockedMimes, true)) {
        return ['ok' => false, 'error' => 'Security rejection: uploaded file MIME type is not permitted.'];
    }

    if ($imagesOnly) {
        if (!in_array(strtolower($mime), ALLOWED_IMAGE_MIMES, true) || @getimagesize($tmpPath) === false) {
            return ['ok' => false, 'error' => 'Please upload a valid image file (JPG, PNG, GIF, or WEBP).'];
        }
    }

    return [
        'ok'            => true,
        'error'         => null,
        'ext'           => $ext,
        'mime'          => $mime,
        'original_name' => $originalName,
        'size'          => $size,
        'tmp_name'      => $tmpPath,
    ];
}

/**
 * Fetches full submission bundle (submission, user, module, form, ordered fields, values map, files map).
 */
function get_submission_bundle(PDO $db, int $submissionId): ?array {
    $stmt = $db->prepare("
        SELECT s.*,
               u.full_name AS user_name, u.email AS user_email, u.designation AS user_designation,
               u.role AS user_role, u.department_id AS user_department_id,
               COALESCE(d.name, u.department) AS user_department_name,
               d.code AS user_department_code,
               d.reports_to AS user_department_reports_to,
               hod.full_name AS hod_reviewer_name, hod.email AS hod_reviewer_email,
               jdr.full_name AS jdr_reviewer_name, jdr.email AS jdr_reviewer_email,
               m.name AS module_name, m.code AS module_code, m.icon AS module_icon,
               pm.name AS parent_module_name,
               f.title AS form_title, f.description AS form_description, f.status AS form_status,
               ay.year_label AS annual_year_label, ay.is_current AS annual_year_is_current
        FROM form_submissions s
        JOIN users u ON s.user_id = u.id
        LEFT JOIN departments d ON d.id = u.department_id
        LEFT JOIN users hod ON hod.id = s.hod_reviewed_by
        LEFT JOIN users jdr ON jdr.id = s.jdr_reviewed_by
        JOIN modules m ON s.module_id = m.id
        LEFT JOIN modules pm ON pm.id = m.parent_id
        JOIN forms f ON s.form_id = f.id
        LEFT JOIN annual_years ay ON s.annual_year_id = ay.id
        WHERE s.id = :sid
        LIMIT 1
    ");
    $stmt->execute([':sid' => $submissionId]);
    $submission = $stmt->fetch();
    if (!$submission) {
        return null;
    }

    // Fetch all fields for this form (active fields plus any field that has a saved value)
    $stmtFields = $db->prepare("
        SELECT ff.*
        FROM form_fields ff
        WHERE ff.form_id = :fid
          AND (
              ff.is_active = 1
              OR EXISTS (
                  SELECT 1 FROM form_submission_values fsv
                  WHERE fsv.submission_id = :sid AND fsv.field_id = ff.id
              )
              OR EXISTS (
                  SELECT 1 FROM form_submission_files fsf
                  WHERE fsf.submission_id = :sid2 AND fsf.field_id = ff.id
              )
          )
        ORDER BY ff.field_order ASC, ff.id ASC
    ");
    $stmtFields->execute([
        ':fid'  => $submission['form_id'],
        ':sid'  => $submissionId,
        ':sid2' => $submissionId,
    ]);
    $fields = $stmtFields->fetchAll();

    // Values map
    $stmtVals = $db->prepare("SELECT field_id, field_value FROM form_submission_values WHERE submission_id = :sid");
    $stmtVals->execute([':sid' => $submissionId]);
    $values = [];
    foreach ($stmtVals->fetchAll() as $row) {
        $values[(int)$row['field_id']] = $row['field_value'];
    }

    // Files map
    $stmtFiles = $db->prepare("SELECT * FROM form_submission_files WHERE submission_id = :sid ORDER BY id DESC");
    $stmtFiles->execute([':sid' => $submissionId]);
    $files = [];
    foreach ($stmtFiles->fetchAll() as $frow) {
        $fid = (int)$frow['field_id'];
        if (!isset($files[$fid])) {
            $files[$fid] = $frow;
        }
    }

    return [
        'submission' => $submission,
        'fields'     => $fields,
        'values'     => $values,
        'files'      => $files,
    ];
}

/**
 * Formats a stored field value into human-readable plain text (used in tables & DOCX export).
 */
function format_field_value_plain(array $field, $rawValue, ?array $fileRow = null): string {
    $type = $field['field_type'];

    if ($type === 'file' || $type === 'image') {
        if ($fileRow) {
            return $fileRow['original_name'] . ' (' . format_file_size((int)$fileRow['file_size']) . ')';
        }
        return ($rawValue !== null && trim((string)$rawValue) !== '') ? (string)$rawValue : ($type === 'image' ? 'No image uploaded' : 'No file uploaded');
    }

    if ($type === 'checkbox') {
        $arr = json_decode((string)$rawValue, true);
        if (is_array($arr)) {
            $arr = array_filter(array_map('trim', $arr), fn($v) => $v !== '');
            return !empty($arr) ? implode(', ', $arr) : '—';
        }
        return trim((string)$rawValue) !== '' ? (string)$rawValue : '—';
    }

    if ($type === 'richtext') {
        $rawHtml = preg_replace('/<img\b[^>]*>/i', ' [Image Attached] ', (string)$rawValue);
        $text = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], ["\n", "\n", "\n", "\n", "\n"], $rawHtml)), ENT_QUOTES, 'UTF-8');
        $text = preg_replace("/\n{3,}/", "\n\n", trim($text));
        return $text !== '' ? $text : '—';
    }

    if ($type === 'table') {
        $cfg = parse_table_config($field['options'] ?? '');
        $cols = $cfg['columns'];
        $rows = parse_table_rows_value($rawValue, $cols);
        $rows = array_values(array_filter($rows, static function (array $r): bool {
            foreach ($r as $v) {
                if (trim((string)$v) !== '') return true;
            }
            return false;
        }));
        if (empty($rows) || empty($cols)) {
            return '—';
        }
        $lines = [];
        foreach ($rows as $i => $row) {
            $parts = [];
            foreach ($cols as $col) {
                $cv = trim((string)($row[$col['key']] ?? ''));
                $parts[] = $col['label'] . ': ' . ($cv !== '' ? $cv : '—');
            }
            $lines[] = ($i + 1) . '. ' . implode(' | ', $parts);
        }
        return implode("\n", $lines);
    }

    $str = trim((string)$rawValue);
    return $str !== '' ? $str : '—';
}

/**
 * Validates and saves/submits a dynamic user form submission on the server.
 * Returns ['ok' => bool, 'errors' => array, 'submission_id' => int|null, 'status' => string]
 */
function process_user_form_submission(
    PDO $db,
    array $module,
    array $form,
    array $fields,
    int $userId,
    string $submitMode,
    array $postData,
    array $filesData,
    int $annualYearId = 0
): array {
    $catalog = get_field_type_catalog();
    $isFinalSubmit = ($submitMode === 'submit');
    $errors = [];

    // Enforce Current Annual Year only: users cannot submit or edit previous/non-current annual years
    $stmtCurYear = $db->query("SELECT * FROM annual_years WHERE is_current = 1 ORDER BY id DESC LIMIT 1");
    $currentYear = $stmtCurYear ? $stmtCurYear->fetch() : null;
    if (!$currentYear) {
        return [
            'ok'            => false,
            'errors'        => ['No active Annual Year is configured. Please ask the Administrator to set the current Annual Year.'],
            'submission_id' => null,
            'status'        => 'draft',
        ];
    }
    if ($annualYearId <= 0) {
        $annualYearId = (int)$currentYear['id'];
    }
    if ($annualYearId !== (int)$currentYear['id']) {
        return [
            'ok'            => false,
            'errors'        => ['Only the current Annual Year (' . $currentYear['year_label'] . ') can be filled or edited. Previous annual reports are strictly read-only.'],
            'submission_id' => null,
            'status'        => 'submitted',
        ];
    }

    // Look up submitting user's department to decide HOD/Incharge vs direct-to-JDR routing
    $stmtUserDept = $db->prepare("
        SELECT u.department_id, d.code AS dept_code, d.name AS dept_name, d.reports_to AS dept_reports_to
        FROM users u
        LEFT JOIN departments d ON d.id = u.department_id
        WHERE u.id = :uid
        LIMIT 1
    ");
    $stmtUserDept->execute([':uid' => $userId]);
    $userDeptRow = $stmtUserDept->fetch() ?: [];
    $isJdrDeptUser = is_jdr_department(
        !empty($userDeptRow['department_id']) ? (int)$userDeptRow['department_id'] : null,
        $userDeptRow['dept_code'] ?? null,
        $userDeptRow['dept_name'] ?? null,
        $userDeptRow['dept_reports_to'] ?? null
    );

    // Check if submission exists already for this module, user, and annual year
    $stmtEx = $db->prepare("SELECT * FROM form_submissions WHERE module_id = :mid AND user_id = :uid AND annual_year_id = :yid LIMIT 1");
    $stmtEx->execute([':mid' => $module['id'], ':uid' => $userId, ':yid' => $annualYearId]);
    $existingSub = $stmtEx->fetch();

    // Enforce editing lock: once submitted to HOD, pending JDR approval, or approved by JDR, user cannot edit unless returned/reopened
    $lockedStatuses = ['pending_hod', 'forwarded_to_jdr', 'jdr_approved', 'submitted'];
    if ($existingSub && in_array($existingSub['status'], $lockedStatuses, true) && (int)$existingSub['is_editable'] === 0) {
        if ($existingSub['status'] === 'pending_hod' || $existingSub['status'] === 'submitted') {
            $lockMsg = 'This submission has already been submitted to your HOD / Incharge for review and cannot be edited unless returned for revision.';
        } elseif ($existingSub['status'] === 'forwarded_to_jdr') {
            $lockMsg = 'This submission is currently with the JDR Incharge for final approval. Editing is locked.';
        } elseif ($existingSub['status'] === 'jdr_approved') {
            $lockMsg = 'This submission has been approved by the JDR Incharge. Editing is permanently locked.';
        } else {
            $lockMsg = 'This submission has already been submitted and locked. Editing is only allowed if reopened.';
        }
        return [
            'ok'            => false,
            'errors'        => [$lockMsg],
            'submission_id' => (int)$existingSub['id'],
            'status'        => $existingSub['status'],
        ];
    }

    // Enforce global submission deadline lock unless user holds an active Director approval
    $deadlineCheck = is_module_locked_by_deadline($db, $userId, (int)$module['id'], $annualYearId, $existingSub ?: null);
    if ($deadlineCheck['locked']) {
        $extNote = !empty($deadlineCheck['extension_expired'])
            ? ' Your previous Director extension has expired.'
            : '';
        return [
            'ok'            => false,
            'errors'        => ['The report submission deadline (' . format_date($deadlineCheck['deadline']) . ') has passed.' . $extNote . ' This module is locked until the Director approves your late submission request.'],
            'submission_id' => $existingSub ? (int)$existingSub['id'] : null,
            'status'        => $existingSub['status'] ?? 'draft',
        ];
    }

    // Fetch existing files so required file check recognizes previously uploaded files
    $existingFiles = [];
    if ($existingSub) {
        $stmtEf = $db->prepare("SELECT * FROM form_submission_files WHERE submission_id = :sid");
        $stmtEf->execute([':sid' => $existingSub['id']]);
        foreach ($stmtEf->fetchAll() as $ef) {
            $existingFiles[(int)$ef['field_id']] = $ef;
        }
    }

    $cleanedValues = [];
    $validatedUploads = [];
    $filesToRemove = [];

    foreach ($fields as $f) {
        $fid = (int)$f['id'];
        $ftype = $f['field_type'];
        $meta = $catalog[$ftype] ?? null;

        if (!$meta || !$meta['is_input']) {
            continue; // skip heading / instructions
        }

        $isRequired = ((int)$f['is_required'] === 1);
        $label = $f['field_label'];
        $rawVal = $postData[$fid] ?? ($postData[(string)$fid] ?? null);

        // Handle file & image upload validation
        if ($ftype === 'file' || $ftype === 'image') {
            $removeFlag = !empty($_POST['remove_file'][$fid]);
            if ($removeFlag && isset($existingFiles[$fid])) {
                $filesToRemove[] = $fid;
                unset($existingFiles[$fid]);
            }

            $fileInput = $filesData['file_' . $fid] ?? null;
            $hasNewFile = ($fileInput && isset($fileInput['error']) && $fileInput['error'] !== UPLOAD_ERR_NO_FILE);

            if ($hasNewFile) {
                $valFile = validate_uploaded_file($fileInput, $ftype === 'image');
                if (!$valFile['ok']) {
                    $errors[] = "{$label}: " . $valFile['error'];
                } else {
                    $validatedUploads[$fid] = $valFile;
                }
            }

            if ($isFinalSubmit && $isRequired && !$hasNewFile && !isset($existingFiles[$fid])) {
                $errors[] = "{$label} is required. Please upload a valid " . ($ftype === 'image' ? 'image.' : 'file.');
            }
            continue;
        }

        // Handle checkbox arrays
        if ($ftype === 'checkbox') {
            $selected = is_array($rawVal) ? $rawVal : [];
            $allowedOpts = parse_field_options($f['options'] ?? '');
            $filtered = [];
            foreach ($selected as $item) {
                $itemStr = trim((string)$item);
                if ($itemStr !== '' && (empty($allowedOpts) || in_array($itemStr, $allowedOpts, true))) {
                    $filtered[] = $itemStr;
                }
            }
            if ($isFinalSubmit && $isRequired && empty($filtered)) {
                $errors[] = "{$label} requires at least one selection.";
            }
            $cleanedValues[$fid] = json_encode(array_values($filtered), JSON_UNESCAPED_UNICODE);
            continue;
        }

        // Handle structured Data Table arrays
        if ($ftype === 'table') {
            $tblCfg = parse_table_config($f['options'] ?? '');
            $cols = $tblCfg['columns'];
            $inputRows = is_array($rawVal) ? $rawVal : [];
            $savedRows = [];

            foreach ($inputRows as $rKey => $rowArr) {
                if ($rKey === '__IDX__' || !is_array($rowArr)) continue;
                $cleanRow = [];
                $hasAnyData = false;
                foreach ($cols as $col) {
                    $ck = $col['key'];
                    $cellVal = isset($rowArr[$ck]) && !is_array($rowArr[$ck]) ? trim((string)$rowArr[$ck]) : '';
                    $cleanRow[$ck] = $cellVal;
                    if ($cellVal !== '') {
                        $hasAnyData = true;
                    }
                }
                if (!$hasAnyData) {
                    continue; // Ignore completely blank rows
                }
                $rowNum = count($savedRows) + 1;
                if ($isFinalSubmit) {
                    foreach ($cols as $col) {
                        $ck = $col['key'];
                        $cv = $cleanRow[$ck];
                        if (!empty($col['required']) && $cv === '') {
                            $errors[] = "{$label} — Row {$rowNum}: {$col['label']} is required.";
                            continue;
                        }
                        if ($cv !== '') {
                            if ($col['type'] === 'email' && !filter_var($cv, FILTER_VALIDATE_EMAIL)) {
                                $errors[] = "{$label} — Row {$rowNum}: {$col['label']} must be a valid email address.";
                            } elseif ($col['type'] === 'number' && !is_numeric($cv)) {
                                $errors[] = "{$label} — Row {$rowNum}: {$col['label']} must be a valid number.";
                            } elseif ($col['type'] === 'date') {
                                $dt = DateTime::createFromFormat('Y-m-d', $cv);
                                if (!$dt || $dt->format('Y-m-d') !== $cv) {
                                    $errors[] = "{$label} — Row {$rowNum}: {$col['label']} must be a valid date (YYYY-MM-DD).";
                                }
                            } elseif ($col['type'] === 'select' && !empty($col['options']) && !in_array($cv, $col['options'], true)) {
                                $errors[] = "{$label} — Row {$rowNum}: {$col['label']} contains an invalid option.";
                            }
                        }
                    }
                }
                $savedRows[] = $cleanRow;
            }

            if ($isFinalSubmit && $isRequired && empty($savedRows)) {
                $errors[] = "{$label} requires at least one completed row.";
            }

            $cleanedValues[$fid] = json_encode(array_values($savedRows), JSON_UNESCAPED_UNICODE);
            continue;
        }

        // Scalar values
        $valStr = is_array($rawVal) ? '' : trim((string)$rawVal);

        if ($ftype === 'richtext') {
            $valStr = sanitize_rich_html($valStr);
            $hasImg = (bool)preg_match('/<img\b/i', $valStr);
            $plainCheck = trim(strip_tags(str_replace('&nbsp;', ' ', $valStr)));
            if ($isFinalSubmit && $isRequired && $plainCheck === '' && !$hasImg) {
                $errors[] = "{$label} is required.";
            }
            $cleanedValues[$fid] = $valStr;
            continue;
        }

        if ($isFinalSubmit && $isRequired && $valStr === '') {
            $errors[] = "{$label} is required.";
            $cleanedValues[$fid] = $valStr;
            continue;
        }

        // Type-specific validation when non-empty
        if ($valStr !== '') {
            if ($ftype === 'email' && !filter_var($valStr, FILTER_VALIDATE_EMAIL)) {
                $errors[] = "{$label} must be a valid email address.";
            } elseif ($ftype === 'number' && !is_numeric($valStr)) {
                $errors[] = "{$label} must be a valid numeric value.";
            } elseif ($ftype === 'date') {
                $dt = DateTime::createFromFormat('Y-m-d', $valStr);
                if (!$dt || $dt->format('Y-m-d') !== $valStr) {
                    $errors[] = "{$label} must be a valid date (YYYY-MM-DD).";
                }
            } elseif ($ftype === 'yes_no' && !in_array($valStr, ['Yes', 'No'], true)) {
                $errors[] = "{$label} has an invalid option.";
            } elseif (in_array($ftype, ['select', 'radio'], true)) {
                $allowedOpts = parse_field_options($f['options'] ?? '');
                if (!empty($allowedOpts) && !in_array($valStr, $allowedOpts, true)) {
                    $errors[] = "{$label} contains an invalid selection.";
                }
            }
        }

        $cleanedValues[$fid] = $valStr;
    }

    if (!empty($errors)) {
        return [
            'ok'            => false,
            'errors'        => $errors,
            'submission_id' => $existingSub ? (int)$existingSub['id'] : null,
            'status'        => $existingSub['status'] ?? 'draft',
        ];
    }

    $now = date('Y-m-d H:i:s');
    // Nodal Officer in JDR department routes directly to JDR Incharge ('forwarded_to_jdr').
    // Nodal Officer in any other department routes to their department HOD / Incharge ('pending_hod').
    // When saving as draft, keep returned status so reviewer remarks stay highlighted until resubmitted.
    $routedTo = $isJdrDeptUser ? 'jdr' : 'hod';
    if ($isFinalSubmit) {
        $newStatus = $isJdrDeptUser ? 'forwarded_to_jdr' : 'pending_hod';
        $isEditable = 0;
        $submittedAt = $now;
    } else {
        $keepStatuses = ['returned_by_hod', 'returned_by_jdr'];
        $newStatus = ($existingSub && in_array($existingSub['status'], $keepStatuses, true))
            ? $existingSub['status']
            : 'draft';
        $isEditable = 1;
        $submittedAt = $existingSub['submitted_at'] ?? null;
    }

    $db->beginTransaction();
    try {
        if ($existingSub) {
            $subId = (int)$existingSub['id'];
            $stmtUp = $db->prepare("
                UPDATE form_submissions
                SET form_id = :fid, status = :status, is_editable = :edit, submitted_at = :sat, updated_at = :uat
                WHERE id = :id
            ");
            $stmtUp->execute([
                ':fid'    => $form['id'],
                ':status' => $newStatus,
                ':edit'   => $isEditable,
                ':sat'    => $submittedAt,
                ':uat'    => $now,
                ':id'     => $subId,
            ]);
        } else {
            $stmtIns = $db->prepare("
                INSERT INTO form_submissions (form_id, module_id, user_id, annual_year_id, status, is_editable, submitted_at, created_at, updated_at)
                VALUES (:fid, :mid, :uid, :yid, :status, :edit, :sat, :cat, :uat)
            ");
            $stmtIns->execute([
                ':fid'    => $form['id'],
                ':mid'    => $module['id'],
                ':uid'    => $userId,
                ':yid'    => $annualYearId,
                ':status' => $newStatus,
                ':edit'   => $isEditable,
                ':sat'    => $submittedAt,
                ':cat'    => $now,
                ':uat'    => $now,
            ]);
            $subId = (int)$db->lastInsertId();
        }

        // Upsert values for all non-file fields
        $stmtChkVal = $db->prepare("SELECT id FROM form_submission_values WHERE submission_id = :sid AND field_id = :fid LIMIT 1");
        $stmtUpVal  = $db->prepare("UPDATE form_submission_values SET field_value = :val, updated_at = :uat WHERE id = :id");
        $stmtInsVal = $db->prepare("INSERT INTO form_submission_values (submission_id, field_id, field_value, created_at, updated_at) VALUES (:sid, :fid, :val, :cat, :uat)");

        foreach ($cleanedValues as $fid => $val) {
            $stmtChkVal->execute([':sid' => $subId, ':fid' => $fid]);
            $valId = $stmtChkVal->fetchColumn();
            if ($valId) {
                $stmtUpVal->execute([':val' => $val, ':uat' => $now, ':id' => $valId]);
            } else {
                $stmtInsVal->execute([':sid' => $subId, ':fid' => $fid, ':val' => $val, ':cat' => $now, ':uat' => $now]);
            }
        }

        // Handle removed files
        if (!empty($filesToRemove)) {
            $stmtGetRem = $db->prepare("SELECT * FROM form_submission_files WHERE submission_id = :sid AND field_id = :fid");
            $stmtDelRem = $db->prepare("DELETE FROM form_submission_files WHERE submission_id = :sid AND field_id = :fid");
            foreach ($filesToRemove as $rfid) {
                $stmtGetRem->execute([':sid' => $subId, ':fid' => $rfid]);
                foreach ($stmtGetRem->fetchAll() as $oldFile) {
                    $absOld = BASE_PATH . '/' . ltrim($oldFile['file_path'], '/');
                    if (is_file($absOld)) {
                        @unlink($absOld);
                    }
                }
                $stmtDelRem->execute([':sid' => $subId, ':fid' => $rfid]);
            }
        }

        // Handle new validated file uploads
        if (!empty($validatedUploads)) {
            $baseUploadDir = ensure_uploads_security();
            $subFolder = $baseUploadDir . '/' . $subId;
            if (!is_dir($subFolder)) {
                @mkdir($subFolder, 0755, true);
            }

            $stmtOldFile = $db->prepare("SELECT * FROM form_submission_files WHERE submission_id = :sid AND field_id = :fid");
            $stmtDelOld  = $db->prepare("DELETE FROM form_submission_files WHERE submission_id = :sid AND field_id = :fid");
            $stmtInsFile = $db->prepare("
                INSERT INTO form_submission_files (submission_id, field_id, original_name, stored_name, file_path, mime_type, file_size, uploaded_at)
                VALUES (:sid, :fid, :oname, :sname, :fpath, :mime, :fsize, :uat)
            ");

            foreach ($validatedUploads as $fid => $uInfo) {
                // Remove previous file for this field if replaced
                $stmtOldFile->execute([':sid' => $subId, ':fid' => $fid]);
                foreach ($stmtOldFile->fetchAll() as $oldRow) {
                    $absOld = BASE_PATH . '/' . ltrim($oldRow['file_path'], '/');
                    if (is_file($absOld)) {
                        @unlink($absOld);
                    }
                }
                $stmtDelOld->execute([':sid' => $subId, ':fid' => $fid]);

                $storedName = 'f' . $fid . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $uInfo['ext'];
                $relPath = 'uploads/submissions/' . $subId . '/' . $storedName;
                $destPath = BASE_PATH . '/' . $relPath;

                if (!@move_uploaded_file($uInfo['tmp_name'], $destPath)) {
                    // Fallback copy if tested in non-SAPI or CLI environment
                    if (!@copy($uInfo['tmp_name'], $destPath)) {
                        throw new Exception("Unable to store uploaded file for field ID {$fid}.");
                    }
                }

                $stmtInsFile->execute([
                    ':sid'   => $subId,
                    ':fid'   => $fid,
                    ':oname' => $uInfo['original_name'],
                    ':sname' => $storedName,
                    ':fpath' => $relPath,
                    ':mime'  => $uInfo['mime'],
                    ':fsize' => $uInfo['size'],
                    ':uat'   => $now,
                ]);

                // Also sync filename reference in form_submission_values
                $stmtChkVal->execute([':sid' => $subId, ':fid' => $fid]);
                $valId = $stmtChkVal->fetchColumn();
                if ($valId) {
                    $stmtUpVal->execute([':val' => $uInfo['original_name'], ':uat' => $now, ':id' => $valId]);
                } else {
                    $stmtInsVal->execute([':sid' => $subId, ':fid' => $fid, ':val' => $uInfo['original_name'], ':cat' => $now, ':uat' => $now]);
                }
            }
        }

        $db->commit();

        return [
            'ok'            => true,
            'errors'        => [],
            'submission_id' => $subId,
            'status'        => $newStatus,
            'routed_to'     => $routedTo,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return [
            'ok'            => false,
            'errors'        => ['Failed to save submission: ' . $e->getMessage()],
            'submission_id' => $existingSub ? (int)$existingSub['id'] : null,
            'status'        => $existingSub['status'] ?? 'draft',
        ];
    }
}
