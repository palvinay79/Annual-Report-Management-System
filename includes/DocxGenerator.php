<?php
/**
 * Professional Microsoft Word (.docx) OpenXML Document Generator
 * Zero external library dependencies: uses ZipArchive when available or pure-PHP PKZIP via gzdeflate().
 * Supports single & bulk submission exports with page breaks, tables, headers, footers, and page numbers.
 */

require_once __DIR__ . '/form_helpers.php';
require_once __DIR__ . '/functions.php';

class DocxGenerator {

    private string $portalName;

    public function __construct(string $portalName = APP_NAME) {
        $this->portalName = $portalName;
    }

    /**
     * Generates a .docx binary string for one or multiple submission bundles.
     * For bulk exports ($bundles count > 1), each submission starts on a new page.
     */
    public function generateFromBundles(array $bundles, string $moduleTitle = 'Module Submissions'): string {
        if (empty($bundles)) {
            throw new InvalidArgumentException('No submission data provided for DOCX export.');
        }

        $bodyXml = '';
        $total = count($bundles);

        foreach ($bundles as $index => $bundle) {
            if ($index > 0) {
                // Start each subsequent user's submission on a new page
                $bodyXml .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
            }
            $bodyXml .= $this->buildSubmissionBodyXml($bundle);
        }

        // Document section properties (Letter/A4 with 1-inch margins + Header/Footer refs)
        $sectPr = '<w:sectPr>'
            . '<w:headerReference w:type="default" r:id="rId2"/>'
            . '<w:footerReference w:type="default" r:id="rId3"/>'
            . '<w:pgSz w:w="11906" w:h="16838"/>'
            . '<w:pgMar w:top="1440" w:right="1260" w:bottom="1440" w:left="1260" w:header="720" w:footer="720" w:gutter="0"/>'
            . '</w:sectPr>';

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>' . $bodyXml . $sectPr . '</w:body>'
            . '</w:document>';

        $files = [
            '[Content_Types].xml'          => $this->buildContentTypesXml(),
            '_rels/.rels'                  => $this->buildRootRelsXml(),
            'word/_rels/document.xml.rels' => $this->buildDocumentRelsXml(),
            'word/styles.xml'              => $this->buildStylesXml(),
            'word/header1.xml'             => $this->buildHeaderXml($moduleTitle, $total > 1 ? 'Bulk Submission Export (' . $total . ' records)' : 'Official Submission Record'),
            'word/footer1.xml'             => $this->buildFooterXml(),
            'word/document.xml'            => $documentXml,
        ];

        return $this->createZipBinary($files);
    }

    /**
     * Builds the OpenXML content for a single submission record.
     */
    private function buildSubmissionBodyXml(array $bundle): string {
        $sub    = $bundle['submission'];
        $fields = $bundle['fields'];
        $values = $bundle['values'];
        $files  = $bundle['files'];

        $subCode     = format_submission_code((int)$sub['id']);
        $statusMeta  = get_submission_status_meta($sub['status']);
        $subDate     = !empty($sub['submitted_at']) ? format_datetime($sub['submitted_at']) : 'Not Finalized (Draft)';
        $updatedDate = format_datetime($sub['updated_at']);

        $xml = '';

        // 1. Organization / Portal Overline
        $xml .= '<w:p><w:pPr><w:spacing w:before="0" w:after="40"/></w:pPr>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="1D4ED8"/><w:sz w:val="20"/></w:rPr>'
            . '<w:t>' . $this->x(strtoupper($this->portalName)) . '</w:t></w:r></w:p>';

        // 2. Module Name Heading
        $modDisplay = !empty($sub['parent_module_name'])
            ? ($sub['parent_module_name'] . ' › ' . $sub['module_name'])
            : $sub['module_name'];

        $xml .= '<w:p><w:pPr><w:spacing w:before="0" w:after="80"/><w:pBdr><w:bottom w:val="single" w:sz="12" w:space="6" w:color="1E3A8A"/></w:pBdr></w:pPr>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="0F172A"/><w:sz w:val="34"/></w:rPr>'
            . '<w:t>' . $this->x($modDisplay) . '</w:t></w:r></w:p>';

        // 3. Form Title Subtitle
        $xml .= '<w:p><w:pPr><w:spacing w:before="60" w:after="200"/></w:pPr>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="475569"/><w:sz w:val="21"/></w:rPr>'
            . '<w:t>' . $this->x($sub['form_title']) . '</w:t></w:r></w:p>';

        // 4. Submission Metadata Summary Table
        $annualYearLabel = !empty($sub['annual_year_label']) ? (string)$sub['annual_year_label'] : '—';
        $deptLabel       = !empty($sub['user_department_name']) ? (string)$sub['user_department_name'] : '—';
        $hodReviewer     = !empty($sub['hod_reviewer_name'])
            ? ($sub['hod_reviewer_name'] . (!empty($sub['hod_reviewed_at']) ? ' (' . format_date($sub['hod_reviewed_at']) . ')' : ''))
            : 'Pending HOD Review';
        $hodRemarks      = !empty($sub['hod_remarks']) ? (string)$sub['hod_remarks'] : '—';

        $metaRows = [
            ['Submission ID', $subCode, 'Calendar Report Year', $annualYearLabel],
            ['Workflow Status', $statusMeta['label'], 'Department', $deptLabel],
            ['Nodal Officer', $sub['user_name'] . (!empty($sub['user_designation']) ? ' — ' . $sub['user_designation'] : ''), 'Email', $sub['user_email']],
            ['Module Name', $modDisplay, 'Submission Date', $subDate],
            ['HOD Reviewer', $hodReviewer, 'Last Updated', $updatedDate],
            ['HOD Remarks', $hodRemarks, 'Portal', $this->portalName],
        ];
        $xml .= $this->buildMetadataTableXml($metaRows);

        $xml .= '<w:p><w:pPr><w:spacing w:before="120" w:after="120"/></w:pPr></w:p>';

        // 5. Dynamic Form Content (Grouping Q&A inputs into clean tables between headings/instructions)
        $pendingQaRows = [];

        $flushQaTable = function () use (&$pendingQaRows, &$xml) {
            if (!empty($pendingQaRows)) {
                $xml .= $this->buildQaTableXml($pendingQaRows);
                $xml .= '<w:p><w:pPr><w:spacing w:before="80" w:after="120"/></w:pPr></w:p>';
                $pendingQaRows = [];
            }
        };

        foreach ($fields as $field) {
            $fid   = (int)$field['id'];
            $ftype = $field['field_type'];
            $label = $field['field_label'];

            if ($ftype === 'heading') {
                $flushQaTable();
                $xml .= '<w:p><w:pPr><w:keepNext/><w:spacing w:before="240" w:after="100"/>'
                    . '<w:pBdr><w:bottom w:val="single" w:sz="6" w:space="4" w:color="CBD5E1"/></w:pBdr></w:pPr>'
                    . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="1E3A8A"/><w:sz w:val="26"/></w:rPr>'
                    . '<w:t>' . $this->x($label) . '</w:t></w:r></w:p>';
                continue;
            }

            if ($ftype === 'instructions') {
                $flushQaTable();
                $xml .= '<w:p><w:pPr><w:keepNext/><w:spacing w:before="60" w:after="140"/>'
                    . '<w:shd w:val="clear" w:color="auto" w:fill="F8FAFC"/>'
                    . '<w:pBdr><w:left w:val="single" w:sz="18" w:space="8" w:color="94A3B8"/></w:pBdr>'
                    . '<w:ind w:left="140" w:right="140"/></w:pPr>'
                    . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:i/><w:color w:val="475569"/><w:sz w:val="20"/></w:rPr>'
                    . '<w:t>' . $this->x($label) . '</w:t></w:r></w:p>';
                continue;
            }

            $rawVal  = $values[$fid] ?? null;
            $fileRow = $files[$fid] ?? null;

            if ($ftype === 'richtext') {
                // If rich text is substantial or contains HTML tags, render inside Q&A cell with rich paragraph XML
                $pendingQaRows[] = [
                    'label'   => $label,
                    'help'    => $field['help_text'] ?? '',
                    'type'    => 'richtext',
                    'content' => (string)$rawVal,
                ];
            } elseif ($ftype === 'file' || $ftype === 'image') {
                $emptyMsg = $ftype === 'image' ? 'No image uploaded' : 'No file uploaded';
                $fileText = $fileRow
                    ? ($fileRow['original_name'] . ' [' . format_file_size((int)$fileRow['file_size']) . ' — Uploaded ' . format_datetime($fileRow['uploaded_at']) . ']')
                    : (($rawVal !== null && trim((string)$rawVal) !== '') ? (string)$rawVal : $emptyMsg);
                $pendingQaRows[] = [
                    'label'   => $label,
                    'help'    => $field['help_text'] ?? '',
                    'type'    => 'text',
                    'content' => $fileText,
                ];
            } else {
                $plain = format_field_value_plain($field, $rawVal, $fileRow);
                $pendingQaRows[] = [
                    'label'   => $label,
                    'help'    => $field['help_text'] ?? '',
                    'type'    => 'text',
                    'content' => $plain,
                ];
            }
        }

        $flushQaTable();

        return $xml;
    }

    /**
     * Builds a 4-column styled metadata summary table.
     */
    private function buildMetadataTableXml(array $rows): string {
        $colWidths = [1900, 2793, 1900, 2793]; // Total = 9386 twips (~6.52 in)
        $xml = '<w:tbl><w:tblPr>'
            . '<w:tblW w:w="9386" w:type="dxa"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:left w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:bottom w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:right w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="E2E8F0"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="E2E8F0"/>'
            . '</w:tblBorders>'
            . '<w:tblCellMar><w:top w:w="90" w:type="dxa"/><w:left w:w="130" w:type="dxa"/><w:bottom w:w="90" w:type="dxa"/><w:right w:w="130" w:type="dxa"/></w:tblCellMar>'
            . '</w:tblPr>'
            . '<w:tblGrid>'
            . '<w:gridCol w:w="1900"/><w:gridCol w:w="2793"/><w:gridCol w:w="1900"/><w:gridCol w:w="2793"/>'
            . '</w:tblGrid>';

        foreach ($rows as $r) {
            $xml .= '<w:tr>';
            foreach ($r as $cIdx => $cellText) {
                $isLabel = ($cIdx % 2 === 0);
                $fill = $isLabel ? 'EFF6FF' : 'FFFFFF';
                $color = $isLabel ? '1E3A8A' : '0F172A';
                $boldTag = $isLabel ? '<w:b/>' : '';
                $w = $colWidths[$cIdx];

                $xml .= '<w:tc><w:tcPr><w:tcW w:w="' . $w . '" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $fill . '"/></w:tcPr>'
                    . '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr>'
                    . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/>' . $boldTag . '<w:color w:val="' . $color . '"/><w:sz w:val="19"/></w:rPr>'
                    . '<w:t xml:space="preserve">' . $this->x($cellText) . '</w:t></w:r></w:p></w:tc>';
            }
            $xml .= '</w:tr>';
        }
        $xml .= '</w:tbl>';
        return $xml;
    }

    /**
     * Builds a 2-column Question / Response table.
     */
    private function buildQaTableXml(array $rows): string {
        $labelW = 3286; // ~35%
        $valW   = 6100; // ~65%

        $xml = '<w:tbl><w:tblPr>'
            . '<w:tblW w:w="9386" w:type="dxa"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:left w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:bottom w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:right w:val="single" w:sz="6" w:space="0" w:color="CBD5E1"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="E2E8F0"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="E2E8F0"/>'
            . '</w:tblBorders>'
            . '<w:tblCellMar><w:top w:w="110" w:type="dxa"/><w:left w:w="140" w:type="dxa"/><w:bottom w:w="110" w:type="dxa"/><w:right w:w="140" w:type="dxa"/></w:tblCellMar>'
            . '</w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="' . $labelW . '"/><w:gridCol w:w="' . $valW . '"/></w:tblGrid>';

        // Table Header Row
        $xml .= '<w:tr><w:trPr><w:tblHeader/><w:cantSplit/></w:trPr>'
            . '<w:tc><w:tcPr><w:tcW w:w="' . $labelW . '" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="0F172A"/></w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="FFFFFF"/><w:sz w:val="19"/></w:rPr><w:t>Field / Question</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:tcPr><w:tcW w:w="' . $valW . '" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="0F172A"/></w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="FFFFFF"/><w:sz w:val="19"/></w:rPr><w:t>Submitted Response</w:t></w:r></w:p></w:tc>'
            . '</w:tr>';

        foreach ($rows as $row) {
            // Label Cell
            $labelCell = '<w:tc><w:tcPr><w:tcW w:w="' . $labelW . '" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="F8FAFC"/></w:tcPr>'
                . '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr>'
                . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="1E293B"/><w:sz w:val="20"/></w:rPr>'
                . '<w:t xml:space="preserve">' . $this->x($row['label']) . '</w:t></w:r></w:p>';

            if (!empty($row['help'])) {
                $labelCell .= '<w:p><w:pPr><w:spacing w:before="0" w:after="20"/></w:pPr>'
                    . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:i/><w:color w:val="64748B"/><w:sz w:val="17"/></w:rPr>'
                    . '<w:t xml:space="preserve">' . $this->x($row['help']) . '</w:t></w:r></w:p>';
            }
            $labelCell .= '</w:tc>';

            // Value Cell
            if ($row['type'] === 'richtext') {
                $valParagraphs = $this->htmlToWordParagraphs($row['content']);
            } else {
                $valParagraphs = $this->plainTextToWordParagraphs($row['content']);
            }

            $valCell = '<w:tc><w:tcPr><w:tcW w:w="' . $valW . '" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="FFFFFF"/></w:tcPr>'
                . $valParagraphs
                . '</w:tc>';

            $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>' . $labelCell . $valCell . '</w:tr>';
        }

        $xml .= '</w:tbl>';
        return $xml;
    }

    /**
     * Converts plain multi-line text into clean Word <w:p> blocks.
     */
    private function plainTextToWordParagraphs(string $text): string {
        $text = trim($text);
        if ($text === '') {
            $text = '—';
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $xml = '';
        foreach ($lines as $line) {
            $xml .= '<w:p><w:pPr><w:spacing w:before="20" w:after="40"/></w:pPr>'
                . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="0F172A"/><w:sz w:val="20"/></w:rPr>'
                . '<w:t xml:space="preserve">' . $this->x($line) . '</w:t></w:r></w:p>';
        }
        return $xml;
    }

    /**
     * Converts sanitized TinyMCE HTML into structured Word paragraphs (supporting bold, italic, underline, lists, headings).
     */
    private function htmlToWordParagraphs(string $html): string {
        $clean = sanitize_rich_html($html);
        // Replace embedded <img> tags with a clean readable marker inside DOCX output
        $clean = preg_replace_callback('/<img\b([^>]*)>/i', static function (array $m): string {
            $alt = '';
            if (preg_match('/\balt\s*=\s*(["\'])([^"\']*)\1/i', $m[1], $am) && trim($am[2]) !== '') {
                $alt = ': ' . trim($am[2]);
            }
            return '<p><em>[Attached Image' . htmlspecialchars($alt, ENT_QUOTES, 'UTF-8') . ']</em></p>';
        }, $clean);
        if (trim(strip_tags($clean)) === '') {
            return $this->plainTextToWordParagraphs('—');
        }

        // Convert block elements cleanly via DOMDocument
        if (!class_exists('DOMDocument')) {
            return $this->plainTextToWordParagraphs(strip_tags($clean));
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $prevErr = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $clean . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErr);

        $root = $dom->getElementById('root');
        if (!$root) {
            return $this->plainTextToWordParagraphs(strip_tags($clean));
        }

        $paragraphsXml = '';
        $this->walkBlockNodes($root, $paragraphsXml);

        return $paragraphsXml !== '' ? $paragraphsXml : $this->plainTextToWordParagraphs(strip_tags($clean));
    }

    private function walkBlockNodes(DOMNode $node, string &$out, array $inheritStyle = []): void {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $txt = trim($child->nodeValue);
                if ($txt !== '') {
                    $out .= '<w:p><w:pPr><w:spacing w:before="20" w:after="60"/></w:pPr>'
                        . $this->buildRunXml($child->nodeValue, $inheritStyle) . '</w:p>';
                }
                continue;
            }

            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if (in_array($tag, ['p', 'div', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                $runs = '';
                $style = $inheritStyle;
                $spacingAfter = '80';
                if (in_array($tag, ['h1', 'h2', 'h3', 'h4'], true)) {
                    $style['bold'] = true;
                    $style['size'] = '23';
                    $style['color'] = '1E3A8A';
                    $spacingAfter = '100';
                }
                $this->collectInlineRuns($child, $runs, $style);
                if ($runs !== '') {
                    $ind = ($tag === 'blockquote') ? '<w:ind w:left="360"/>' : '';
                    $out .= '<w:p><w:pPr><w:spacing w:before="30" w:after="' . $spacingAfter . '"/>' . $ind . '</w:pPr>' . $runs . '</w:p>';
                }
            } elseif ($tag === 'ul' || $tag === 'ol') {
                $idx = 1;
                foreach ($child->childNodes as $li) {
                    if ($li->nodeType === XML_ELEMENT_NODE && strtolower($li->nodeName) === 'li') {
                        $prefix = ($tag === 'ol') ? ($idx++ . '. ') : '• ';
                        $runs = $this->buildRunXml($prefix, ['bold' => true]);
                        $this->collectInlineRuns($li, $runs, $inheritStyle);
                        $out .= '<w:p><w:pPr><w:spacing w:before="20" w:after="50"/><w:ind w:left="360" w:hanging="180"/></w:pPr>' . $runs . '</w:p>';
                    }
                }
            } elseif ($tag === 'table') {
                foreach ($child->getElementsByTagName('tr') as $tr) {
                    $cellsText = [];
                    foreach ($tr->childNodes as $cell) {
                        if ($cell->nodeType === XML_ELEMENT_NODE && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                            $cellsText[] = trim($cell->textContent);
                        }
                    }
                    if (!empty($cellsText)) {
                        $out .= '<w:p><w:pPr><w:spacing w:before="20" w:after="40"/></w:pPr>'
                            . $this->buildRunXml(implode('  |  ', $cellsText), $inheritStyle) . '</w:p>';
                    }
                }
            } else {
                $runs = '';
                $this->collectInlineRuns($child, $runs, $inheritStyle);
                if ($runs !== '') {
                    $out .= '<w:p><w:pPr><w:spacing w:before="20" w:after="60"/></w:pPr>' . $runs . '</w:p>';
                }
            }
        }
    }

    private function collectInlineRuns(DOMNode $node, string &$runs, array $style = []): void {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                if ($child->nodeValue !== '') {
                    $runs .= $this->buildRunXml($child->nodeValue, $style);
                }
                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if ($tag === 'br') {
                $runs .= '<w:r><w:br/></w:r>';
                continue;
            }
            $nextStyle = $style;
            if (in_array($tag, ['b', 'strong'], true)) $nextStyle['bold'] = true;
            if (in_array($tag, ['i', 'em'], true))     $nextStyle['italic'] = true;
            if ($tag === 'u')                          $nextStyle['underline'] = true;
            if ($tag === 'a')                          $nextStyle['color'] = '1D4ED8';
            $this->collectInlineRuns($child, $runs, $nextStyle);
        }
    }

    private function buildRunXml(string $text, array $style = []): string {
        $sz    = $style['size'] ?? '20';
        $color = $style['color'] ?? '0F172A';
        $rPr   = '<w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/>';
        if (!empty($style['bold']))      $rPr .= '<w:b/>';
        if (!empty($style['italic']))    $rPr .= '<w:i/>';
        if (!empty($style['underline'])) $rPr .= '<w:u w:val="single"/>';
        $rPr .= '<w:color w:val="' . $color . '"/><w:sz w:val="' . $sz . '"/></w:rPr>';

        return '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $this->x($text) . '</w:t></w:r>';
    }

    private function x(string $str): string {
        return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function buildContentTypesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
            . '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
            . '</Types>';
    }

    private function buildRootRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
    }

    private function buildDocumentRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>'
            . '</Relationships>';
    }

    private function buildStylesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr>'
            . '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'
            . '<w:sz w:val="20"/><w:szCs w:val="20"/>'
            . '</w:rPr></w:rPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
            . '</w:styles>';
    }

    private function buildHeaderXml(string $leftText, string $rightText): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="4" w:space="4" w:color="CBD5E1"/></w:pBdr>'
            . '<w:tabs><w:tab w:val="right" w:pos="9386"/></w:tabs></w:pPr>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:b/><w:color w:val="334155"/><w:sz w:val="17"/></w:rPr>'
            . '<w:t>' . $this->x($this->portalName . ' — ' . $leftText) . '</w:t></w:r>'
            . '<w:r><w:tab/></w:r>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="64748B"/><w:sz w:val="17"/></w:rPr>'
            . '<w:t>' . $this->x($rightText) . '</w:t></w:r>'
            . '</w:p></w:hdr>';
    }

    private function buildFooterXml(): string {
        $generated = date('M d, Y h:i A');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:p><w:pPr><w:pBdr><w:top w:val="single" w:sz="4" w:space="4" w:color="CBD5E1"/></w:pBdr>'
            . '<w:tabs><w:tab w:val="right" w:pos="9386"/></w:tabs></w:pPr>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="64748B"/><w:sz w:val="17"/></w:rPr>'
            . '<w:t xml:space="preserve">Generated on ' . $this->x($generated) . '</w:t></w:r>'
            . '<w:r><w:tab/></w:r>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="64748B"/><w:sz w:val="17"/></w:rPr><w:t xml:space="preserve">Page </w:t></w:r>'
            . '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> PAGE </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r>'
            . '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:color w:val="64748B"/><w:sz w:val="17"/></w:rPr><w:t xml:space="preserve"> of </w:t></w:r>'
            . '<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> NUMPAGES </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r>'
            . '</w:p></w:ftr>';
    }

    /**
     * Packages associative [filename => content] into a valid ZIP archive binary.
     * Uses ZipArchive when installed, or falls back to pure PHP deflate writer.
     */
    private function createZipBinary(array $files): string {
        if (class_exists('ZipArchive')) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'arms_docx_');
            $zip = new ZipArchive();
            if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                foreach ($files as $name => $content) {
                    $zip->addFromString($name, $content);
                }
                $zip->close();
                $bin = file_get_contents($tmpFile);
                @unlink($tmpFile);
                if ($bin !== false) {
                    return $bin;
                }
            }
            @unlink($tmpFile);
        }

        // Pure PHP PKZIP builder using built-in zlib gzdeflate()
        $dataSection = '';
        $centralDir  = '';
        $offset      = 0;
        $entryCount  = 0;

        $dosTime = $this->getDosTime();

        foreach ($files as $filename => $content) {
            $filename = str_replace('\\', '/', $filename);
            $uncLen   = strlen($content);
            $crc      = crc32($content);

            if (function_exists('gzdeflate')) {
                $compData = gzdeflate($content, 6);
                $method   = 8; // Deflate
            } else {
                $compData = $content;
                $method   = 0; // Store
            }
            $compLen = strlen($compData);
            $nameLen = strlen($filename);

            // Local file header
            $localHeader = "\x50\x4b\x03\x04"
                . pack('v', 20)        // Version needed to extract (2.0)
                . pack('v', 0x0800)    // UTF-8 filename flag
                . pack('v', $method)   // Compression method
                . pack('V', $dosTime)  // Mod time & date
                . pack('V', $crc)      // CRC-32
                . pack('V', $compLen)  // Compressed size
                . pack('V', $uncLen)   // Uncompressed size
                . pack('v', $nameLen)  // Filename length
                . pack('v', 0)         // Extra field length
                . $filename;

            $dataSection .= $localHeader . $compData;

            // Central directory header
            $centralHeader = "\x50\x4b\x01\x02"
                . pack('v', 20)        // Version made by
                . pack('v', 20)        // Version needed
                . pack('v', 0x0800)    // Flags
                . pack('v', $method)   // Method
                . pack('V', $dosTime)  // Mod time & date
                . pack('V', $crc)      // CRC-32
                . pack('V', $compLen)  // Compressed size
                . pack('V', $uncLen)   // Uncompressed size
                . pack('v', $nameLen)  // Filename length
                . pack('v', 0)         // Extra length
                . pack('v', 0)         // Comment length
                . pack('v', 0)         // Disk number start
                . pack('v', 0)         // Internal attrs
                . pack('V', 0)         // External attrs
                . pack('V', $offset)   // Relative offset of local header
                . $filename;

            $centralDir .= $centralHeader;
            $offset += strlen($localHeader) + $compLen;
            $entryCount++;
        }

        $cdSize = strlen($centralDir);
        $eocd = "\x50\x4b\x05\x06"
            . pack('v', 0)           // Disk number
            . pack('v', 0)           // Start disk
            . pack('v', $entryCount) // Entries on disk
            . pack('v', $entryCount) // Total entries
            . pack('V', $cdSize)     // Size of central directory
            . pack('V', $offset)     // Offset of central directory
            . pack('v', 0);          // Comment length

        return $dataSection . $centralDir . $eocd;
    }

    private function getDosTime(): int {
        $d = getdate();
        $year  = max(1980, $d['year']) - 1980;
        $month = $d['mon'];
        $day   = $d['mday'];
        $hour  = $d['hours'];
        $min   = $d['minutes'];
        $sec   = (int)($d['seconds'] / 2);

        return ($year << 25) | ($month << 21) | ($day << 16) | ($hour << 11) | ($min << 5) | $sec;
    }
}
