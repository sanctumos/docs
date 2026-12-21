<?php
// Sanctum Docs - one-way export: Markdown (saved body_md) and pure-PHP DOCX. No import, no PDF, no dependencies.
// DOCX reuses the renderer's block parser and inline renderer, so what exports matches what View shows.
// Mermaid fences and math ($..$ / $$..$$) are written as monospace source.

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/markdown_render.php';
require_once __DIR__ . '/attachments.php';
require_once __DIR__ . '/audit.php';

const DOCS_EXPORT_FORMATS = ['md', 'docx'];
const DOCS_DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
const DOCS_DOCX_MAX_IMAGE_EMU = 5486400; // 6 inches

/** Document for export: 404 unknown, 409 trashed. @return array<string,mixed> shaped document with body_md */
function docsRequireExportableDocument(PDO $db, int $documentId): array
{
    $row = docsFetchDocumentRow($documentId, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    if ($row['trashed_at'] !== null) {
        throw new DocsConflictException('Document is in the trash.', 'document.trashed');
    }
    return docsShapeDocument($row);
}

/** @return array{body:string,content_type:string,filename:string} */
function docsExportDocument(PDO $db, int $documentId, string $format): array
{
    if (!in_array($format, DOCS_EXPORT_FORMATS, true)) {
        throw new DocsValidationException('format must be one of: ' . implode(', ', DOCS_EXPORT_FORMATS) . '.', 'validation.invalid_format');
    }
    $doc = docsRequireExportableDocument($db, $documentId);
    $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$doc['slug']) ?: 'document';
    if ($format === 'md') {
        return ['body' => (string)$doc['body_md'], 'content_type' => 'text/markdown; charset=utf-8', 'filename' => $slug . '.md'];
    }
    return ['body' => docsBuildDocx($doc, $db), 'content_type' => DOCS_DOCX_MIME, 'filename' => $slug . '.docx'];
}

// ---------------------------------------------------------------- zip (store/deflate, no ext-zip)

/** @param array<string,string> $files path => bytes */
function docsZipBuild(array $files): string
{
    $out = '';
    $central = '';
    $count = 0;
    $dosTime = 0;
    $dosDate = (1 << 5) | 1 | (0 << 9); // 1980-01-01 so output is deterministic
    foreach ($files as $name => $data) {
        $crc = crc32($data);
        $method = 0;
        $payload = $data;
        if (function_exists('gzdeflate') && strlen($data) > 64) {
            $z = gzdeflate($data, 6);
            if ($z !== false && strlen($z) < strlen($data)) {
                $method = 8;
                $payload = $z;
            }
        }
        $offset = strlen($out);
        $nameLen = strlen($name);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $dosTime, $dosDate, $crc, strlen($payload), strlen($data), $nameLen, 0) . $name . $payload;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $dosTime, $dosDate, $crc, strlen($payload), strlen($data), $nameLen, 0, 0, 0, 0, 0, $offset) . $name;
        $count++;
    }
    return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($out), 0);
}

// ---------------------------------------------------------------- DOCX

function docsXml(string $s): string
{
    $s = (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Mutable conversion state: relationships, media and numbering instances. */
function docsDocxState(PDO $db, int $documentId): stdClass
{
    $s = new stdClass();
    $s->db = $db;
    $s->documentId = $documentId;
    $s->rels = [];      // list of ['id'=>, 'type'=>, 'target'=>, 'external'=>bool]
    $s->media = [];     // path => bytes
    $s->imageIds = [];  // attachment id => rId
    $s->nextRel = 10;
    $s->nextNum = 3;    // 1 = bullets, 2 reserved; ordered lists start at 3
    $s->nums = [];      // numId list for ordered lists
    $s->drawingId = 1;
    return $s;
}

function docsDocxRel(stdClass $st, string $type, string $target, bool $external): string
{
    $id = 'rId' . $st->nextRel++;
    $st->rels[] = ['id' => $id, 'type' => $type, 'target' => $target, 'external' => $external];
    return $id;
}

/** @param array<string,bool|string> $fmt b,i,s,mono,link */
function docsDocxRun(string $text, array $fmt): string
{
    if ($text === '') {
        return '';
    }
    $pr = '';
    if (!empty($fmt['link'])) {
        $pr .= '<w:rStyle w:val="Hyperlink"/>';
    }
    if (!empty($fmt['mono'])) {
        $pr .= '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas" w:eastAsia="Consolas"/>';
    }
    $pr .= !empty($fmt['b']) ? '<w:b/>' : '';
    $pr .= !empty($fmt['i']) ? '<w:i/>' : '';
    $pr .= !empty($fmt['s']) ? '<w:strike/>' : '';
    return '<w:r>' . ($pr !== '' ? '<w:rPr>' . $pr . '</w:rPr>' : '') . '<w:t xml:space="preserve">' . docsXml($text) . '</w:t></w:r>';
}

/** Inline Markdown to run XML (reuses the HTML inline renderer, then maps its small tag set to runs). */
function docsDocxInline(string $md, stdClass $st, array $base = []): string
{
    $html = docsMdInline($md, docsMdContext(['mode' => 'admin', 'breaks' => true]));
    $tokens = preg_split('/(<[^>]*>)/', str_replace("<br>\n", '<br>', $html), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    $fmt = $base + ['b' => false, 'i' => false, 's' => false, 'mono' => false, 'link' => false];
    $out = '';
    $stack = [];
    $linkOpen = false;
    $math = null;
    foreach ($tokens as $tok) {
        if ($tok[0] !== '<') {
            $text = str_replace("\n", ' ', html_entity_decode($tok, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($math !== null) {
                $text = $math === 'display' ? '$$' . $text . '$$' : '$' . $text . '$';
            }
            $out .= docsDocxRun($text, $fmt);
            continue;
        }
        if (preg_match('#^<(/?)([a-z0-9]+)([^>]*)>$#i', $tok, $m) !== 1) {
            continue;
        }
        $close = $m[1] === '/';
        $tag = strtolower($m[2]);
        $attrs = $m[3];
        if ($tag === 'br') {
            $out .= '<w:r><w:br/></w:r>';
        } elseif ($tag === 'img') {
            $out .= docsDocxImageFromAttrs($attrs, $st);
        } elseif ($tag === 'a') {
            if ($close) {
                $fmt['link'] = false;
                $out .= $linkOpen ? '</w:hyperlink>' : '';
                $linkOpen = false;
            } elseif (preg_match('/href="([^"]*)"/', $attrs, $hm) === 1) {
                $href = html_entity_decode($hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match('#^(https?:|mailto:)#i', $href) === 1) {
                    $out .= '<w:hyperlink r:id="' . docsDocxRel($st, 'hyperlink', $href, true) . '">';
                    $linkOpen = true;
                    $fmt['link'] = true;
                }
            }
        } elseif ($tag === 'span') {
            if ($close) {
                array_pop($stack);
                $math = null;
                $fmt['mono'] = (bool)($base['mono'] ?? false);
            } else {
                $stack[] = 'span';
                if (str_contains($attrs, 'doc-math')) {
                    $math = str_contains($attrs, 'data-display') ? 'display' : 'inline';
                    $fmt['mono'] = true;
                }
            }
        } else {
            $key = ['strong' => 'b', 'b' => 'b', 'em' => 'i', 'i' => 'i', 'del' => 's', 's' => 's', 'code' => 'mono'][$tag] ?? null;
            if ($key !== null) {
                $fmt[$key] = !$close ? true : ($base[$key] ?? false);
            }
        }
    }
    return $out . ($linkOpen ? '</w:hyperlink>' : '');
}

function docsDocxPlaceholder(string $alt): string
{
    return docsDocxRun('[image' . ($alt !== '' ? ': ' . $alt : '') . ']', ['i' => true]);
}

/** <img> from the inline renderer: embed our own attachments of this document, placeholder otherwise. */
function docsDocxImageFromAttrs(string $attrs, stdClass $st): string
{
    $src = preg_match('/src="([^"]*)"/', $attrs, $sm) === 1 ? html_entity_decode($sm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    $alt = preg_match('/alt="([^"]*)"/', $attrs, $am) === 1 ? html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    if (preg_match('~^/api/get-asset\.php\?id=(\d+)$~', $src, $im) !== 1) {
        return docsDocxPlaceholder($alt !== '' ? $alt : $src);
    }
    $id = (int)$im[1];
    $row = docsFetchAttachmentRow($id, $st->db);
    if ($row === null || (int)$row['document_id'] !== $st->documentId) {
        return docsDocxPlaceholder($alt);
    }
    $path = docsAssetDir() . '/' . basename((string)$row['stored_name']);
    $bytes = is_file($path) ? file_get_contents($path) : false;
    if ($bytes === false) {
        return docsDocxPlaceholder($alt);
    }
    $mime = (string)$row['mime_type'];
    $ext = DOCS_ATTACHMENT_MIME_EXT[$mime] ?? null;
    if ($mime === 'image/webp') { // Word has no WebP: re-encode as PNG when GD can
        $im2 = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if ($im2 === false) {
            return docsDocxPlaceholder($alt);
        }
        imagesavealpha($im2, true);
        ob_start();
        imagepng($im2);
        $bytes = (string)ob_get_clean();
        $ext = 'png';
    }
    $size = @getimagesizefromstring($bytes);
    if ($ext === null || $size === false || $size[0] < 1 || $size[1] < 1) {
        return docsDocxPlaceholder($alt);
    }
    if (!isset($st->imageIds[$id])) {
        $name = 'media/image' . $id . '.' . $ext;
        $st->media['word/' . $name] = $bytes;
        $st->imageIds[$id] = docsDocxRel($st, 'image', $name, false);
    }
    $cx = (int)$size[0] * 9525;
    $cy = (int)$size[1] * 9525;
    if ($cx > DOCS_DOCX_MAX_IMAGE_EMU) {
        $cy = (int)round($cy * DOCS_DOCX_MAX_IMAGE_EMU / $cx);
        $cx = DOCS_DOCX_MAX_IMAGE_EMU;
    }
    $n = $st->drawingId++;
    $descr = docsXml($alt);
    return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
        . '<wp:docPr id="' . $n . '" name="Image ' . $n . '" descr="' . $descr . '"/>'
        . '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>'
        . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
        . '<pic:nvPicPr><pic:cNvPr id="' . $n . '" name="image' . $id . '.' . $ext . '"/><pic:cNvPicPr/></pic:nvPicPr>'
        . '<pic:blipFill><a:blip r:embed="' . $st->imageIds[$id] . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
        . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
        . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
}

function docsDocxPara(string $runs, string $style = '', string $extraPr = ''): string
{
    $pr = ($style !== '' ? '<w:pStyle w:val="' . $style . '"/>' : '') . $extraPr;
    return '<w:p>' . ($pr !== '' ? '<w:pPr>' . $pr . '</w:pPr>' : '') . $runs . '</w:p>';
}

/**
 * @param list<array<string,mixed>> $blocks
 * @param array{indent?:int,numId?:int,ilvl?:int,lead?:string} $ctx
 */
function docsDocxBlocks(array $blocks, stdClass $st, array $ctx = []): string
{
    $indent = (int)($ctx['indent'] ?? 0);
    $ind = static fn(int $left): string => $left > 0 ? '<w:ind w:left="' . $left . '"/>' : '';
    $out = '';
    $first = true;
    foreach ($blocks as $b) {
        // The first paragraph-like block of a list item carries the bullet / number.
        $numPr = '';
        $lead = '';
        if ($first && isset($ctx['numId'])) {
            $numPr = '<w:numPr><w:ilvl w:val="' . (int)$ctx['ilvl'] . '"/><w:numId w:val="' . (int)$ctx['numId'] . '"/></w:numPr>';
            $lead = (string)($ctx['lead'] ?? '');
        }
        switch ($b['t']) {
            case 'h':
                $out .= docsDocxPara(docsDocxInline($b['text'], $st), 'Heading' . min(6, max(1, (int)$b['level'])), $numPr);
                break;
            case 'p':
                if (preg_match('/^\$\$(.+)\$\$$/s', trim($b['text']), $mm) === 1 && !str_contains($mm[1], '$$')) {
                    $out .= docsDocxCode('$$' . trim($mm[1]) . '$$', $indent);
                    break;
                }
                $runs = ($lead !== '' ? docsDocxRun($lead, []) : '') . docsDocxInline($b['text'], $st);
                $out .= docsDocxPara($runs, $numPr !== '' ? 'ListParagraph' : '', $numPr . $ind($indent));
                break;
            case 'hr':
                $out .= docsDocxPara('', '', '<w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="999999"/></w:pBdr>');
                break;
            case 'code':
                $out .= docsDocxCode($b['text'] === '' ? ($b['lang'] === 'mermaid' ? '(empty diagram)' : '') : $b['text'], $indent);
                break;
            case 'quote':
                $out .= docsDocxQuote($b['children'], $st, $indent);
                break;
            case 'list':
                $out .= docsDocxList($b, $st, (int)($ctx['ilvl'] ?? -1) + 1);
                break;
            case 'table':
                $out .= docsDocxTable($b, $st);
                break;
        }
        if (in_array($b['t'], ['h', 'p', 'code'], true)) {
            $first = false;
        }
    }
    return $out;
}

function docsDocxCode(string $text, int $indent): string
{
    $out = '';
    foreach (explode("\n", str_replace("\r", '', $text)) as $line) {
        $out .= docsDocxPara(docsDocxRun($line === '' ? ' ' : $line, ['mono' => true]), 'Code', $indent > 0 ? '<w:ind w:left="' . $indent . '"/>' : '');
    }
    return $out;
}

function docsDocxQuote(array $children, stdClass $st, int $indent): string
{
    $inner = docsDocxBlocks($children, $st, ['indent' => $indent + 540]);
    // Mark quote paragraphs with a left rule by wrapping via style on plain paragraphs only.
    return (string)preg_replace('#<w:p><w:pPr><w:ind w:left="(\d+)"/></w:pPr>#', '<w:p><w:pPr><w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="AAAAAA"/></w:pBdr><w:ind w:left="$1"/></w:pPr>', $inner);
}

function docsDocxList(array $b, stdClass $st, int $level): string
{
    $level = min(8, $level);
    if ($b['ordered']) {
        $numId = $st->nextNum++;
        $st->nums[] = [$numId, (int)$b['start']];
    } else {
        $numId = 1;
    }
    $out = '';
    foreach ($b['items'] as $item) {
        $lead = $item['task'] === null ? '' : ($item['task'] ? "\u{2611} " : "\u{2610} ");
        $children = $item['children'];
        if ($children === []) {
            $children = [['t' => 'p', 'text' => '']];
        }
        $out .= docsDocxBlocks($children, $st, ['numId' => $numId, 'ilvl' => $level, 'lead' => $lead, 'indent' => 720 * ($level + 1)]);
    }
    return $out;
}

function docsDocxTable(array $b, stdClass $st): string
{
    $cell = static function (string $text, string $align, bool $head) use ($st): string {
        $jc = in_array($align, ['left', 'center', 'right'], true) ? '<w:jc w:val="' . $align . '"/>' : '';
        $runs = docsDocxInline($text, $st, ['b' => $head]);
        $shade = $head ? '<w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="EEEEEE"/></w:tcPr>' : '';
        return '<w:tc>' . $shade . docsDocxPara($runs, '', $jc) . '</w:tc>';
    };
    $bd = '';
    foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
        $bd .= '<w:' . $side . ' w:val="single" w:sz="4" w:space="0" w:color="999999"/>';
    }
    $rows = '<w:tr>';
    foreach ($b['head'] as $k => $text) {
        $rows .= $cell($text, (string)($b['align'][$k] ?? ''), true);
    }
    $rows .= '</w:tr>';
    foreach ($b['rows'] as $row) {
        $rows .= '<w:tr>';
        foreach ($row as $k => $text) {
            $rows .= $cell($text, (string)($b['align'][$k] ?? ''), false);
        }
        $rows .= '</w:tr>';
    }
    $cols = max(1, count($b['head']));
    $grid = str_repeat('<w:gridCol w:w="' . intdiv(9000, $cols) . '"/>', $cols);
    return '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>' . $bd . '</w:tblBorders></w:tblPr><w:tblGrid>' . $grid . '</w:tblGrid>' . $rows . '</w:tbl>'
        . docsDocxPara('');
}

function docsDocxStyles(): string
{
    $h = '';
    $sizes = [1 => 40, 2 => 32, 3 => 28, 4 => 26, 5 => 24, 6 => 22];
    foreach ($sizes as $n => $sz) {
        $h .= '<w:style w:type="paragraph" w:styleId="Heading' . $n . '"><w:name w:val="heading ' . $n . '"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'
            . '<w:pPr><w:keepNext/><w:spacing w:before="240" w:after="80"/><w:outlineLvl w:val="' . ($n - 1) . '"/></w:pPr><w:rPr><w:b/><w:sz w:val="' . $sz . '"/></w:rPr></w:style>';
    }
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" w:eastAsia="Calibri"/><w:sz w:val="22"/></w:rPr></w:rPrDefault>'
        . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
        . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
        . $h
        . '<w:style w:type="paragraph" w:styleId="ListParagraph"><w:name w:val="List Paragraph"/><w:basedOn w:val="Normal"/><w:pPr><w:spacing w:after="40"/></w:pPr></w:style>'
        . '<w:style w:type="paragraph" w:styleId="Code"><w:name w:val="Code"/><w:basedOn w:val="Normal"/><w:pPr><w:shd w:val="clear" w:color="auto" w:fill="F3F3F3"/><w:spacing w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>'
        . '<w:rPr><w:rFonts w:ascii="Consolas" w:hAnsi="Consolas" w:cs="Consolas" w:eastAsia="Consolas"/><w:sz w:val="20"/></w:rPr></w:style>'
        . '<w:style w:type="character" w:styleId="Hyperlink"><w:name w:val="Hyperlink"/><w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/></w:rPr></w:style>'
        . '</w:styles>';
}

function docsDocxNumbering(stdClass $st): string
{
    $lvls = static function (string $fmt, string $text): string {
        $o = '';
        for ($i = 0; $i < 9; $i++) {
            $t = $fmt === 'bullet' ? $text : '%' . ($i + 1) . '.';
            $o .= '<w:lvl w:ilvl="' . $i . '"><w:start w:val="1"/><w:numFmt w:val="' . $fmt . '"/><w:lvlText w:val="' . $t . '"/><w:lvlJc w:val="left"/>'
                . '<w:pPr><w:ind w:left="' . (720 * ($i + 1)) . '" w:hanging="360"/></w:pPr></w:lvl>';
        }
        return $o;
    };
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="hybridMultilevel"/>' . $lvls('bullet', "\u{2022}") . '</w:abstractNum>'
        . '<w:abstractNum w:abstractNumId="1"><w:multiLevelType w:val="hybridMultilevel"/>' . $lvls('decimal', '') . '</w:abstractNum>'
        . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>';
    foreach ($st->nums as [$numId, $start]) {
        $x .= '<w:num w:numId="' . $numId . '"><w:abstractNumId w:val="1"/><w:lvlOverride w:ilvl="0"><w:startOverride w:val="' . $start . '"/></w:lvlOverride></w:num>';
    }
    return $x . '</w:numbering>';
}

/** @param array<string,mixed> $doc shaped document incl. body_md @return string .docx bytes */
function docsBuildDocx(array $doc, PDO $db): string
{
    $st = docsDocxState($db, (int)$doc['id']);
    $md = docsMdNormalize((string)$doc['body_md']);
    $blocks = trim($md) === '' ? [] : docsMdParseBlocks(explode("\n", $md), 0);
    $body = docsDocxBlocks($blocks, $st);
    if ($body === '') {
        $body = docsDocxPara('');
    }
    $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
        . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
        . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';
    $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . $ns . '><w:body>' . $body
        . '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr></w:body></w:document>';

    $R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $rels = '<Relationship Id="rId1" Type="' . $R . '/styles" Target="styles.xml"/><Relationship Id="rId2" Type="' . $R . '/numbering" Target="numbering.xml"/>';
    foreach ($st->rels as $r) {
        $rels .= '<Relationship Id="' . $r['id'] . '" Type="' . $R . '/' . $r['type'] . '" Target="' . docsXml($r['target']) . '"' . ($r['external'] ? ' TargetMode="External"' : '') . '/>';
    }
    $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Default Extension="png" ContentType="image/png"/><Default Extension="jpg" ContentType="image/jpeg"/><Default Extension="gif" ContentType="image/gif"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
        . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>';
    $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
        . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:title>' . docsXml((string)$doc['title']) . '</dc:title></cp:coreProperties>';
    $root = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="' . $R . '/officeDocument" Target="word/document.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>';

    return docsZipBuild([
        '[Content_Types].xml' => $types,
        '_rels/.rels' => $root,
        'docProps/core.xml' => $core,
        'word/document.xml' => $document,
        'word/styles.xml' => docsDocxStyles(),
        'word/numbering.xml' => docsDocxNumbering($st),
        'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>',
    ] + $st->media);
}
