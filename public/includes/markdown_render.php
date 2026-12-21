<?php
// Sanctum Docs - safe, dependency-free Markdown renderer (P4-2).
//
// Shared by /share.php (public reader), the editor Preview (P5-2) and Inbox proposal previews (P5-3).
//
// XSS-safe by construction:
//   * Raw HTML is never passed through. Every byte of user text reaches the output through
//     htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE); the only markup emitted comes from fixed templates.
//   * Every href/src goes through docsSanitizeMarkdownUrl() (allow-list: http, https, mailto for links,
//     #anchors, relative paths) and is attribute-escaped.
//   * Code (fenced blocks and inline spans) is escaped verbatim and never parsed for links, tags or emphasis.
//   * Emphasis uses a CommonMark-style delimiter stack, so generated tags are always well nested.
//   * No wiki links, tags or owner scoping: Docs has none in v1.
//
// Options for docsRenderMarkdown():
//   mode          'public' (default; any unknown value is treated as public) | 'admin'
//   share_token   public mode only: rewrite /api/get-asset.php?id=N to /share.php?token=<token>&asset=N (§11.2).
//                 Ignored in admin mode, which always emits /api/get-asset.php?id=N.
//   breaks        true (default): a single newline inside a paragraph is a <br>. false: CommonMark soft breaks.
//   id_prefix     prefix for heading ids (and for #anchor links). Default ''.
//   collect_toc   true: prepend a <nav class="doc-toc"> built from docsExtractMarkdownToc().
//
// ```mermaid fences and $..$ / $$..$$ math are NOT executed here: they become placeholders holding the escaped
// source (div.doc-mermaid, span.doc-math, div.doc-math-display) for client-side hydration.

const DOCS_MD_MAX_NESTING = 12;

function docsMdEscape(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Valid UTF-8, \n newlines, no control characters other than \t and \n (\x1A/\x1B are our placeholders). */
function docsMdNormalize(string $md): string
{
    if (!mb_check_encoding($md, 'UTF-8')) {
        $md = mb_scrub($md, 'UTF-8');
    }
    $md = str_replace(["\r\n", "\r"], "\n", $md);
    return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $md);
}

/** Expand tabs in the leading whitespace to 4-column stops (indentation logic only ever looks at spaces). */
function docsMdExpandTabs(string $line): string
{
    if (!str_contains($line, "\t")) {
        return $line;
    }
    $lead = strspn($line, " \t");
    $col = 0;
    for ($i = 0; $i < $lead; $i++) {
        $col = $line[$i] === "\t" ? $col + 4 - ($col % 4) : $col + 1;
    }
    return str_repeat(' ', $col) . substr($line, $lead);
}

function docsMdIndent(string $line): int
{
    return strspn($line, ' ');
}

/** Remove up to $n leading spaces. */
function docsMdDedent(string $line, int $n): string
{
    return substr($line, min($n, docsMdIndent($line)));
}

function docsMdIsBlank(string $line): bool
{
    return trim($line) === '';
}

// ---------------------------------------------------------------------------------------------
// URLs
// ---------------------------------------------------------------------------------------------

/**
 * Allow-list URL sanitizer. Returns the (unescaped) URL to emit, or null when it must not be linked.
 *
 * Allowed: http(s)://host…, mailto: (links only), #anchor, relative paths without a scheme (incl.
 * attachment references, rewritten to the share-scoped URL when $shareToken is given). Everything else
 * (javascript:, vbscript:, data:, file:, protocol-relative //host, control characters…) is rejected.
 */
function docsSanitizeMarkdownUrl(string $url, bool $isImage = false, ?string $shareToken = null): ?string
{
    $url = trim($url);
    if (strlen($url) >= 2 && $url[0] === '<' && str_ends_with($url, '>')) {
        $url = trim(substr($url, 1, -1));
    }
    // CommonMark decodes entities in destinations ("&#106;avascript:", "javascript&colon;"): validate the decoded URL.
    $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Browsers silently drop tab/CR/LF inside URLs ("java\tscript:"), so drop them before inspecting the scheme.
    $url = str_replace(["\t", "\n", "\r"], '', $url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]|\x{2028}|\x{2029}/u', str_replace(' ', '', $url)) !== 0) {
        return null; // also rejects invalid UTF-8 (preg_match() === false)
    }
    $url = str_replace(' ', '%20', $url);
    // Protocol-relative and backslash tricks: //evil, \\evil, /\evil, \/evil.
    if (preg_match('#^[\\\\/]{2}#', $url) === 1) {
        return null;
    }
    if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $m) === 1) {
        $scheme = strtolower($m[1]);
        if (($scheme === 'http' || $scheme === 'https') && preg_match('#^https?://[^/\\\\?\#@:]#i', $url) === 1) {
            return $url;
        }
        if ($scheme === 'mailto' && !$isImage && strlen($url) > 7) {
            return $url;
        }
        return null;
    }
    // No valid scheme: a colon before the first / ? # would still be read as a scheme by some parsers.
    $head = substr($url, 0, strcspn($url, '/?#'));
    if (str_contains($head, ':') || str_contains($url, '\\')) {
        return null;
    }
    $assetId = docsMdAssetIdFromUrl($url);
    if ($assetId !== null) {
        if ($shareToken !== null && preg_match('/^[A-Za-z0-9_-]{1,128}$/', $shareToken) === 1) {
            return '/share.php?token=' . $shareToken . '&asset=' . $assetId; // public share scope (§11.2)
        }
        return '/api/get-asset.php?id=' . $assetId; // admin: ACL-gated, never carries a token
    }
    return $url;
}

/**
 * Attachment id when $url is an attachment reference: the admin form /api/get-asset.php?id=N or the public
 * share form /share.php?token=…&asset=N (any token: a body copied from a share page still resolves).
 */
function docsMdAssetIdFromUrl(string $url): ?int
{
    if (preg_match('~^/api/get-asset\.php\?id=(\d{1,18})(?:[&#].*)?$~', $url, $m) === 1
        || preg_match('~^/?share\.php\?token=[A-Za-z0-9_-]{1,128}&(?:amp;)?asset=(\d{1,18})(?:[&#].*)?$~', $url, $m) === 1) {
        $id = (int)$m[1];
        return $id > 0 ? $id : null;
    }
    return null;
}

function docsMdIsExternalUrl(string $url): bool
{
    return preg_match('#^https?://#i', $url) === 1;
}

// ---------------------------------------------------------------------------------------------
// Slugs / TOC
// ---------------------------------------------------------------------------------------------

/** GitHub-style heading slug: lower-case letters, digits, '-' and '_'; whitespace becomes '-'. */
function docsMdSlug(string $text, string $fallback = 'section'): string
{
    $s = mb_strtolower(trim($text), 'UTF-8');
    $s = (string)preg_replace('/[^\p{L}\p{N}\s_-]+/u', '', $s);
    $s = (string)preg_replace('/[\s-]+/u', '-', $s);
    $s = trim($s, '-');
    if (mb_strlen($s) > 80) {
        $s = trim(mb_substr($s, 0, 80), '-');
    }
    return $s === '' ? $fallback : $s;
}

/** Unique (per document) slug: second "Intro" becomes "intro-1", like GitHub. */
function docsMdUniqueSlug(stdClass $ctx, string $text): string
{
    $base = docsMdSlug($text);
    $slug = $base;
    $n = 0;
    while (isset($ctx->slugs[$slug])) {
        $slug = $base . '-' . (++$n);
    }
    $ctx->slugs[$slug] = true;
    return $slug;
}

/**
 * Headings in document order with the exact ids docsRenderMarkdown() assigns.
 *
 * @return list<array{level:int,text:string,id:string}>
 */
function docsExtractMarkdownToc(string $markdown, array $opts = []): array
{
    $ctx = docsMdContext($opts);
    $toc = [];
    $walk = static function (array $blocks) use (&$walk, &$toc, $ctx): void {
        foreach ($blocks as $b) {
            if ($b['t'] === 'h') {
                $text = docsMdPlainText($b['text'], $ctx);
                $toc[] = ['level' => $b['level'], 'text' => $text, 'id' => $ctx->idPrefix . docsMdUniqueSlug($ctx, $text)];
            } elseif ($b['t'] === 'quote') {
                $walk($b['children']);
            } elseif ($b['t'] === 'list') {
                foreach ($b['items'] as $item) {
                    $walk($item['children']);
                }
            }
        }
    };
    $walk(docsMdParseBlocks(explode("\n", docsMdNormalize($markdown)), 0));
    return $toc;
}

// ---------------------------------------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------------------------------------

function docsMdContext(array $opts): stdClass
{
    $ctx = new stdClass();
    $ctx->admin = ($opts['mode'] ?? 'public') === 'admin';
    $token = $opts['share_token'] ?? null;
    $ctx->token = !$ctx->admin && is_string($token) && $token !== '' ? $token : null;
    $ctx->breaks = !array_key_exists('breaks', $opts) || (bool)$opts['breaks'];
    $prefix = (string)($opts['id_prefix'] ?? '');
    $ctx->idPrefix = preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', $prefix) === 1 ? $prefix : '';
    $ctx->slugs = [];
    $ctx->ph = [];
    return $ctx;
}

/** Render Markdown to sanitized HTML (block-level fragment, no wrapper element). */
function docsRenderMarkdown(string $markdown, array $opts = []): string
{
    $md = docsMdNormalize($markdown);
    if (trim($md) === '') {
        return '';
    }
    $ctx = docsMdContext($opts);
    $html = docsMdRenderBlocks(docsMdParseBlocks(explode("\n", $md), 0), $ctx, false);
    if (!empty($opts['collect_toc'])) {
        $toc = docsExtractMarkdownToc($md, $opts);
        if ($toc !== []) {
            $items = '';
            foreach ($toc as $h) {
                $items .= '<li class="doc-toc-l' . $h['level'] . '"><a href="#' . docsMdEscape($h['id']) . '">'
                    . docsMdEscape($h['text']) . '</a></li>';
            }
            $html = '<nav class="doc-toc" aria-label="Table of contents"><ol>' . $items . "</ol></nav>\n" . $html;
        }
    }
    return $html;
}

// ---------------------------------------------------------------------------------------------
// Block parser
// ---------------------------------------------------------------------------------------------

const DOCS_MD_RE_FENCE = '/^( {0,3})(`{3,}|~{3,})[ \t]*(.*)$/';
const DOCS_MD_RE_ATX = '/^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$/';
const DOCS_MD_RE_HR = '/^ {0,3}(?:(?:\*[ \t]*){3,}|(?:-[ \t]*){3,}|(?:_[ \t]*){3,})$/';
const DOCS_MD_RE_QUOTE = '/^ {0,3}> ?(.*)$/';
const DOCS_MD_RE_LIST = '/^( *)([-*+]|\d{1,9}[.)])(?:([ \t]+)(.*))?$/';
const DOCS_MD_RE_TABLE_DELIM = '/^ {0,3}\|?[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/';
const DOCS_MD_RE_SETEXT = '/^ {0,3}(=+|-+)[ \t]*$/';

/** @return array{indent:int,fence:string,info:string}|null */
function docsMdFenceOpen(string $line): ?array
{
    if (preg_match(DOCS_MD_RE_FENCE, $line, $m) !== 1) {
        return null;
    }
    if ($m[2][0] === '`' && str_contains($m[3], '`')) {
        return null;
    }
    return ['indent' => strlen($m[1]), 'fence' => $m[2], 'info' => trim($m[3])];
}

/** @return array{indent:int,marker:string,ordered:bool,key:string,start:int,content:string,width:int}|null */
function docsMdListItem(string $line): ?array
{
    if (preg_match(DOCS_MD_RE_LIST, $line, $m) !== 1) {
        return null;
    }
    $indent = strlen($m[1]);
    $marker = $m[2];
    $ordered = ctype_digit($marker[0]);
    $spaces = strlen($m[3] ?? '');
    $content = $m[4] ?? '';
    // Content starting 5+ columns after the marker is indented code in CommonMark; treat as one space.
    $width = $indent + strlen($marker) + (($spaces >= 1 && $spaces <= 4 && $content !== '') ? $spaces : 1);
    if ($spaces > 4 && $content !== '') {
        $content = str_repeat(' ', $spaces - 1) . $content;
    }
    return [
        'indent' => $indent,
        'marker' => $marker,
        'ordered' => $ordered,
        'key' => $ordered ? 'o' . substr($marker, -1) : 'u' . $marker,
        'start' => $ordered ? (int)substr($marker, 0, -1) : 1,
        'content' => $content,
        'width' => $width,
    ];
}

/** @return list<string> */
function docsMdSplitRow(string $line): array
{
    $line = trim($line);
    if (str_starts_with($line, '|')) {
        $line = substr($line, 1);
    }
    if (str_ends_with($line, '|') && !str_ends_with($line, '\\|')) {
        $line = substr($line, 0, -1);
    }
    $cells = preg_split('/(?<!\\\\)\|/', $line) ?: [$line];
    return array_map(static fn(string $c): string => str_replace('\\|', '|', trim($c)), $cells);
}

/** Alignments when $line + $next open a GFM table, else null. @return list<string>|null */
function docsMdTableStart(string $line, ?string $next): ?array
{
    if ($next === null || !str_contains($line, '|') || !str_contains($next, '|')
        || preg_match(DOCS_MD_RE_TABLE_DELIM, $next) !== 1) {
        return null;
    }
    $delims = docsMdSplitRow($next);
    if (count($delims) !== count(docsMdSplitRow($line))) {
        return null;
    }
    return array_map(static function (string $d): string {
        $l = str_starts_with($d, ':');
        $r = str_ends_with($d, ':');
        return $l && $r ? 'center' : ($r ? 'right' : ($l ? 'left' : ''));
    }, $delims);
}

/** Can $line (followed by $next) interrupt a paragraph? */
function docsMdInterrupts(string $line, ?string $next, int $depth): bool
{
    if (docsMdFenceOpen($line) !== null || preg_match(DOCS_MD_RE_ATX, $line) === 1 || preg_match(DOCS_MD_RE_HR, $line) === 1) {
        return true;
    }
    if ($depth < DOCS_MD_MAX_NESTING && preg_match(DOCS_MD_RE_QUOTE, $line) === 1) {
        return true;
    }
    $li = $depth < DOCS_MD_MAX_NESTING ? docsMdListItem($line) : null;
    if ($li !== null && $li['indent'] <= 3 && trim($li['content']) !== '' && (!$li['ordered'] || $li['start'] === 1)) {
        return true;
    }
    return docsMdTableStart($line, $next) !== null;
}

/**
 * @param list<string> $lines
 * @return list<array<string,mixed>>
 */
function docsMdParseBlocks(array $lines, int $depth): array
{
    $blocks = [];
    $n = count($lines);
    $i = 0;
    $nested = $depth < DOCS_MD_MAX_NESTING;
    while ($i < $n) {
        $raw = $lines[$i];
        $line = docsMdExpandTabs($raw);
        if (docsMdIsBlank($line)) {
            $i++;
            continue;
        }

        // Fenced code: everything up to the matching fence (or the end) is literal.
        if (($f = docsMdFenceOpen($line)) !== null) {
            $code = [];
            $i++;
            $closer = '/^ {0,3}' . preg_quote($f['fence'][0], '/') . '{' . strlen($f['fence']) . ',}[ \t]*$/';
            while ($i < $n && preg_match($closer, docsMdExpandTabs($lines[$i])) !== 1) {
                $code[] = (string)preg_replace('/^ {0,' . $f['indent'] . '}/', '', $lines[$i]);
                $i++;
            }
            $i++; // skip the closing fence (no-op past the end)
            $lang = (string)preg_replace('/[^A-Za-z0-9_+#.-]/', '', explode(' ', $f['info'])[0]);
            $blocks[] = ['t' => 'code', 'lang' => substr($lang, 0, 40), 'text' => implode("\n", $code)];
            continue;
        }

        if (preg_match(DOCS_MD_RE_ATX, $line, $m) === 1) {
            $blocks[] = ['t' => 'h', 'level' => strlen($m[1]), 'text' => trim($m[2] ?? '')];
            $i++;
            continue;
        }

        if (preg_match(DOCS_MD_RE_HR, $line) === 1) {
            $blocks[] = ['t' => 'hr'];
            $i++;
            continue;
        }

        if ($nested && preg_match(DOCS_MD_RE_QUOTE, $line) === 1) {
            $inner = [];
            while ($i < $n) {
                $l = docsMdExpandTabs($lines[$i]);
                if (preg_match(DOCS_MD_RE_QUOTE, $l, $qm) === 1) {
                    $inner[] = $qm[1];
                } elseif (!docsMdIsBlank($l) && !docsMdIsBlank((string)end($inner))
                    && !docsMdInterrupts($l, $lines[$i + 1] ?? null, $depth)) {
                    $inner[] = ltrim($l); // lazy paragraph continuation
                } else {
                    break;
                }
                $i++;
            }
            $blocks[] = ['t' => 'quote', 'children' => docsMdParseBlocks($inner, $depth + 1)];
            continue;
        }

        if ($nested && ($li = docsMdListItem($line)) !== null && $li['indent'] <= 3) {
            [$block, $i] = docsMdParseList($lines, $i, $li, $depth);
            $blocks[] = $block;
            continue;
        }

        if (($align = docsMdTableStart($line, $lines[$i + 1] ?? null)) !== null) {
            $cols = count($align);
            $head = docsMdSplitRow($line);
            $rows = [];
            $i += 2;
            while ($i < $n) {
                $l = docsMdExpandTabs($lines[$i]);
                if (docsMdIsBlank($l) || !str_contains($l, '|') || docsMdInterrupts($l, null, $depth)) {
                    break;
                }
                $rows[] = array_pad(array_slice(docsMdSplitRow($l), 0, $cols), $cols, '');
                $i++;
            }
            $blocks[] = ['t' => 'table', 'align' => $align, 'head' => $head, 'rows' => $rows];
            continue;
        }

        // Paragraph (possibly turned into a setext heading by a following ===/--- line).
        $para = [ltrim($line)];
        $i++;
        $heading = 0;
        while ($i < $n) {
            $l = docsMdExpandTabs($lines[$i]);
            if (docsMdIsBlank($l)) {
                break;
            }
            if (preg_match(DOCS_MD_RE_SETEXT, $l, $sm) === 1) {
                $heading = $sm[1][0] === '=' ? 1 : 2;
                $i++;
                break;
            }
            if (docsMdInterrupts($l, $lines[$i + 1] ?? null, $depth)) {
                break;
            }
            $para[] = ltrim($l);
            $i++;
        }
        $blocks[] = $heading > 0
            ? ['t' => 'h', 'level' => $heading, 'text' => trim(implode(' ', $para))]
            : ['t' => 'p', 'text' => rtrim(implode("\n", $para))];
    }
    return $blocks;
}

/**
 * Parse a list starting at $lines[$i] (whose item is $first).
 *
 * @param list<string> $lines
 * @return array{0:array<string,mixed>,1:int}
 */
function docsMdParseList(array $lines, int $i, array $first, int $depth): array
{
    $n = count($lines);
    $items = [];
    $loose = false;
    $li = $first;
    while ($li !== null) {
        $inner = [$li['content']];
        $i++;
        $sawBlank = false;
        while ($i < $n) {
            $l = docsMdExpandTabs($lines[$i]);
            if (docsMdIsBlank($l)) {
                $inner[] = '';
                $sawBlank = true;
                $i++;
                continue;
            }
            if (docsMdIndent($l) >= $li['width']) {
                $dedented = docsMdDedent($l, $li['width']);
                if ($sawBlank && docsMdIndent($dedented) === 0 && count(array_filter($inner, static fn($x) => !docsMdIsBlank($x))) > 0) {
                    $loose = true; // blank line between two direct children of this item
                }
                $inner[] = $dedented;
                $sawBlank = false;
                $i++;
                continue;
            }
            if (!$sawBlank && !docsMdIsBlank((string)end($inner)) && docsMdListItem($l) === null
                && !docsMdInterrupts($l, $lines[$i + 1] ?? null, $depth)) {
                $inner[] = ltrim($l); // lazy continuation
                $i++;
                continue;
            }
            break;
        }
        while ($inner !== [] && docsMdIsBlank((string)end($inner))) {
            array_pop($inner);
        }
        $task = null;
        if (preg_match('/^\[([ xX])\](?:[ \t]+(.*))?$/s', $inner[0] ?? '', $tm) === 1) {
            $task = $tm[1] !== ' ';
            $inner[0] = $tm[2] ?? '';
        }
        $items[] = ['task' => $task, 'children' => docsMdParseBlocks($inner, $depth + 1)];

        // Next sibling: same list type, a marker that is not nested inside the previous item.
        $next = null;
        if ($i < $n) {
            $cand = docsMdListItem(docsMdExpandTabs($lines[$i]));
            if ($cand !== null && $cand['key'] === $first['key'] && $cand['indent'] < $li['width'] && $cand['indent'] <= 3 + $first['indent']) {
                $next = $cand;
                if ($sawBlank) {
                    $loose = true;
                }
            }
        }
        $li = $next;
    }
    return [[
        't' => 'list',
        'ordered' => $first['ordered'],
        'start' => $first['start'],
        'tight' => !$loose,
        'items' => $items,
    ], $i];
}

// ---------------------------------------------------------------------------------------------
// Block renderer
// ---------------------------------------------------------------------------------------------

/** @param list<array<string,mixed>> $blocks */
function docsMdRenderBlocks(array $blocks, stdClass $ctx, bool $tight, string $prefix = ''): string
{
    $out = [];
    foreach ($blocks as $idx => $b) {
        $lead = $idx === 0 ? $prefix : '';
        switch ($b['t']) {
            case 'p':
                if (preg_match('/^\$\$(.+)\$\$$/s', trim($b['text']), $mm) === 1 && !str_contains($mm[1], '$$')) {
                    $out[] = $lead . '<div class="doc-math-display">' . docsMdEscape(trim($mm[1])) . '</div>';
                    break;
                }
                $inline = docsMdInline($b['text'], $ctx);
                $out[] = $tight ? $lead . $inline : '<p>' . $lead . $inline . '</p>';
                break;
            case 'h':
                $id = $ctx->idPrefix . docsMdUniqueSlug($ctx, docsMdPlainText($b['text'], $ctx));
                $out[] = $lead . '<h' . $b['level'] . ' id="' . docsMdEscape($id) . '">' . docsMdInline($b['text'], $ctx) . '</h' . $b['level'] . '>';
                break;
            case 'hr':
                $out[] = $lead . '<hr>';
                break;
            case 'code':
                if (strtolower($b['lang']) === 'mermaid') {
                    $out[] = $lead . '<div class="doc-mermaid" data-diagram="mermaid"><pre class="doc-mermaid-src"><code>'
                        . ($b['text'] === '' ? '(empty diagram)' : docsMdEscape($b['text'])) . '</code></pre></div>';
                    break;
                }
                $class = $b['lang'] !== '' ? ' class="language-' . docsMdEscape($b['lang']) . '"' : '';
                $data = $b['lang'] !== '' ? ' data-lang="' . docsMdEscape($b['lang']) . '"' : '';
                $body = $b['text'] === '' ? '' : docsMdEscape($b['text']) . "\n";
                $out[] = $lead . '<pre class="md-code"' . $data . '><code' . $class . '>' . $body . '</code></pre>';
                break;
            case 'quote':
                $out[] = $lead . "<blockquote>\n" . docsMdRenderBlocks($b['children'], $ctx, false) . "\n</blockquote>";
                break;
            case 'list':
                $out[] = $lead . docsMdRenderList($b, $ctx);
                break;
            case 'table':
                $out[] = $lead . docsMdRenderTable($b, $ctx);
                break;
        }
    }
    return implode("\n", $out);
}

/** @param array<string,mixed> $b */
function docsMdRenderList(array $b, stdClass $ctx): string
{
    $hasTask = false;
    $lis = [];
    foreach ($b['items'] as $item) {
        $prefix = '';
        $cls = '';
        if ($item['task'] !== null) {
            $hasTask = true;
            $cls = ' class="task-list-item"';
            $prefix = '<input type="checkbox" class="task-list-item-checkbox" disabled'
                . ($item['task'] ? ' checked aria-label="Completed task"' : ' aria-label="Open task"') . '> ';
        }
        $children = $item['children'];
        if ($prefix !== '' && ($children === [] || $children[0]['t'] !== 'p')) {
            $body = rtrim($prefix) . ($children === [] ? '' : "\n" . docsMdRenderBlocks($children, $ctx, $b['tight']));
        } else {
            $body = docsMdRenderBlocks($children, $ctx, $b['tight'], $prefix);
        }
        $lis[] = '<li' . $cls . '>' . $body . '</li>';
    }
    $tag = $b['ordered'] ? 'ol' : 'ul';
    $attrs = $b['ordered'] && $b['start'] !== 1 ? ' start="' . (int)$b['start'] . '"' : '';
    if ($hasTask) {
        $attrs .= ' class="contains-task-list"';
    }
    return '<' . $tag . $attrs . ">\n" . implode("\n", $lis) . "\n</" . $tag . '>';
}

/** @param array<string,mixed> $b */
function docsMdRenderTable(array $b, stdClass $ctx): string
{
    $cell = static function (string $tag, string $text, string $align) use ($ctx): string {
        $cls = $align !== '' ? ' class="md-align-' . $align . '"' : '';
        return '<' . $tag . $cls . '>' . docsMdInline($text, $ctx) . '</' . $tag . '>';
    };
    $head = '';
    foreach ($b['head'] as $k => $text) {
        $head .= $cell('th', $text, $b['align'][$k]);
    }
    $body = '';
    foreach ($b['rows'] as $row) {
        $tr = '';
        foreach ($row as $k => $text) {
            $tr .= $cell('td', $text, $b['align'][$k]);
        }
        $body .= '<tr>' . $tr . "</tr>\n";
    }
    return '<div class="md-table-wrap"><table><thead><tr>' . $head . "</tr></thead>\n"
        . ($body !== '' ? "<tbody>\n" . $body . '</tbody>' : '') . '</table></div>';
}

// ---------------------------------------------------------------------------------------------
// Inline renderer
// ---------------------------------------------------------------------------------------------

/** Store finished HTML and return an opaque placeholder (\x1A n \x1B; both bytes are stripped from input). */
function docsMdHold(stdClass $ctx, string $html): string
{
    $key = "\x1A" . count($ctx->ph) . "\x1B";
    $ctx->ph[$key] = $html;
    return $key;
}

/** Plain text of an inline Markdown string (for heading slugs, alt text and the TOC). */
function docsMdPlainText(string $text, stdClass $ctx): string
{
    $inner = clone $ctx; // own copy of the placeholder table and slug registry
    $html = docsMdInline($text, $inner, true);
    $html = (string)preg_replace('/<input[^>]*>/', '', $html);
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function docsMdInline(string $text, stdClass $ctx, bool $inLink = false): string
{
    $s = $text;

    // 1. Backslash escapes and code spans, left to right (so "\`" escapes a backtick, but "\" inside code is literal).
    $s = (string)preg_replace_callback(
        '/\\\\([!-\/:-@\[-`{-~])|\$\$(.+?)\$\$|(?<![\\\\$])\$(?![\s$])([^$\n]+?)(?<![\s\\\\])\$(?![\d$])|(?<!`)(`+)(?!`)(.+?)(?<!`)\4(?!`)/s',
        static function (array $m) use ($ctx): string {
            if (($m[1] ?? '') !== '') {
                return docsMdHold($ctx, docsMdEscape($m[1]));
            }
            if (($m[2] ?? '') !== '') {
                return docsMdHold($ctx, docsMdMathHtml($m[2], true));
            }
            if (($m[3] ?? '') !== '') {
                return docsMdHold($ctx, docsMdMathHtml($m[3], false));
            }
            $code = str_replace("\n", ' ', $m[5]);
            if (strlen($code) > 2 && $code[0] === ' ' && str_ends_with($code, ' ') && trim($code) !== '') {
                $code = substr($code, 1, -1);
            }
            return docsMdHold($ctx, '<code>' . docsMdEscape($code) . '</code>');
        },
        $s
    );

    // 2. Images and links: [text](dest "title"), one level of nested brackets / parentheses. Labels are rendered
    //    recursively with $inLink = true, so nothing inside them can become another anchor.
    $s = (string)preg_replace_callback(
        '/(!?)\[((?:[^\[\]]|\[[^\[\]]*\])*)\]\([ \t\n]*(<[^<>\n]*>|[^\s()<>]*(?:\([^\s()]*\)[^\s()<>]*)*)'
        . '(?:[ \t\n]+("[^"\n]*"|\'[^\'\n]*\'))?[ \t\n]*\)/',
        static function (array $m) use ($ctx, $inLink): string {
            $title = isset($m[4]) && $m[4] !== '' ? substr($m[4], 1, -1) : null;
            if ($m[1] === '!') {
                return docsMdHold($ctx, docsMdImageHtml($m[2], $m[3], $title, $ctx));
            }
            return docsMdHold($ctx, docsMdLinkHtml($m[3], docsMdInline($m[2], $ctx, true), $title, $ctx, $inLink));
        },
        $s
    );

    // 3. Autolinks <https://…> / <mailto:…> (after links, so a link label never holds a second anchor).
    $s = (string)preg_replace_callback(
        '/<((?:https?|mailto):[^\s<>\x1A\x1B]+)>/i',
        static fn(array $m): string => docsMdHold($ctx, docsMdLinkHtml($m[1], docsMdEscape($m[1]), null, $ctx, $inLink)),
        $s
    );

    // 4. Bare http(s) URLs (GFM autolink extension), minus trailing punctuation.
    if (!$inLink) {
        $s = (string)preg_replace_callback(
            '~(?<![\w/"\'=:.@-])https?://[^\s<>\x1A\x1B]+~iu',
            static function (array $m) use ($ctx): string {
                $url = $m[0];
                $tail = '';
                while ($url !== '' && (str_contains('.,:;!?\'"*_~', substr($url, -1))
                    || (str_ends_with($url, ')') && substr_count($url, '(') < substr_count($url, ')')))) {
                    $tail = substr($url, -1) . $tail;
                    $url = substr($url, 0, -1);
                }
                return docsMdHold($ctx, docsMdLinkHtml($url, docsMdEscape($url), null, $ctx, false)) . $tail;
            },
            $s
        );
    }

    // 5. Escape everything that is left, then emphasis and line breaks on the escaped text.
    $s = docsMdEmphasis(docsMdEscape($s));
    $s = (string)preg_replace('/(?: {2,}|\\\\)\n/', "<br>\n", $s);
    if ($ctx->breaks) {
        $s = (string)preg_replace('/(?<!<br>)\n/', "<br>\n", $s);
    }

    // 6. Restore placeholders (they can nest: link labels contain code spans, etc.).
    for ($guard = 0; str_contains($s, "\x1A") && $guard < 32; $guard++) {
        $s = strtr($s, $ctx->ph);
    }
    return str_replace(["\x1A", "\x1B"], '', $s);
}

/** KaTeX placeholder: escaped TeX source only; the client hydrates it. */
function docsMdMathHtml(string $tex, bool $display): string
{
    $tex = trim($tex);
    return $display
        ? '<span class="doc-math doc-math-inline-display" data-display="1">' . docsMdEscape($tex) . '</span>'
        : '<span class="doc-math">' . docsMdEscape($tex) . '</span>';
}

function docsMdLinkHtml(string $dest, string $labelHtml, ?string $title, stdClass $ctx, bool $inLink): string
{
    $url = docsSanitizeMarkdownUrl($dest, false, $ctx->token);
    if ($url === null || $inLink) {
        return $labelHtml; // never nest anchors; never link a rejected URL
    }
    if ($url[0] === '#' && $ctx->idPrefix !== '' && strlen($url) > 1) {
        $url = '#' . $ctx->idPrefix . substr($url, 1);
    }
    $attrs = ' href="' . docsMdEscape($url) . '"';
    if (docsMdIsExternalUrl($url)) {
        $attrs .= ' rel="noopener noreferrer"';
    }
    if ($title !== null && $title !== '') {
        $attrs .= ' title="' . docsMdEscape($title) . '"';
    }
    return '<a' . $attrs . '>' . $labelHtml . '</a>';
}

function docsMdImageHtml(string $altMd, string $dest, ?string $title, stdClass $ctx): string
{
    $alt = docsMdPlainText($altMd, $ctx);
    $url = docsSanitizeMarkdownUrl($dest, true, $ctx->token);
    if ($url === null) {
        return docsMdEscape($alt);
    }
    $attrs = ' src="' . docsMdEscape($url) . '" alt="' . docsMdEscape($alt) . '" loading="lazy" decoding="async"';
    if ($title !== null && $title !== '') {
        $attrs .= ' title="' . docsMdEscape($title) . '"';
    }
    return '<img' . $attrs . '>';
}

// ---------------------------------------------------------------------------------------------
// Emphasis (CommonMark delimiter-run algorithm, simplified; output is always well nested)
// ---------------------------------------------------------------------------------------------

function docsMdCharClass(string $c): string
{
    if ($c === '' || $c === ' ' || $c === "\n" || $c === "\t") {
        return 'ws';
    }
    if (strlen($c) === 1 && ord($c) < 128 && ctype_punct($c)) {
        return 'p';
    }
    return 'a'; // letters, digits, placeholders and every non-ASCII byte
}

function docsMdEmphasis(string $s): string
{
    $parts = preg_split('/(\*+|_+|~+)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE);
    if ($parts === false || count($parts) === 1) {
        return $s;
    }
    $nodes = [];
    foreach ($parts as $k => [$piece, $off]) {
        if ($k % 2 === 0) {
            $nodes[] = ['text' => $piece];
            continue;
        }
        $len = strlen($piece);
        $prev = docsMdCharClass($off > 0 ? $s[$off - 1] : '');
        $next = docsMdCharClass($off + $len < strlen($s) ? $s[$off + $len] : '');
        $lf = $next !== 'ws' && ($next !== 'p' || $prev !== 'a');
        $rf = $prev !== 'ws' && ($prev !== 'p' || $next !== 'a');
        $ch = $piece[0];
        if ($ch === '_') {
            $open = $lf && (!$rf || $prev === 'p');
            $close = $rf && (!$lf || $next === 'p');
        } else {
            $open = $lf;
            $close = $rf;
        }
        if ($ch === '~' && $len !== 2) {
            $open = $close = false;
        }
        $nodes[] = ['ch' => $ch, 'n' => $len, 'orig' => $len, 'open' => $open, 'close' => $close, 'pre' => [], 'post' => []];
    }

    $stack = [];
    $bottom = []; // CommonMark "openers_bottom", keyed by char + closer-can-open + closer length mod 3
    foreach ($nodes as $c => $node) {
        if (!isset($node['ch'])) {
            continue;
        }
        $ch = $node['ch'];
        if ($node['close']) {
            $bkey = $ch . ($node['open'] ? '1' : '0') . ($node['orig'] % 3);
            while ($nodes[$c]['n'] > 0) {
                $found = -1;
                for ($si = count($stack) - 1; $si >= ($bottom[$bkey] ?? 0); $si--) {
                    $o = $nodes[$stack[$si]];
                    if ($o['ch'] !== $ch) {
                        continue;
                    }
                    $odd = ($o['close'] || $nodes[$c]['open']) && ($o['orig'] + $nodes[$c]['orig']) % 3 === 0
                        && !($o['orig'] % 3 === 0 && $nodes[$c]['orig'] % 3 === 0);
                    if (!$odd || $ch === '~') {
                        $found = $si;
                        break;
                    }
                }
                if ($found < 0) {
                    $bottom[$bkey] = count($stack);
                    break;
                }
                $oi = $stack[$found];
                $use = $ch === '~' ? 2 : (($nodes[$oi]['n'] >= 2 && $nodes[$c]['n'] >= 2) ? 2 : 1);
                $tag = $ch === '~' ? 'del' : ($use === 2 ? 'strong' : 'em');
                $nodes[$oi]['n'] -= $use;
                array_unshift($nodes[$oi]['post'], '<' . $tag . '>');
                $nodes[$c]['n'] -= $use;
                $nodes[$c]['pre'][] = '</' . $tag . '>';
                $stack = array_slice($stack, 0, $found + 1); // delimiters between opener and closer are now literal
                if ($nodes[$oi]['n'] === 0) {
                    array_pop($stack);
                }
                foreach ($bottom as $bk => $bv) {
                    $bottom[$bk] = min($bv, count($stack));
                }
            }
            if ($nodes[$c]['n'] > 0 && $nodes[$c]['open']) {
                $stack[] = $c;
            }
        } elseif ($node['open']) {
            $stack[] = $c;
        }
    }

    $out = '';
    foreach ($nodes as $node) {
        $out .= isset($node['ch'])
            ? implode('', $node['pre']) . str_repeat($node['ch'], $node['n']) . implode('', $node['post'])
            : $node['text'];
    }
    return $out;
}
